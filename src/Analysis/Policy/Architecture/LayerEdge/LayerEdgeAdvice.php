<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerEdge;

use LogicException;
use Qualimetrix\Analysis\Finding\Contract\Cycle\CycleExplanationInterface;
use Qualimetrix\Analysis\Policy\Architecture\Observation\LayerEdge;
use Qualimetrix\Analysis\Policy\Architecture\Observation\LayerEvidence;

/** One producer and view. A wide routing list is shared across all destinations. */
final class LayerEdgeAdvice
{
    /** @var array<string, array{?string, string}> */
    private array $sources = [];

    /** @var array<string, array<string, CycleExplanationInterface|string>> */
    private array $directions = [];

    /** @param class-string<LayerEdgeFinding> $finding */
    public function __construct(
        private readonly LayerEvidence $evidence,
        private readonly string $finding,
        private readonly bool $observed,
    ) {}

    /** @return array{?string, string} */
    private function sourceAdvice(string $from): array
    {
        if (!isset($this->sources[$from])) {
            $targets = $this->observed ? $this->evidence->architecture->policy()->allowedTargets($from) : [];
            $text = $this->finding::adviceForSource($from, $targets);
            $this->sources[$from] = [$text, hash('sha256', $text ?? '')];
        }

        return $this->sources[$from];
    }

    public function forEdge(LayerEdge $edge): CycleExplanationInterface|string
    {
        $from = $edge->fromMatch->layerName;
        $to = $edge->toMatch->layerName;
        [$text, $digest] = $this->sourceAdvice($from);
        if (!$edge->joinsCycles || $this->evidence->cycles === null) {
            return $text ?? throw new LogicException('A group cycle finding requires an edge that joins cycles, and cycle evidence.');
        }

        return $this->directions[$from][$to] ??= ($this->observed
            ? $this->evidence->cycles->observed($from, $to, $text, $digest)
            : $this->evidence->cycles->allowed($from, $to, $text, $digest))
            ?? $text ?? throw new LogicException('A group cycle finding requires a cyclic direction.');
    }
}
