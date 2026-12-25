<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Duplication\Matching;

/**
 * Which copies lie inside a copy of a longer match in the same file, and
 * which places the longest such cover has to name for them.
 *
 * A cover names the other places of the matches nested in it, because a
 * match whose copies are all covered reports nothing of its own and the link
 * between its files would vanish. A place inside a copy of the cover's own
 * match, or inside a wider place, is not named again.
 *
 * Matches are expected as {@see DuplicateMatchCandidates::withoutSubsumed()}
 * returns them: no two hold the same interval, and the copies of one match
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

    /** @var array<string, list<DuplicateLocation>> copies of one match mostly nest the same matches */
    private array $placesByNesting = [];

    /** @param list<array{int, list<int>}> $matches Token length and packed copy positions */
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
     * The places a copy names for the matches nested in it, widest first.
     *
     * @param list<list<DuplicateLocation>> $locations by match and copy
     *
     * @return list<DuplicateLocation>
     */
    public function partialCopies(int $match, int $copy, array $locations): array
    {
        $nested = array_keys($this->nestedMatches[$this->firstIds[$match] + $copy] ?? []);
        if ($nested === []) {
            return [];
        }
        sort($nested);

        return $this->placesByNesting[$match . ':' . implode(',', $nested)] ??= $this->places($match, $nested, $locations);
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
     *
     * @return list<DuplicateLocation>
     */
    private function places(int $match, array $nested, array $locations): array
    {
        $starts = [];
        $lengths = [];
        $places = [];
        foreach ($nested as $other) {
            $length = $this->matches[$other][0];
            foreach ($this->copiesOutside($other, $match) as $copy => $start) {
                $starts[] = $start;
                $lengths[] = $length;
                $places[] = $locations[$other][$copy];
            }
        }

        return self::widest($starts, $lengths, $places);
    }

    /**
     * The places lying inside no other of them.
     *
     * @param list<int> $starts
     * @param list<int> $lengths
     * @param list<DuplicateLocation> $places
     *
     * @return list<DuplicateLocation>
     */
    private static function widest(array $starts, array $lengths, array $places): array
    {
        $ranks = array_keys($starts);
        array_multisort($starts, \SORT_ASC, \SORT_NUMERIC, $lengths, \SORT_DESC, \SORT_NUMERIC, $ranks);
        $widest = [];
        $lastEnd = -1;
        foreach ($starts as $index => $start) {
            if ($start + $lengths[$index] > $lastEnd) {
                $lastEnd = $start + $lengths[$index];
                $widest[] = [$lengths[$index], $places[$ranks[$index]]];
            }
        }
        usort($widest, static fn(array $a, array $b): int => [$b[0], $a[1]->pathString(), $a[1]->startLine] <=> [$a[0], $b[1]->pathString(), $b[1]->startLine]);

        return array_column($widest, 1);
    }

    /**
     * Copies of a nested match that no copy of its cover's match holds. Both
     * lists ascend, so one pass over each is enough.
     *
     * @return array<int, int> copy index => packed position
     */
    private function copiesOutside(int $nested, int $match): array
    {
        [$length, $starts] = $this->matches[$nested];
        [$coverLength, $covers] = $this->matches[$match];
        $outside = [];
        $cover = 0;
        foreach ($starts as $copy => $start) {
            while (isset($covers[$cover + 1]) && $covers[$cover + 1] <= $start) {
                $cover++;
            }
            if ($covers[$cover] > $start || $covers[$cover] + $coverLength < $start + $length) {
                $outside[$copy] = $start;
            }
        }

        return $outside;
    }
}
