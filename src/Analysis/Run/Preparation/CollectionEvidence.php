<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Preparation;

use Qualimetrix\Analysis\Run\Contract\Collection\SourceOutcome;

/** Parser inputs in discovery order. Slot ordinals are local to each attempt. */
final readonly class CollectionEvidence
{
    /**
     * @param list<SourceOutcome> $outcomes
     * @param list<string> $removedPaths Published paths in trait rejection order
     * @param list<string> $inspectionFailures Published paths before coverage deduplication
     */
    public function __construct(
        public array $outcomes,
        public array $removedPaths,
        public array $inspectionFailures,
    ) {}

    /** Discovery and external inputs still need independent verification. */
    public function hasCompleteProof(): bool
    {
        if ($this->removedPaths !== [] || $this->inspectionFailures !== []) {
            return false;
        }
        foreach ($this->outcomes as $outcome) {
            if ($outcome->proof === null) {
                return false;
            }
        }

        return true;
    }
}
