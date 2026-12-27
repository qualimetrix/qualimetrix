<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Observation;

use Qualimetrix\Analysis\Policy\Architecture\GroupCycle\Explanation\ViewCycles;

/**
 * What {@see LayerEvidenceCollector}'s walk over the dependency graph
 * observed, before it is merged with the class walk.
 *
 * @phpstan-import-type SymbolSets from LayerEvidence
 */
final readonly class EdgeWalkEvidence
{
    /**
     * @param array{forbidden: list<LayerEdge>, internal: list<LayerEdge>, cyclic: list<LayerEdge>, leak: list<LayerEdge>} $edges Disjoint verdicts in graph order.
     * @param array{sourceEdges: int, targetEdges: int, classes: array<string, string>, undecidable: array<string, string>, doubted: array<string, string>} $coverageState
     * @param array<string, int> $assignedHits Layer name => dependency-edge ends assigned to it.
     * @param SymbolSets $symbolSets Layer name => set of canonical edge ends, per column; see
     *                               {@see LayerEvidence::__construct()} for what each column holds.
     * @param array<string, string> $excludedNames Canonical excluded symbol => display FQN.
     */
    public function __construct(
        public array $edges,
        public array $coverageState,
        public array $assignedHits,
        public array $symbolSets,
        public array $excludedNames,
        public ?ViewCycles $cycles = null,
    ) {}
}
