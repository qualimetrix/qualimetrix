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
        /** One byte per compact winner, indexed by discovery position. */
        public string $winnerLinks = '',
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
        $compact = self::compact($policy, $selection, $result, $collection);

        return new self($selection->facts, $policy, $collection, $compact[0] ?? $selection->candidates, $compact === null ? 'inconsistent-collection' : null, $compact[1] ?? '');
    }

    /** @return array{list<SelectedCandidate|int>, string}|null */
    private static function compact(GeneratedFilePolicy $policy, SelectionEvidence $selection, DiscoveryResult $result, CollectionEvidence $collection): ?array
    {
        $rows = [];
        $links = '';
        $index = 0;
        if (\count($collection->outcomes) !== \count($result->eligiblePaths)) {
            return null;
        }
        foreach ($selection->candidates as $row) {
            if (!\in_array($row->decision, ['include', 'eligible'], true)) {
                $rows[] = $row;
                continue;
            }
            if (!$collection->agreesAt($index, $row, $policy)) {
                return null;
            }
            if ($row->published !== $result->eligiblePaths[$index]->value()) {
                return null;
            }
            $links .= $row->linkFlags[0] ? '1' : '0';
            $rows[] = $index++;
        }

        return $index === \count($collection->outcomes) ? [$rows, $links] : null;
    }
}
