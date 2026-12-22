<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion;

use Closure;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\RefusedPosition;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassSet;

use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerDefinition;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MembershipWork;
use Qualimetrix\Analysis\Policy\Architecture\Layer\TemplateLayerDefinition;
use Qualimetrix\Analysis\Run\Collection\CollectionOrchestrator;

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
 * **Failure modes** (all surface as {@see ConfigurationRefusal} because they
 * are configuration defects fixed by the author of the template
 * layer, not runtime crashes, even though the triggering condition is only
 * discoverable once the project's class set is known):
 * - Cumulative expansion exceeds {@code architecture.max_expanded_layers}.
 * - A concrete name produced by substitution collides with a static layer
 *   name (or another template-expanded name).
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
 * **Empty-template signal.** Templates that observe zero tuples are
 * collected into {@see LayerExpansionResult::$emptyTemplateNames}; the
 * {@see \Qualimetrix\Analysis\Policy\Architecture\LayerViolation\LayerViolationRule} drains the list
 * into one {@code architecture.empty-template} warning per name at the end
 * of the run.
 */
final class LayerExpansionStage
{
    private readonly TupleExtractor $tupleExtractor;

    private readonly LayerInstantiator $layerInstantiator;

    public function __construct(
        ?TupleExtractor $tupleExtractor = null,
        ?LayerInstantiator $layerInstantiator = null,
    ) {
        $this->tupleExtractor = $tupleExtractor ?? new TupleExtractor();
        $this->layerInstantiator = $layerInstantiator ?? new LayerInstantiator();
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
     * @throws ConfigurationRefusal
     *
     * @return array<string,LayerExpansionResult>
     */
    public function expand(array $entriesByView, ClassSet $classes, int $maxExpansion): array
    {
        if ($maxExpansion < 1) {
            self::refuse('architecture.max_expanded_layers', \sprintf(
                'LayerExpansionStage: max-expansion ceiling must be >= 1, got %d.',
                $maxExpansion,
            ));
        }

        $results = [];
        $counts = array_fill_keys(array_keys($entriesByView), null);
        $total = 0;
        foreach ($entriesByView as $view => $input) {
            $counts[$view] = 0;
            $results[$view] = $this->expandView($input['entries'], $classes, $view, $input['path'], static function (string $template, int $templateOrdinal) use (&$counts, &$total, $view, $maxExpansion): void {
                $counts[$view] = ($counts[$view] ?? 0) + 1;
                ++$total;
                if ($total > $maxExpansion) {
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
            });
        }

        return $results;
    }

    /**
     * @param list<LayerDefinition|TemplateLayerDefinition> $entries
     * @param Closure(string, int): void $reserveOne
     */
    private function expandView(array $entries, ClassSet $classes, string $view, string $path, Closure $reserveOne): LayerExpansionResult
    {
        $expandedLayers = [];
        $emptyTemplates = [];
        $hasProvisionalTuples = false;
        /** @var array<string, array{source: string, origin: string}> */
        $seenNames = [];

        $work = $classes->contextFactory->work;
        $work?->reserve(\count($entries), 3);
        foreach ($entries as $entry) {
            if ($entry instanceof LayerDefinition) {
                if ($work !== null) {
                    $work->bytes(\strlen($entry->name));
                    (new MembershipWork($work))->criteria($entry->membership, 1);
                }
                self::recordName($seenNames, $entry->name(), 'static layer', $entry->name(), $view, $path);
                $expandedLayers[] = $entry;

                continue;
            }

            ['tuples' => $tuples, 'hasProvisionalTuples' => $provisional] = $this->tupleExtractor->collect($entry, $classes, $reserveOne);
            $hasProvisionalTuples = $hasProvisionalTuples || $provisional;

            if ($tuples === []) {
                $emptyTemplates[] = $entry->nameTemplate();

                continue;
            }

            foreach ($tuples as $tuple) {
                $concreteLayer = $this->layerInstantiator->instantiate($entry, $tuple, $path);
                self::recordName(
                    $seenNames,
                    $concreteLayer->name(),
                    'template "' . $entry->nameTemplate() . '"',
                    $entry->nameTemplate(),
                    $view,
                    $path,
                );
                $expandedLayers[] = $concreteLayer;
            }
        }

        return new LayerExpansionResult($expandedLayers, $emptyTemplates, $hasProvisionalTuples);
    }

    /**
     * @param array<string, array{source: string, origin: string}> $seenNames
     *
     * @param-out array<string, array{source: string, origin: string}> $seenNames
     */
    private static function recordName(array &$seenNames, string $name, string $source, string $origin, string $view, string $path): void
    {
        if (isset($seenNames[$name])) {
            self::refuse($path, \sprintf(
                'LayerExpansionStage: layer name "%s" produced by %s "%s" collides with %s "%s" in view "%s". '
                . 'Each expanded layer name must be unique — rename one of the templates or static layers.',
                $name,
                $source,
                $origin,
                $seenNames[$name]['source'],
                $seenNames[$name]['origin'],
                $view,
            ));
        }

        $seenNames[$name] = ['source' => $source, 'origin' => $origin];
    }
}
