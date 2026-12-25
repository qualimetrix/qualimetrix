<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Duplication\Nesting;

/**
 * Which copies lie inside a copy of a longer match in the same file, and
 * which matches the longest such cover has to answer for.
 *
 * A cover names the other places of the matches nested in it, because a match
 * whose copies are all covered reports nothing of its own and the link between
 * its files would vanish.
 *
 * Matches are expected as the last coverage reduction returns them: no two hold the same interval, and the copies of one match
 * ascend and do not overlap. Two intervals are then nested exactly when one
 * lies inside the other and they differ in length. A packed position plus a length is
 * the position of the interval's end, which never reaches the next file, so
 * intervals compare without unpacking.
 */
final class NestedCopies
{
    /** @var list<int> copy id of the first copy of each match */
    private array $firstIds = [];

    /** @var array<int, array<int, true>> cover's copy id => matches nested in that copy */
    private array $nestedMatches = [];

    /** @var array<int, true> */
    private array $covered = [];

    /** @param list<array{int, list<int>}> $matches Token length and packed copy positions */
    public function __construct(array $matches)
    {
        $starts = [];
        $lengths = [];
        $matchOf = [];
        foreach ($matches as $match => [$length, $copies]) {
            $this->firstIds[] = \count($starts);
            foreach ($copies as $start) {
                $starts[] = $start;
                $lengths[] = $length;
                $matchOf[] = $match;
            }
        }

        $ids = array_keys($starts);
        array_multisort($starts, \SORT_ASC, \SORT_NUMERIC, $lengths, \SORT_DESC, \SORT_NUMERIC, $ids);
        $this->assignCovers($starts, $lengths, $ids, $matchOf);
    }

    public function isCovered(int $match, int $copy): bool
    {
        return isset($this->covered[$this->firstIds[$match] + $copy]);
    }

    /** @return list<int> matches this copy answers for, ascending */
    public function nestedIn(int $match, int $copy): array
    {
        $nested = array_keys($this->nestedMatches[$this->firstIds[$match] + $copy] ?? []);
        sort($nested);

        return $nested;
    }

    /**
     * Copies arrive by start, the longer first, so every cover of a copy
     * precedes it. The uncovered ones seen so far ascend by end as well as by
     * start, across files too, which makes the covers of a copy a run at the
     * end of that list.
     *
     * @param list<int> $starts
     * @param list<int> $lengths
     * @param list<int> $ids
     * @param list<int> $matchOf by copy id
     */
    private function assignCovers(array $starts, array $lengths, array $ids, array $matchOf): void
    {
        $uncovered = [];
        $lastEnd = -1;
        foreach ($starts as $rank => $start) {
            $end = $start + $lengths[$rank];
            if ($end > $lastEnd) {
                $uncovered[] = $rank;
                $lastEnd = $end;
                continue;
            }

            $cover = self::longestCover($rank, $uncovered, $starts, $lengths);
            $this->covered[$ids[$rank]] = true;
            $this->nestedMatches[$ids[$cover]][$matchOf[$ids[$rank]]] = true;
        }
    }

    /**
     * The longest of the uncovered copies that hold `$copy`, the first of
     * equally long ones.
     *
     * @param list<int> $uncovered
     * @param list<int> $starts
     * @param list<int> $lengths
     */
    private static function longestCover(int $copy, array $uncovered, array $starts, array $lengths): int
    {
        $end = $starts[$copy] + $lengths[$copy];
        $cover = $copy;
        for ($index = \count($uncovered) - 1; $index >= 0; $index--) {
            $candidate = $uncovered[$index];
            if ($starts[$candidate] + $lengths[$candidate] < $end) {
                break;
            }
            if ($lengths[$candidate] >= $lengths[$cover]) {
                $cover = $candidate;
            }
        }

        return $cover;
    }
}
