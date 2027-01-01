<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion;

use Closure;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\RefusedPosition;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentLimit;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassSet;

use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerDefinition;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MembershipWork;
use Qualimetrix\Analysis\Policy\Architecture\Layer\TemplateLayerDefinition;

/**
 * Expands a mixed list of {@see LayerDefinition} and
 * {@see TemplateLayerDefinition} entries into the concrete declaration-order
 * layer list consumed by {@see \Qualimetrix\Analysis\Policy\Architecture\Layer\LayerRegistry}.
 *
 * Plugs into {@see \Qualimetrix\Analysis\Run\Pipeline\AnalysisPipeline} between
 * the collection and rule-execution phases (after {@code CollectionOrchestrator}
 * has produced the class set and the dependency graph, but before
 * Measurement aggregation runs). The
 * {@see \Qualimetrix\Analysis\Policy\Architecture\ArchitecturePolicy} delegates
 * to this stage during {@code prepare()} and exposes the post-expansion
 * configuration through {@code getPreparedConfiguration()}.
 *
 * **Observed-tuple expansion (NOT cartesian).** For each template, the stage
 * walks the project's class set, applies all of the template's criteria
 * (capture-producing and non-capturing alike), and collects the distinct
 * observed binding tuples. One concrete {@see LayerDefinition} is produced
 * per tuple, named by substituting the binding values into
 * {@see TemplateLayerDefinition::$nameTemplate}. A two-variable template
 * over a project where {@code tenant=AcmeCorp} and {@code module=Order} but
 * never together produces zero layers, not the cartesian {@code AcmeCorp×Order}
 * combinations.
 *
 * **Declaration order applies here too.** A binding becomes a layer only when
 * at least one of its classes is not already taken by an earlier layer, so an
 * instance that could own nothing is never created.
 *
 * **Failure modes** surface as {@see ConfigurationRefusal} during ordinary
 * expansion. Private assignment bindings decline with {@see AssignmentLimit}
 * before rendering contextual diagnostics:
 * - Cumulative expansion exceeds {@code architecture.max_expanded_layers}.
 * - A concrete name produced by substitution collides with a static layer
 *   name (or another template-expanded name).
 * - A tuple omits a required binding.
 * - Substitution produces an invalid name (binding contains a character
 *   the relaxed expansion-mode regex does not accept).
 *
 * **Collaborator decomposition.** The two heavy concerns — walking the class
 * set to gather observed tuples and instantiating a
 * concrete {@see LayerDefinition} from a tuple — live in
 * {@see TupleExtractor} and {@see LayerInstantiator} respectively. This
 * class is the orchestrator: it iterates entries, calls the helpers, and
 * enforces the cumulative-expansion ceiling + uniqueness invariant.
 *
 * **What no concrete layer can carry** — templates without instances, their
 * `exclude:` answers and the bindings earlier layers absorbed — travels as
 * {@see TemplateEvidence}.
 *
 * @qmx-threshold coupling.instability 0.846154 -- Live binding and isolated replay share tuple extraction, precedence and expansion limits.
 */
final class LayerExpansionStage
{
    private readonly TupleExtractor $tupleExtractor;

    private readonly LayerInstantiator $layerInstantiator;

    public function __construct(
        ?TupleExtractor $tupleExtractor = null,
        ?LayerInstantiator $layerInstantiator = null,
        private readonly bool $placement = false,
    ) {
        $this->tupleExtractor = $tupleExtractor ?? new TupleExtractor();
        $this->layerInstantiator = $layerInstantiator ?? new LayerInstantiator();
    }

    /** @param array{entries:list<LayerDefinition|TemplateLayerDefinition>,path:string} $input */
    public static function replay(string $view, array $input, ClassSet $classes, int $limit, int &$total): LayerExpansionResult|string
    {
        try {
            return (new self(placement: true))->expandViews([$view => $input], $classes, $limit, $total)[$view];
        } catch (AssignmentLimit $failure) {
            if (!$failure->expansionOnly) {
                throw $failure;
            }
            return $failure->getMessage() === '' ? 'Template instance could not be constructed.' : $failure->getMessage();
        }
    }

    /** Builds the refusal noise every throw site in this class shares: a position under the resolved document. */
    private static function refuse(string $position, string $summary): never
    {
        throw ConfigurationRefusal::atResolvedKey(
            RefusedPosition::open(explode('.', $position), $position),
            $summary,
        );
    }

    /**
     * @param array<string,array{entries:list<LayerDefinition|TemplateLayerDefinition>,path:string}> $entriesByView
     * @param ClassSet $classes Project class set + context resolver.
     * @param int $maxExpansion Hard ceiling on cumulative template-produced
     *                          layers ({@code architecture.max_expanded_layers}).
     *                          Must be positive.
     *
     * @throws ConfigurationRefusal|AssignmentLimit
     *
     * @return array<string,LayerExpansionResult>
     */
    public function expand(array $entriesByView, ClassSet $classes, int $maxExpansion): array
    {
        $total = 0;
        return $this->expandViews($entriesByView, $classes, $maxExpansion, $total);
    }

    /**
     * @param array<string,array{entries:list<LayerDefinition|TemplateLayerDefinition>,path:string}> $entriesByView
     *
     * @return array<string,LayerExpansionResult>
     */
    private function expandViews(array $entriesByView, ClassSet $classes, int $maxExpansion, int &$total): array
    {
        $private = $classes->contextFactory->work !== null;
        if ($maxExpansion < 1) {
            if ($private) {
                throw new AssignmentLimit();
            }
            self::refuse('architecture.max_expanded_layers', \sprintf(
                'LayerExpansionStage: max-expansion ceiling must be >= 1, got %d.',
                $maxExpansion,
            ));
        }

        $results = [];
        $counts = $private ? null : array_fill_keys(array_keys($entriesByView), null);
        $limitReason = $this->placement ? "Template expansion exceeded architecture.max_expanded_layers ($maxExpansion)." : '';
        foreach ($entriesByView as $view => $input) {
            if ($counts !== null) {
                $counts[$view] = 0;
            }
            $reserveOne = static function (string $template, int $templateOrdinal) use (&$counts, &$total, $view, $maxExpansion, $limitReason): void {
                ++$total;
                if ($counts !== null) {
                    $counts[$view] = ($counts[$view] ?? 0) + 1;
                }
                if ($total > $maxExpansion) {
                    if ($counts === null) {
                        throw new AssignmentLimit($limitReason, expansionOnly: true);
                    }
                    $details = [];
                    foreach ($counts as $name => $observed) {
                        $details[] = $name . '=' . ($observed ?? 'unprocessed');
                    }
                    self::refuse('architecture.max_expanded_layers', \sprintf(
                        'LayerExpansionStage: template "%s" reached distinct binding %d (cumulative %d across all templates), '
                        . 'exceeding the architecture.max_expanded_layers ceiling of %d. Stopped at the first excess. Observed through view "%s": %s. '
                        . 'Raise the ceiling via architecture.max_expanded_layers in your config, '
                        . 'or tighten the template patterns to reduce the observed binding set.',
                        $template,
                        $templateOrdinal,
                        $total,
                        $maxExpansion,
                        $view,
                        implode(', ', $details),
                    ));
                }
            };
            $results[$view] = $this->expandView($input['entries'], $classes, $view, $private ? null : $input['path'], $reserveOne);
        }

        return $results;
    }

    /**
     * @param list<LayerDefinition|TemplateLayerDefinition> $entries
     * @param Closure(string, int): void $reserveOne
     */
    private function expandView(array $entries, ClassSet $classes, string $view, ?string $path, Closure $reserveOne): LayerExpansionResult
    {
        $expandedLayers = [];
        $templates = new TemplateEvidence();
        $provisionalLayers = [];
        $conditionalOwners = [];
        /** @var array<string, LayerDefinition|TemplateLayerDefinition> */
        $seenNames = [];

        $work = $classes->contextFactory->work;
        $work?->reserve(\count($entries), 3);
        foreach ($entries as $entry) {
            if ($entry instanceof LayerDefinition) {
                if ($work !== null) {
                    $work->bytes(\strlen($entry->name));
                    (new MembershipWork($work))->evaluation($entry, 0);
                }
                $this->recordName($seenNames, $entry->name(), $entry, $view, $path);
                $expandedLayers[] = $entry;

                continue;
            }

            $observation = $this->tupleExtractor->collect(
                $entry,
                $classes,
                $reserveOne,
                $expandedLayers,
                $this->placement ? ['optional' => $provisionalLayers, 'conditional' => $conditionalOwners] : null,
            );
            self::retainWitnesses($conditionalOwners, $observation, $work?->checkpoint);
            ['tuples' => $tuples, 'provisional' => $provisional] = $observation;
            $templates = $templates->with($entry->nameTemplate(), $observation);

            foreach ($tuples as $index => $tuple) {
                $concreteLayer = $this->layerInstantiator->instantiate($entry, $tuple, $path);
                $this->recordName($seenNames, $concreteLayer->name(), $entry, $view, $path);
                if (isset($provisional[$index])) {
                    $provisionalLayers[$concreteLayer->name()] = true;
                }
                $expandedLayers[] = $concreteLayer;
            }
        }

        return new LayerExpansionResult($expandedLayers, $templates, $provisionalLayers, $conditionalOwners);
    }

    /**
     * @param array<string,string> $owners
     * @param array{conditional?:array<string,string>} $observation
     * @param (Closure(int):void)|null $checkpoint
     */
    private static function retainWitnesses(array &$owners, array $observation, ?Closure $checkpoint): void
    {
        foreach ($observation['conditional'] ?? [] as $fqn => $name) {
            $checkpoint?->__invoke(1024 + 80 * \count($owners));
            $owners[$fqn] = $name;
        }
    }

    /**
     * @param array<string, LayerDefinition|TemplateLayerDefinition> $seenNames
     *
     * @param-out array<string, LayerDefinition|TemplateLayerDefinition> $seenNames
     */
    private function recordName(array &$seenNames, string $name, LayerDefinition|TemplateLayerDefinition $entry, string $view, ?string $path): void
    {
        if (isset($seenNames[$name])) {
            if ($path === null) {
                throw new AssignmentLimit($this->placement ? 'Template expansion produced a duplicate layer name.' : '', expansionOnly: true);
            }
            self::refuse($path, \sprintf(
                'LayerExpansionStage: layer name "%s" produced by %s collides with %s in view "%s". '
                . 'Each expanded layer name must be unique — rename one of the templates or static layers.',
                $name,
                self::origin($entry),
                self::origin($seenNames[$name]),
                $view,
            ));
        }

        $seenNames[$name] = $entry;
    }

    private static function origin(LayerDefinition|TemplateLayerDefinition $entry): string
    {
        return $entry instanceof LayerDefinition
            ? \sprintf('static layer "%s"', $entry->name())
            : \sprintf('template "%1$s" "%1$s"', $entry->nameTemplate());
    }
}
