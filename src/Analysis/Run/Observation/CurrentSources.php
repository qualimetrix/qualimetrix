<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Observation;

use Qualimetrix\Analysis\Run\Contract\Observation\RosterRecords;
use Qualimetrix\Analysis\Run\Discovery\Observation\SelectedCandidate;
use Qualimetrix\Analysis\Run\Discovery\Observation\SelectionEvidence;

/** @phpstan-import-type Projection from RosterRecords */
final readonly class CurrentSources
{
    public function __construct(private bool $verify) {}

    /**
     * @param Projection $roster
     *
     * @return array{?string,?string}
     */
    public function compare(SelectionEvidence $live, array $roster): array
    {
        $saved = $roster['selection'];
        if (!self::sameRoutes($live, $saved)) {
            return ['roots', null];
        }
        if (\count($live->candidates) !== \count($saved['candidates'])) {
            return ['selection', null];
        }
        foreach ($live->candidates as $offset => $candidate) {
            // RosterRecords has checked compact indices in contiguous discovery order.
            $row = $saved['candidates'][$offset];
            $reason = \is_int($row)
                ? $this->winner($candidate, $roster, $row)
                : self::decision($candidate, $row);
            if ($reason !== null) {
                return [$reason, $candidate->published];
            }
        }

        return [null, null];
    }

    /** @param array<string,mixed> $saved */
    private static function sameRoutes(SelectionEvidence $live, array $saved): bool
    {
        $facts = $live->facts;
        foreach ($facts->roots as $index => [$input, $kind]) {
            if (($saved['roots'][$index] ?? null) !== [$input, $kind->name]) {
                return false;
            }
        }

        return \count($facts->roots) === \count($saved['roots'])
            && $facts->addresses?->addresses === $saved['addresses'] && $facts->addresses?->links === $saved['links'];
    }

    /**
     * Generated exclusions and discarded aliases have no parser digest. Compare the
     * actual classification and both targets; an alias shares its winner's bytes.
     *
     * @param array<string,mixed> $saved
     */
    private static function decision(SelectedCandidate $live, array $saved): ?string
    {
        return $live->input === $saved['input'] && $live->published === $saved['published']
            && $live->walkName === $saved['walkName'] && $live->decision === $saved['decision']
            && $live->linkFlags === $saved['linkFlags'] && $live->regularTarget === $saved['regularTarget']
            && $live->linkTarget === $saved['linkTarget'] ? null : 'selection';
    }

    /** @param Projection $roster */
    private function winner(SelectedCandidate $live, array $roster, int $index): ?string
    {
        $saved = $roster['outcomes'][$index];
        $proof = $saved->proof;
        if ($proof === null || !$saved->isValid()) {
            return 'proof';
        }
        if (!self::matchesSlot($live, $roster, $index)) {
            return 'selection';
        }
        if (!is_readable($live->input)) {
            return 'unreadable';
        }
        $binding = $proof->binding;
        $before = [$binding->device, $binding->inode, $binding->size, $binding->mtime];
        if (!$this->verify && $before === self::stat($live)) {
            return null;
        }

        return (new CurrentSourceDigest($proof->sha256, $proof->length, $proof->generated))->compare($live);
    }

    /** @param Projection $roster */
    private static function matchesSlot(SelectedCandidate $live, array $roster, int $index): bool
    {
        $saved = $roster['outcomes'][$index];
        $bit = $roster['selection']['winnerLinks'][$index];

        return \in_array($live->decision, ['eligible', 'include'], true)
            && $live->input === $saved->slot->lexicalPath->value()
            && $live->published === $saved->slot->publishedPath->value()
            && $bit === ($live->linkFlags[0] ? '1' : '0')
            && $live->binding !== null && $live->binding['canonicalPath'] === $saved->slot->binding?->canonicalPath;
    }

    /** @return array{int,int,int,int}|null */
    private static function stat(SelectedCandidate $live): ?array
    {
        $now = $live->binding;

        return $now === null ? null : [$now['device'], $now['inode'], $now['size'], $now['mtime']];
    }
}
