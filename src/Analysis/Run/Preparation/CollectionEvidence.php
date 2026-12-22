<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Preparation;

use Qualimetrix\Analysis\Run\Contract\Collection\SourceOutcome;
use Qualimetrix\Analysis\Run\Contract\Configuration\GeneratedFilePolicy;
use Qualimetrix\Analysis\Run\Discovery\Observation\SelectedCandidate;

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

    public function agreesAt(int $index, SelectedCandidate $row, GeneratedFilePolicy $policy): bool
    {
        $outcome = $this->outcomes[$index] ?? null;
        $proof = $outcome?->proof;
        if ($proof === null || !$outcome->isValid() || !$policy->accepts($proof->generated)) {
            return false;
        }
        if (!$this->confirmedWinner($row, $policy)) {
            return false;
        }
        $binding = $proof->binding;

        return $row->input === $outcome->slot->lexicalPath->value()
            && $row->published === $outcome->slot->publishedPath->value()
            && $row->binding === [
                'canonicalPath' => $binding->canonicalPath,
                'device' => $binding->device,
                'inode' => $binding->inode,
                'size' => $binding->size,
                'mtime' => $binding->mtime,
                'ctime' => $binding->ctime,
            ];
    }

    private function confirmedWinner(SelectedCandidate $row, GeneratedFilePolicy $policy): bool
    {
        $expected = $policy === GeneratedFilePolicy::Include ? 'include' : 'eligible';

        return $row->decision === $expected && $row->problem() === null;
    }
}
