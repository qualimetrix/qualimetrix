<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Observation\DirectionUse;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphInterface;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ProjectScopeJudgement;
use Qualimetrix\Analysis\Policy\Architecture\Contract\RequiredRootEvidence;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentWork;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\UncontestedFacts;
use Qualimetrix\Core\Symbol\SymbolPath;

/**
 * Physical declarations establish project membership. A reference can
 * resolve to an installed package or survive removal of its target.
 *
 * Preserve exact source identities for occurrence checks. Target lookup
 * follows PHP class identity, retaining the smallest verified spelling as
 * an upper bound when a missing declaration could change canonical case.
 */
final class DirectionPopulation
{
    /** @var array<string, SymbolPath> Smallest verified physical spelling by folded identity. */
    public private(set) array $declared = [];
    /** @var array<string, true> Exact verified source declarations. */
    private array $sources = [];
    public private(set) ?UncontestedFacts $facts = null;
    public readonly bool $complete;

    public function __construct(
        DependencyGraphInterface $graph,
        public readonly RequiredRootEvidence $evidence,
        public readonly ProjectScopeJudgement $scope,
        public readonly AssignmentWork $work,
        private readonly bool $collectionComplete,
    ) {
        $seen = $conflicts = [];
        foreach ($graph->getClassLikeDeclarations() as $body) {
            $path = $body->declaration;
            $file = $path->file->value();
            $work->record([$file]);
            $work->path($path->logical);
            $logical = $body->logical->symbolPath;
            $name = strtolower($logical->toString());
            $work->reserve(1, upcoming: 1024 + 4 * AssignmentWork::growth(\count($seen)));
            if (isset($seen[$name])) {
                $conflicts[$name] = true;
            }
            $seen[$name] = $logical;
            if (!isset($evidence->directionScope->verifiedFiles[$file])) {
                $conflicts[$name] = true;
                continue;
            }
            $work->growing(\count($this->declared));
            $work->growing(\count($this->sources));
            $this->sources[$path->toCanonical()] = true;
            $previous = $this->declared[$name] ?? null;
            if ($previous === null || strcmp($path->logical->toString(), $previous->toString()) < 0) {
                $this->declared[$name] = $path->logical;
            }
        }
        $this->complete = $this->selected() && $scope->judgesProjectMeasurement();
        if ($this->complete) {
            $this->facts = new UncontestedFacts($graph, $conflicts, $work, $seen);
        }
    }

    public function selected(): bool
    {
        $live = $this->evidence;
        return $this->collectionComplete && $live->directionScope !== null && $live->directionScope->problem === null
            && $live->incomplete === null && $live->supportProblem === null
            && $live->gaps === [] && !$this->scope->projectSourcesChanged()
            && $this->scope->judgesProjectAbsence();
    }

    public function selectionProblem(): string
    {
        $live = $this->evidence;
        return $live->directionScope->problem ?? $live->supportProblem ?? $live->incomplete
            ?? 'The selected files do not establish the full consumer population.';
    }

    public function verified(string $declaration, SymbolPath $target): bool
    {
        return isset($this->sources[$declaration], $this->declared[strtolower($target->toString())]);
    }
}
