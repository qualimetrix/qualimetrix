<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Duplication\Matching;

/**
 * Which copies lie inside a copy of a longer match in the same file, and
 * which places the longest such cover has to name for them.
 *
 * A cover names the other places of the matches nested in it, because a match
 * whose copies are all covered reports nothing of its own and the link between
 * its files would vanish. The longest nested match comes first and each match
 * lists its copies in reporting order, so a place inside a wider one comes
 * after it and is left out by looking at the few places already named. Reading
 * stops at the limit, and nothing is kept per set of nested matches: a core
 * shared by thousands of files is nested in thousands of longer matches, and a
 * list of its copies for each of them grows with the square of the files.
 *
 * Matches are expected as {@see DuplicateMatchCandidates::withoutSubsumed()}
 * returns them: no two hold the same interval, and the copies of one match
 * ascend and do not overlap. Two intervals are then nested exactly when one
 * lies inside the other and they differ in length. A packed position plus a
 * length is the position of the interval's end, which never reaches the next
 * file, so intervals compare without unpacking.
 */
final class NestedCopies
{
    /** @var list<int> copy id of the first copy of each match */
    private array $firstIds = [];

    /** @var array<int, array<int, true>> cover's copy id => matches nested in that copy */
    private array $nestedMatches = [];

    /** @var array<int, true> */
    private array $covered = [];

    /** @var array<int, list<int>> copy indexes of a match in reporting order */
    private array $order = [];

    /** @param list<array{int, list<int>}> $matches Token length and packed copy positions, the longest first */
    public function __construct(private readonly array $matches)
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

    /**
     * What each copy of a match names: the places within the limit that the
     * match's other copies leave, and whether there are more.
     *
     * @param list<list<DuplicateLocation>> $locations by match and copy
     *
     * @return list<array{first: list<DuplicateLocation>, more: bool}>
     */
    public function partialCopies(int $match, array $locations): array
    {
        $copies = \count($this->matches[$match][1]);
        $room = max(0, DuplicateBlock::NAMED_PLACE_LIMIT - $copies + 1);
        $notes = [];
        $free = [];
        $byCopy = [];
        for ($copy = 0; $copy < $copies; $copy++) {
            $nested = $this->longestFirst(array_keys($this->nestedMatches[$this->firstIds[$match] + $copy] ?? []), $locations);
            $byCopy[] = $notes[implode(',', $nested)] ??= $this->note($match, $nested, $room, $locations, $free);
        }

        return $byCopy;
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

    /**
     * @param list<int> $nested
     * @param list<list<DuplicateLocation>> $locations
     * @param array<int, array{copies: list<int>, order: list<int>, read: int}> $free
     *
     * @return array{first: list<DuplicateLocation>, more: bool}
     */
    private function note(int $match, array $nested, int $room, array $locations, array &$free): array
    {
        $first = $spans = [];
        foreach ($nested as $other) {
            [$length, $starts] = $this->matches[$other];
            $free[$other] ??= ['copies' => [], 'order' => $this->orderOf($other, $locations), 'read' => 0];
            for ($index = 0; ($copy = $this->freeCopy($match, $other, $index, $free[$other])) !== null; $index++) {
                $start = $starts[$copy];
                if (self::isInside($spans, $start, $start + $length)) {
                    continue;
                }
                if (\count($first) === $room) {
                    return ['first' => $first, 'more' => true];
                }
                $first[] = $locations[$other][$copy];
                $spans[] = [$start, $start + $length];
            }
        }

        return ['first' => $first, 'more' => false];
    }

    /**
     * The copy of `$other` at `$index` among those no copy of `$match` holds.
     * The held ones are passed over once for all copies of `$match`.
     *
     * @param array{copies: list<int>, order: list<int>, read: int} $free
     */
    private function freeCopy(int $match, int $other, int $index, array &$free): ?int
    {
        while (!isset($free['copies'][$index])) {
            $copy = $free['order'][$free['read']++] ?? null;
            if ($copy === null) {
                return null;
            }
            if (!$this->holds($match, $this->matches[$other][1][$copy], $this->matches[$other][0])) {
                $free['copies'][] = $copy;
            }
        }

        return $free['copies'][$index];
    }

    private function holds(int $match, int $start, int $length): bool
    {
        [$ownLength, $copies] = $this->matches[$match];
        $low = 0;
        $high = \count($copies);
        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            if ($copies[$middle] <= $start) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        return $low > 0 && $copies[$low - 1] + $ownLength >= $start + $length;
    }

    /** @param list<array{int, int}> $spans */
    private static function isInside(array $spans, int $start, int $end): bool
    {
        return array_any($spans, static fn(array $span): bool => $span[0] <= $start && $end <= $span[1]);
    }

    /**
     * Equally long matches go by their first copy: their own order follows the
     * order the files were read in.
     *
     * @param list<int> $nested
     * @param list<list<DuplicateLocation>> $locations
     *
     * @return list<int>
     */
    private function longestFirst(array $nested, array $locations): array
    {
        usort($nested, function (int $a, int $b) use ($locations): int {
            $byLength = $this->matches[$b][0] <=> $this->matches[$a][0];

            return $byLength !== 0 ? $byLength : DuplicateBlock::compare(
                $locations[$a][$this->orderOf($a, $locations)[0]],
                $locations[$b][$this->orderOf($b, $locations)[0]],
            );
        });

        return $nested;
    }

    /**
     * @param list<list<DuplicateLocation>> $locations
     *
     * @return list<int>
     */
    private function orderOf(int $match, array $locations): array
    {
        if (!isset($this->order[$match])) {
            $copies = $locations[$match];
            uasort($copies, DuplicateBlock::compare(...));
            $this->order[$match] = array_keys($copies);
        }

        return $this->order[$match];
    }
}
