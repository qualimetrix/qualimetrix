<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Retention;

use InvalidArgumentException;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\History\HistoryCategory;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\History\HistoryEntry;

final class HistoryRetention
{
    private const int KEEP_PER_SCOPE = 5;
    private const int MAX_AGE_SECONDS = 30 * 86400;

    /**
     * @param list<HistoryEntry> $entries One project's inventory across all builds.
     *
     * @return list<int> Publication orders to remove, in ascending order.
     */
    public function removals(array $entries, HistoryAction $action, int $now): array
    {
        if ($now < 0) {
            throw new InvalidArgumentException('Expected nonnegative retention time.');
        }

        $counts = [];
        $remove = [];
        foreach ($this->newestFirst($entries) as $entry) {
            if ($entry->category === HistoryCategory::Pin) {
                continue;
            }

            if ($this->removeUnpinned($entry, $action, $now, $counts)) {
                $remove[] = $entry->order;
            }
        }

        return array_reverse($remove);
    }

    /** @param array<array-key, int> $counts */
    private function removeUnpinned(HistoryEntry $entry, HistoryAction $action, int $now, array &$counts): bool
    {
        return match ($action) {
            HistoryAction::Clear => true,
            HistoryAction::Age => $now - $entry->publishedAt > self::MAX_AGE_SECONDS,
            HistoryAction::Prune => $this->beyondLimit($counts, $entry->scope),
            HistoryAction::Trim => $entry->category === HistoryCategory::Automatic
                && $this->beyondLimit($counts, $entry->scope),
        };
    }

    /**
     * @param array<mixed> $entries
     *
     * @return array<int, HistoryEntry>
     */
    private function newestFirst(array $entries): array
    {
        if (!array_is_list($entries)) {
            throw new InvalidArgumentException('Expected a list of snapshot history entries.');
        }

        $ordered = [];
        foreach ($entries as $entry) {
            if (!$entry instanceof HistoryEntry) {
                throw new InvalidArgumentException('Expected a snapshot history entry.');
            }
            if (isset($ordered[$entry->order])) {
                throw new InvalidArgumentException('Expected unique snapshot publication orders.');
            }
            $ordered[$entry->order] = $entry;
        }
        krsort($ordered);

        return $ordered;
    }

    /** @param array<array-key, int> $counts */
    private function beyondLimit(array &$counts, string $scope): bool
    {
        $counts[$scope] = ($counts[$scope] ?? 0) + 1;

        return $counts[$scope] > self::KEEP_PER_SCOPE;
    }
}
