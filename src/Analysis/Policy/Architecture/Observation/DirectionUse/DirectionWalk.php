<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Observation\DirectionUse;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Policy\Architecture\Contract\RequiredRootEvidence;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentLimit;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentWork;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerMatch;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewPlacement;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewSet;

/**
 * The accepted observation order is final only after both ordinary walks.
 * Retain the ordinary arrays by value until the schedule closes. Mutating
 * either would copy all sites or endpoints on the first write.
 *
 * @qmx-threshold coupling.instability 0.833334 -- Only the ordinary walk and its collector may connect physical edges to final placement and source evidence.
 */
final class DirectionWalk
{
    /** @var array<string, list<DirectionWitness>> */
    public private(set) array $questions = [];
    /** @var array<Dependency>|null */
    private ?array $edges = null;
    /** @var array<string, array<string, LayerMatch|null>> */
    private array $assignments = [];
    private bool $finished = false;
    private bool $ranked = false;

    public function __construct(private readonly ViewSet $views)
    {
        foreach ($views->all() as $view) {
            foreach ($view->declarations->directionUses as $use) {
                $this->questions[$view->name()][] = new DirectionWitness($use);
            }
        }
    }

    /** @param array<Dependency> $edges */
    public function retain(array $edges): void
    {
        $this->edges = $edges;
    }

    /** @param array<string, LayerMatch|null> $assignments */
    public function endpoints(string $name, array $assignments): void
    {
        $this->assignments[$name] = $assignments;
    }

    /** A missing handoff cannot certify absence, even if the graph has no edges. */
    public function collect(
        AnalysisContext $context,
        ?RequiredRootEvidence $evidence,
        ?AssignmentWork $budget = null,
        int $siteBytes = 8_388_608,
    ): void {
        if ($this->finished) {
            return;
        }
        $this->finished = true;
        $graph = $context->dependencyGraph;
        if ($graph === null || $evidence?->directionScope === null || $this->edges === null) {
            $this->incomplete($this->questions, 'No final direction evidence for the prepared graph.');
            return;
        }
        $pending = $this->questions;
        try {
            $work = $budget ?? AssignmentWork::forPlacement();
            $population = new DirectionPopulation($graph, $evidence, $context->projectScope, $work, $context->collectionComplete);
            $tallies = $this->tallies($population);
            $this->scan($this->edges, $population, $tallies);
            $this->ranked = true;
            foreach ($tallies as $name => $tally) {
                $tally->finish();
                unset($pending[$name]);
            }
        } catch (AssignmentLimit $failure) {
            $this->incomplete($pending, $failure->getMessage());
        } finally {
            $this->edges = null;
            $this->assignments = [];
            DirectionWitness::allocate(array_merge(...array_values($this->questions)), $siteBytes);
        }
    }

    /**
     * @param array<Dependency> $edges
     * @param array<string,DirectionTally> $tallies
     */
    private function scan(array $edges, DirectionPopulation $population, array $tallies): void
    {
        foreach ($edges as $edge) {
            foreach ($tallies as $name => $tally) {
                $source = $edge->sourceLogical();
                $target = $edge->targetLogical();
                foreach ($tally->eligible($source, $target, $edge->type->value) as $question) {
                    $assigned = $this->assignments[$name];
                    [$from] = $population->identity($source);
                    [$to, $spelling] = $population->identity($target);
                    if (($assigned[$from]->layerName ?? null) !== $question->selection->from
                        || ($assigned[$to]->layerName ?? null) !== $question->selection->to) {
                        $question->uncertainty ??= 'The ordinary assignment does not confirm both endpoints.';
                        continue;
                    }
                    $question->observe($edge, $population, $from, $to, $spelling);
                }
            }
        }
    }

    /** @return array<string,DirectionTally> */
    private function tallies(DirectionPopulation $population): array
    {
        $tallies = [];
        $placement = new ViewPlacement($this->views->classes, $population->work);
        foreach ($this->questions as $name => $questions) {
            $view = $this->views->get($name);
            $owners = new DirectionOwners($view, $population, $placement);
            $tallies[$name] = new DirectionTally($owners, $population, $questions);
        }
        return $tallies;
    }

    /**
     * A later edge can improve the published example or prove an open
     * permission live. It cannot revoke a site that already proved use.
     *
     * @param array<string,list<DirectionWitness>> $pending
     */
    private function incomplete(array $pending, string $reason): void
    {
        if ($reason === '') {
            $reason = 'Insufficient resources to confirm direction use.';
        }
        foreach ($pending as $questions) {
            foreach ($questions as $question) {
                if ($question->used) {
                    $question->partialRanking = $question->partialRanking || !$this->ranked;
                } else {
                    $question->uncertainty ??= $reason;
                }
            }
        }
    }
}
