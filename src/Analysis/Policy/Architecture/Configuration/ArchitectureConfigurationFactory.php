<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Configuration;

use InvalidArgumentException;
use LogicException;
use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedDocument;

use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;

use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitectureConfigurationWarning;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ResolvedArchitecturePolicyInterface;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerDefinition;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerPolicy;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerRegistry;
use Qualimetrix\Analysis\Policy\Architecture\Layer\TemplateLayerDefinition;
use Qualimetrix\Analysis\Policy\Architecture\View\NamedView;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewDefinition;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewSet;

/**
 * Converts the resolved {@code architecture:} section into a typed
 * {@see ArchitectureFactoryResult} carrying the {@see ViewSet}
 * and any non-fatal warnings.
 *
 * Schema (declaration-order matching, first match wins):
 *
 * ```yaml
 * architecture:
 *   layers:
 *     - name: controller
 *       patterns: ['App\Controller\**']
 *     - name: repository
 *       patterns: ['App\Repository\**']
 *   allow:
 *     controller: [repository]
 *   coverage: ignore
 * ```
 *
 * `layers` is an **ordered list**; the first layer whose patterns match a class
 * FQN owns that class. There is no specificity scoring and no collision
 * detection — order is the user's tool to express intent. See
 * {@see \Qualimetrix\Analysis\Policy\Architecture\Layer\LayerRegistry} and ADR 0006.
 *
 * Responsibilities are delegated to focused validators living in
 * {@see \Qualimetrix\Analysis\Policy\Architecture\Configuration}; this class is a
 * thin orchestrator that:
 *
 * 1. Reads the section the configuration engine resolved — keys recognised,
 *    forms judged and layers merged as {@see ArchitectureSection} declares.
 * 2. Runs the validators in a deterministic order
 *    ({@see LayersValidator} → {@see AllowValidator} →
 *    {@see ExactAllowCycleValidator} → {@see CoverageValidator}).
 * 3. Assembles the typed {@see ViewDefinition} and returns it
 *    together with the warning values.
 *
 * Every refusal names the configuration layer that wrote the refused value,
 * through the {@see SectionSpot} it was read from.
 *
 * **Warning delivery.** The factory does not depend on a PSR-3 logger. Architecture
 * reads its section from the resolved Configuration document when
 * RuntimeConfigurator invokes the policy after configuring the user logger. Warning values returned in {@see ArchitectureFactoryResult::$warnings}
 * are then logged immediately by RuntimeConfigurator.
 */
final class ArchitectureConfigurationFactory
{
    private readonly LayersValidator $layersValidator;

    private readonly AllowValidator $allowValidator;

    private readonly CoverageValidator $coverageValidator;

    private readonly ExactAllowCycleValidator $exactAllowCycleValidator;

    public function __construct(
        ?LayersValidator $layersValidator = null,
        ?AllowValidator $allowValidator = null,
        ?CoverageValidator $coverageValidator = null,
        ?ExactAllowCycleValidator $exactAllowCycleValidator = null,
    ) {
        $this->layersValidator = $layersValidator ?? new LayersValidator();
        $this->allowValidator = $allowValidator ?? new AllowValidator();
        $this->coverageValidator = $coverageValidator ?? new CoverageValidator();
        $this->exactAllowCycleValidator = $exactAllowCycleValidator ?? new ExactAllowCycleValidator();
    }

    public function viewsOf(ResolvedArchitecturePolicyInterface $policy): ViewSet
    {
        if (!$policy instanceof ArchitectureFactoryResult) {
            throw new LogicException('ArchitecturePolicy accepts only a policy resolved by its Architecture factory.');
        }

        return $policy->views;
    }

    /**
     * @throws ConfigurationRefusal
     */
    public function fromResolved(ResolvedDocument $document): ArchitectureFactoryResult
    {
        return $this->fromSection(ArchitectureSection::resolved($document->get(ArchitectureSection::KEY)));
    }

    private function fromSection(SectionSpot $section): ArchitectureFactoryResult
    {
        $limit = CarriedValueForm::maxExpandedLayers($section->child('max_expanded_layers'));
        $warnings = [];
        $views = $this->definitions($section, $warnings);

        return new ArchitectureFactoryResult(new ViewSet(
            $views,
            $limit,
            $this->layersValidator->entryPoints($section->child('entry_points')),
            $section->child('max_reach_work')->value() ?? ViewSet::DEFAULT_MAX_REACH_WORK,
            $section->child('max_reach_output_bytes')->value() ?? ViewSet::DEFAULT_MAX_REACH_OUTPUT_BYTES,
        ), $warnings);
    }

    /**
     * @param list<ArchitectureConfigurationWarning> $warnings
     *
     * @return list<ViewDefinition>
     */
    private function definitions(SectionSpot $section, array &$warnings): array
    {
        $named = $section->child('views');
        if (!$named->isWritten()) {
            $default = $this->view('default', $section, $warnings);
            return $default->isEmpty() ? [] : [$default];
        }

        foreach (['layers', 'allow', 'coverage', 'forbid_reach'] as $key) {
            $other = $section->child($key);
            if ($other->isWritten()) {
                throw SectionSpot::refusalAcross([$other, $named], \sprintf(
                    'Cannot combine "%s" with "architecture.views". Move the single-view settings into a named view.',
                    $other->display(),
                ));
            }
        }

        $definitions = [];
        foreach ($named->keys() as $name) {
            $definitions[$name] = $this->view($name, $named->child($name), $warnings);
        }
        self::validateRefinements($named, $definitions);

        return array_values($definitions);
    }

    /** @param array<string,ViewDefinition> $definitions */
    private static function validateRefinements(SectionSpot $named, array $definitions): void
    {
        $done = [];
        foreach ($definitions as $name => $definition) {
            $path = [];
            $current = $name;
            while (!isset($done[$current]) && ($parent = $definitions[$current]->refines()) !== null) {
                $path[$current] = \count($path);
                $link = $named->child($current)->child('refines');
                if (!isset($definitions[$parent])) {
                    throw $link->refusal(\sprintf('%s: unknown view "%s".', $link->display(), $parent));
                }
                if (isset($path[$parent])) {
                    $cycle = \array_slice(array_keys($path), $path[$parent]);
                    $links = array_map(static fn(string $view): SectionSpot => $named->child($view)->child('refines'), $cycle);
                    throw SectionSpot::refusalAcross($links, \sprintf(
                        '%s: refinement cycle: %s.',
                        $link->display(),
                        implode(' -> ', [...$cycle, $parent]),
                    ));
                }
                $current = $parent;
            }
            $done += $path;
        }
    }

    /** @param list<ArchitectureConfigurationWarning> $warnings */
    private function view(string $name, SectionSpot $section, array &$warnings): ViewDefinition
    {
        $layers = $section->child('layers');
        $entries = $this->layersValidator->validate($layers);
        $initialRegistry = self::buildInitialRegistry($entries, $layers);

        $localWarnings = [];
        $allow = $section->child('allow');
        $names = self::collectAllReferenceableNames($entries);
        $allowEntries = $this->allowValidator->validate(
            $allow,
            $names,
            $localWarnings,
        );
        foreach ($localWarnings as $warning) {
            $warnings[] = new ArchitectureConfigurationWarning($warning->message, ['view' => $name, ...$warning->context]);
        }
        $acyclic = $section->child('acyclic')->value() !== false;
        $provenAcyclic = $acyclic && $this->exactAllowCycleValidator->validate($allowEntries, $allow);

        $coverageSpot = $section->child('coverage');
        $coverage = $this->coverageValidator->validate($coverageSpot);
        $this->coverageValidator->rejectModeWithNothingToJudge($coverage, $entries, $coverageSpot, $layers);
        if ($entries === [] && ($layers->isWritten() || $section->path !== [ArchitectureSection::KEY])) {
            throw $layers->refusal($layers->display() . ' requires at least one layer.');
        }

        return new ViewDefinition(
            registry: $initialRegistry,
            policy: new LayerPolicy($allowEntries, $provenAcyclic, ReachValidator::bans($section->child('forbid_reach'), $names)),
            coverage: $coverage,
            entries: $entries,
            layerWriters: $layers->isWritten() ? $layers->writers() : null,
            named: $section->path === [ArchitectureSection::KEY] ? null : new NamedView(
                $name,
                $acyclic,
                $section->child('refines')->value(),
            ),
        );
    }

    /**
     * Builds the registry seeded with the static-only subset of entries.
     * Templates are deferred to {@see \Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion\LayerExpansionStage}
     * (runtime expansion); if the config has no templates the registry is
     * already the final one and {@see ViewDefinition::hasTemplates()}
     * returns false.
     *
     * @param list<LayerDefinition|TemplateLayerDefinition> $entries
     */
    private static function buildInitialRegistry(array $entries, SectionSpot $layers): LayerRegistry
    {
        $staticLayers = [];
        foreach ($entries as $entry) {
            if ($entry instanceof LayerDefinition) {
                $staticLayers[] = $entry;
            }
        }

        try {
            return new LayerRegistry($staticLayers);
        } catch (InvalidArgumentException $e) {
            throw $layers->refusal(\sprintf('%s: %s', $layers->display(), $e->getMessage()));
        }
    }

    /**
     * Returns the union of static layer names and template name templates.
     * Phase-2 allow lists can reference either a static layer name or a name
     * template (the latter resolves to a glob/captured selector once Step E
     * wires real binding flow). Exact-string allow-list entries
     * referencing a template name template skip cross-validation since the
     * template's concrete instances are not known at config-load time —
     * matching is handled at expansion-time by the policy resolver. Here we
     * surface the union so existing AllowValidator semantics (which check
     * exact selectors against known names) continue to recognise both kinds.
     *
     * @param list<LayerDefinition|TemplateLayerDefinition> $entries
     *
     * @return list<string>
     */
    private static function collectAllReferenceableNames(array $entries): array
    {
        $names = [];
        foreach ($entries as $entry) {
            $names[] = $entry instanceof LayerDefinition ? $entry->name() : $entry->nameTemplate();
        }

        return $names;
    }
}
