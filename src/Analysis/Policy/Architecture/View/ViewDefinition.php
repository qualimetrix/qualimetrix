<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\View;

use LogicException;
use Qualimetrix\Analysis\Configuration\Contract\Document\ConfiguredValueWriters;
use Qualimetrix\Analysis\Policy\Architecture\Layer\CapturePattern;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\ClassContextFactory;
use Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion\TemplateEvidence;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerDefinition;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerPolicy;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerRegistry;
use Qualimetrix\Analysis\Policy\Architecture\Layer\NamedType;
use Qualimetrix\Analysis\Policy\Architecture\Layer\TemplateLayerDefinition;
use Qualimetrix\Analysis\Policy\Architecture\Layer\UnmatchedTypeOccurrence;

/**
 * One ordered partition with its own assignment registry and permissions.
 * The original entries retain template and writer evidence after expansion.
 */
final readonly class ViewDefinition
{
    /**
     * @var list<LayerDefinition|TemplateLayerDefinition>
     */
    public array $entries;
    public bool $hasEncapsulation;

    /**
     * @param LayerRegistry $registry Post-expansion registry (contains only
     *                                static-resolved {@see LayerDefinition}s).
     *                                For configurations without templates,
     *                                this is identical to the static layer
     *                                list. For Phase-2 configs with templates,
     *                                the {@see \Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion\LayerExpansionStage}
     *                                walks the project's class set and
     *                                produces this registry via
     *                                {@see withExpansion()}.
     * @param list<LayerDefinition|TemplateLayerDefinition>|null $entries
     *                                                                    Unexpanded
     *                                                                    layer
     *                                                                    entries
     *                                                                    in
     *                                                                    declaration
     *                                                                    order.
     *                                                                    When
     *                                                                    null
     *                                                                    (no-template
     *                                                                    callers),
     *                                                                    derived
     *                                                                    from
     *                                                                    {@code $registry->definitions()}.
     * @param TemplateEvidence $templates What templates observed beyond the
     *                                    concrete layers they became.
     * @param ConfiguredValueWriters|null $layerWriters The sources that wrote the
     *                                                  {@code layers} list. A list
     *                                                  is replaced whole by the last
     *                                                  layer that writes it, so one
     *                                                  set serves every declaration.
     *                                                  Null when unknown: the
     *                                                  findings then name no author.
     */
    public function __construct(
        private LayerRegistry $registry,
        private LayerPolicy $policy,
        private CoverageMode $coverage,
        ?array $entries = null,
        public TemplateEvidence $templates = new TemplateEvidence(),
        public ?ConfiguredValueWriters $layerWriters = null,
        private ?NamedView $named = null,
        public RequiredRoots $requiredRoots = new RequiredRoots(),
    ) {
        $this->entries = $entries ?? $registry->definitions();
        $this->hasEncapsulation = array_any($this->entries, static fn($entry): bool => $entry->encapsulation->isActive());
    }

    /**
     * Builds an empty configuration (no layers, no policy, coverage = Ignore).
     *
     * Used by call sites that need to satisfy the ArchitecturePolicy
     * lifecycle ({@code bind()} is mandatory before {@code prepare()})
     * when the user did not supply an `architecture:` YAML
     * section. The rule layer's {@code isEmpty()} short-circuit ensures no
     * downstream work happens.
     */
    public static function empty(): self
    {
        return new self(
            new LayerRegistry([]),
            new LayerPolicy([]),
            CoverageMode::Ignore,
        );
    }

    public function registry(): LayerRegistry
    {
        return $this->registry;
    }

    public function name(): string
    {
        return $this->named->name ?? 'default';
    }

    /** The authored path of one key of this view. */
    public function sectionPath(string $key): string
    {
        return ($this->named === null ? 'architecture.' : 'architecture.views.' . $this->named->name . '.') . $key;
    }

    public function acyclic(): bool
    {
        return $this->named->acyclic ?? true;
    }

    public function needsAllowedCycleCheck(): bool
    {
        return $this->acyclic() && !$this->policy->provenAcyclic;
    }

    public function refines(): ?string
    {
        return $this->named?->refines;
    }

    /** @return list<LayerDefinition> */
    public function layers(): array
    {
        return $this->registry->definitions();
    }

    public function policy(): LayerPolicy
    {
        return $this->policy;
    }

    public function coverage(): CoverageMode
    {
        return $this->coverage;
    }

    /**
     * Returns the unexpanded entries list (mix of static layers and templates).
     *
     * @return list<LayerDefinition|TemplateLayerDefinition>
     */
    public function entries(): array
    {
        return $this->entries;
    }

    /** @return list<string> Name templates that could produce a layer called `$name`. */
    public function templatesFor(string $name): array
    {
        return CapturePattern::templatesFor($name, array_map(
            static fn($entry): string => $entry instanceof TemplateLayerDefinition ? $entry->nameTemplate : $entry->name,
            $this->entries,
        ));
    }

    /**
     * @return list<string>
     */
    public function emptyTemplateNames(): array
    {
        return $this->templates->emptyTemplates;
    }

    /**
     * The closing sentence of a finding about a layer declaration: who wrote
     * the layers, led by a space, or nothing when that is unknown.
     */
    public function layerWritersSentence(): string
    {
        return $this->layerWriters === null ? '' : ' ' . $this->layerWriters->sentence();
    }

    /**
     * Every authored named-type criterion, with expanded template copies
     * collapsed back to the configuration value the author can edit.
     *
     * @return list<NamedType>
     */
    public function namedTypes(): array
    {
        $types = [];
        foreach ($this->entries as $entry) {
            $membership = $entry instanceof TemplateLayerDefinition ? $entry->membership : $entry->membership();
            foreach ([$membership->namedTypes, $membership->exclude->namedTypes ?? []] as $declared) {
                foreach ($declared as $type) {
                    $identity = UnmatchedTypeOccurrence::identityOf($type);
                    if (isset($types[$identity]) && serialize($types[$identity]->provenance) !== serialize($type->provenance)) {
                        throw new LogicException(\sprintf('Two writes of "%s" share the authored path %s; an occurrence identity without the writer would merge them.', $type->fqn, $type->provenance->displayPath()));
                    }
                    $types[$identity] = $type;
                }
            }
        }

        return array_values($types);
    }

    /**
     * Returns true if at least one entry is a {@see TemplateLayerDefinition}.
     * The answer decides whether a run pays for expansion at all — a
     * template-free configuration never walks the class universe.
     */
    public function hasTemplates(): bool
    {
        foreach ($this->entries as $entry) {
            if ($entry instanceof TemplateLayerDefinition) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns true when no entries are declared. Architecture-aware rules
     * should skip work in that case. A declared template with no witnesses
     * can leave the expanded registry empty even when entries exist.
     */
    public function isEmpty(): bool
    {
        return $this->entries === [];
    }

    /**
     * Returns a new VO carrying the post-expansion registry built from
     * {@code $expandedLayers} and what the templates observed beside it.
     * Preserves the original policy, coverage,
     * entries and view identity.
     *
     * The registry has a private assignment cache and shares the run's
     * already-bound class contexts with every other view.
     *
     * @param list<LayerDefinition> $expandedLayers
     * @param array<string,true> $provisionalLayers
     */
    public function withExpansion(
        array $expandedLayers,
        TemplateEvidence $templates,
        ClassContextFactory $contexts,
        array $provisionalLayers = [],
    ): self {
        return new self(
            registry: new LayerRegistry($expandedLayers, $contexts, $provisionalLayers),
            policy: $this->policy,
            coverage: $this->coverage,
            entries: $this->entries,
            templates: $templates,
            layerWriters: $this->layerWriters,
            named: $this->named,
            requiredRoots: $this->requiredRoots,
        );
    }
}
