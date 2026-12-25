<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Duplication\Nesting;

use Qualimetrix\Analysis\Evidence\Duplication\Matching\DuplicateBlock;
use Qualimetrix\Analysis\Evidence\Duplication\Matching\DuplicateLocation;

/**
 * The places a copy names for the matches nested in it: the copies of those
 * matches that no copy of its own match holds, without the ones lying inside
 * a wider place.
 *
 * A core shared by thousands of files is nested in thousands of longer
 * matches. Each needs a handful of its places and their number, so the core's
 * copies are put in reporting order once and never listed per longer match.
 */
final class PartialPlaces
{
    /** @var array<int, array<int, int>> rank of each copy in reporting order, by match */
    private array $ranks = [];

    /** @var list<DuplicateLocation> by rank */
    private array $locations = [];

    /** @var array<int, RankedIntervals> by match, the ones shared between nestings */
    private array $widespread = [];

    /** @var array<string, NestedMatchPlaces> */
    private array $placesByNesting = [];

    /** @var array<string, array{list<DuplicateLocation>, int}> copies of one match mostly nest the same matches */
    private array $named = [];

    /**
     * @param list<array{int, list<int>}> $matches Token length and packed copy positions, the longest first
     * @param list<list<DuplicateLocation>> $locations by match and copy
     */
    public function __construct(private readonly array $matches, array $locations)
    {
        $sameLength = [];
        foreach ($matches as $match => [$length]) {
            $sameLength[] = $match;
            if ($length !== ($matches[$match + 1][0] ?? null)) {
                $this->rank($sameLength, $locations);
                $sameLength = [];
            }
        }
    }

    /**
     * The first places within the limit, the widest first, and how many there are.
     *
     * @param list<int> $nested ascending matches nested in one copy of `$match`
     *
     * @return array{list<DuplicateLocation>, int}
     */
    public function of(int $match, array $nested): array
    {
        if ($nested === []) {
            return [[], 0];
        }

        $nesting = implode(',', $nested);

        return $this->named[$match . ':' . $nesting] ??= $this->name($match, $nesting, $nested);
    }

    /**
     * @param non-empty-list<int> $nested
     *
     * @return array{list<DuplicateLocation>, int}
     */
    private function name(int $match, string $nesting, array $nested): array
    {
        $places = $this->placesByNesting[$nesting] ??= $this->placesOf($nested);
        [$length, $copies] = $this->matches[$match];
        [$ranks, $total] = $places->outside($copies, $length, DuplicateBlock::NAMED_PLACE_LIMIT);

        return [array_map(fn(int $rank): DuplicateLocation => $this->locations[$rank], $ranks), $total];
    }

    /**
     * The match with the most copies is shared by every nesting that has it;
     * only the others are laid out for this one.
     *
     * @param non-empty-list<int> $nested
     */
    private function placesOf(array $nested): NestedMatchPlaces
    {
        $widespread = $nested[0];
        foreach ($nested as $match) {
            if (\count($this->matches[$match][1]) > \count($this->matches[$widespread][1])) {
                $widespread = $match;
            }
        }

        $shared = $this->widespread[$widespread] ??= new RankedIntervals(...$this->intervals([$widespread]));
        $others = $this->intervals(array_values(array_diff($nested, [$widespread])));

        return new NestedMatchPlaces($shared, RankedIntervals::widest(...[...$others, $shared]));
    }

    /**
     * @param list<int> $matches
     *
     * @return array{list<int>, list<int>, list<int>} starts, ends and ranks of their copies
     */
    private function intervals(array $matches): array
    {
        $starts = $ends = $ranks = [];
        foreach ($matches as $match) {
            [$length, $copies] = $this->matches[$match];
            foreach ($copies as $copy => $start) {
                $starts[] = $start;
                $ends[] = $start + $length;
                $ranks[] = $this->ranks[$match][$copy];
            }
        }

        return [$starts, $ends, $ranks];
    }

    /**
     * Longer matches first, then the order in which a block lists its copies.
     * Matches of one length are ranked at a time: sorting all copies at once
     * would hold several more lists of them at the peak of the search.
     *
     * @param list<int> $sameLength
     * @param list<list<DuplicateLocation>> $locations
     */
    private function rank(array $sameLength, array $locations): void
    {
        $paths = $lines = $starts = $slots = [];
        foreach ($sameLength as $match) {
            $this->ranks[$match] = $this->matches[$match][1];
            foreach ($this->matches[$match][1] as $copy => $start) {
                $paths[] = $locations[$match][$copy]->pathString();
                $lines[] = $locations[$match][$copy]->startLine;
                $starts[] = $start;
                $slots[] = [$match, $copy];
            }
        }
        array_multisort($paths, \SORT_ASC, \SORT_STRING, $lines, \SORT_ASC, \SORT_NUMERIC, $starts, \SORT_ASC, \SORT_NUMERIC, $slots);
        foreach ($slots as [$match, $copy]) {
            $this->ranks[$match][$copy] = \count($this->locations);
            $this->locations[] = $locations[$match][$copy];
        }
    }
}
