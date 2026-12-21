<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Preparation;

use Qualimetrix\Analysis\Run\Contract\Configuration\GeneratedFilePolicy;
use Qualimetrix\Analysis\Run\Discovery\Observation\SelectedCandidate;
use Qualimetrix\Analysis\Run\Discovery\Observation\SelectionEvidence;
use Qualimetrix\Analysis\Run\Discovery\Observation\SelectionFacts;

/** Integer rows refer to this collection's discovery order, never to an attempt-local ordinal. */
final readonly class PreparedSelection
{
    /** @param list<SelectedCandidate|int> $candidates */
    private function __construct(
        public SelectionFacts $facts,
        public GeneratedFilePolicy $policy,
        public ?CollectionEvidence $collection,
        public array $candidates,
        public ?string $problem,
    ) {}

    public static function reconcile(
        GeneratedFilePolicy $policy,
        SelectionEvidence $selection,
        DiscoveryResult $result,
        ?CollectionEvidence $collection,
        ?string $problem,
    ): self {
        $problem ??= $selection->problem;
        if ($problem !== null || $collection === null || !$collection->hasCompleteProof()) {
            return new self($selection->facts, $policy, $collection, $selection->candidates, $problem ?? 'incomplete-collection');
        }
        $rows = self::compact($policy, $selection, $result, $collection);

        return new self($selection->facts, $policy, $collection, $rows ?? $selection->candidates, $rows === null ? 'inconsistent-collection' : null);
    }

    /** @return list<SelectedCandidate|int>|null */
    private static function compact(GeneratedFilePolicy $policy, SelectionEvidence $selection, DiscoveryResult $result, CollectionEvidence $collection): ?array
    {
        $rows = [];
        $index = 0;
        if (\count($collection->outcomes) !== \count($result->eligiblePaths)) {
            return null;
        }
        $expected = $policy === GeneratedFilePolicy::Include ? 'include' : 'eligible';
        foreach ($selection->candidates as $row) {
            if (!\in_array($row->decision, ['include', 'eligible'], true)) {
                $rows[] = $row;
                continue;
            }
            if ($row->decision !== $expected || !$collection->agreesAt($index, $row, $policy)) {
                return null;
            }
            if ($row->published !== $result->eligiblePaths[$index]->value()) {
                return null;
            }
            $rows[] = $index++;
        }

        return $index === \count($collection->outcomes) ? $rows : null;
    }
}
