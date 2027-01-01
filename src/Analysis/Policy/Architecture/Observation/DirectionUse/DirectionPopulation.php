<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Observation\DirectionUse;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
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
    /** @var array<int,array<string,array<string,ClassLikeDeclaration>>> Ordinal first shares the common rank-zero file map. */
    private array $sources = [];
    /** @var array<int,string> Only materialize report keys for verified sites, keyed by the retained declaration. */
    private array $keys = [];
    /** @var array<string,array<string,array{string,?string}>> */
    private array $identities = [];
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
            $this->index($body, $file, $name);
        }
        $this->complete = $this->selected() && $scope->judgesProjectMeasurement();
        if ($this->complete) {
            $this->facts = new UncontestedFacts($graph, $conflicts, $work, $seen);
        }
    }

    private function index(ClassLikeDeclaration $body, string $file, string $name): void
    {
        $logical = $body->declaration->logical;
        $rank = $body->declaration->ordinal->value;
        $this->work->growing(\count($this->sources));
        $this->work->growing(\count($this->sources[$rank] ?? []));
        $this->work->growing(\count($this->sources[$rank][$file] ?? []));
        $this->sources[$rank][$file][$logical->toCanonical()] = $body;
        $this->work->growing(\count($this->declared));
        $previous = $this->declared[$name] ?? null;
        if ($previous === null || strcmp($logical->toString(), $previous->toString()) < 0) {
            $this->declared[$name] = $logical;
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

    /** The edge's logical projection may have changed case independently of its physical source. */
    public function declaration(string $file, SymbolPath $physical, int $ordinal): ?ClassLikeDeclaration
    {
        $this->work->reserve(3);
        [$key] = $this->identity($physical);
        return $this->sources[$ordinal][$file][$key] ?? null;
    }

    public function key(ClassLikeDeclaration $body): string
    {
        $id = spl_object_id($body);
        if (!isset($this->keys[$id])) {
            $source = $body->declaration;
            $this->work->path($source->logical);
            $this->work->bytes(\strlen($source->file->value()), 6);
            $this->work->growing(\count($this->keys));
            $this->keys[$id] = $source->toCanonical();
        }
        return $this->keys[$id];
    }

    /** @return array{string,?string} Canonical rank key and display spelling for a verified internal target. */
    public function identity(SymbolPath $path): array
    {
        $this->work->reserve(1);
        $namespace = (string) $path->namespace;
        $type = (string) $path->type;
        if (isset($this->identities[$namespace][$type])) {
            return $this->identities[$namespace][$type];
        }
        $this->work->path($path);
        $this->work->growing(\count($this->identities));
        $this->work->growing(\count($this->identities[$namespace] ?? []));
        $spelling = $path->toString();
        return $this->identities[$namespace][$type] = [$path->toCanonical(), isset($this->declared[strtolower($spelling)]) ? $spelling : null];
    }
}
