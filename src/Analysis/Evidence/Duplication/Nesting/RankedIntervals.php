<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Duplication\Nesting;

/**
 * Token intervals of which none lies inside another, so they ascend by start
 * and by end alike. Each has a rank, its place in reporting order.
 */
final readonly class RankedIntervals
{
    /** @var list<int> ranks ascending */
    public array $order;

    /**
     * @param list<int> $starts ascending
     * @param list<int> $ends ascending
     * @param list<int> $ranks
     */
    public function __construct(
        private array $starts,
        private array $ends,
        private array $ranks,
    ) {
        sort($ranks, \SORT_NUMERIC);
        $this->order = $ranks;
    }

    /**
     * Keeps the intervals that lie inside no other one and inside none of `$wider`.
     *
     * @param list<int> $starts in any order
     * @param list<int> $ends
     * @param list<int> $ranks
     */
    public static function widest(array $starts, array $ends, array $ranks, self $wider): self
    {
        array_multisort($starts, \SORT_ASC, \SORT_NUMERIC, $ends, \SORT_DESC, \SORT_NUMERIC, $ranks);
        $kept = [[], [], []];
        $lastEnd = -1;
        foreach ($starts as $index => $start) {
            $end = $ends[$index];
            if ($end > $lastEnd && !$wider->holds($start, $end)) {
                $kept[0][] = $start;
                $kept[1][] = $end;
                $kept[2][] = $ranks[$index];
            }
            $lastEnd = max($lastEnd, $end);
        }

        return new self(...$kept);
    }

    /** @return list<int> ranks of the intervals inside [start, end) */
    public function within(int $start, int $end): array
    {
        $ranks = [];
        $count = \count($this->starts);
        for ($index = $this->firstAtOrAfter($start); $index < $count && $this->ends[$index] <= $end; $index++) {
            $ranks[] = $this->ranks[$index];
        }

        return $ranks;
    }

    /** @return list<array{int, int}> */
    public function spans(): array
    {
        return array_map(static fn(int $start, int $end): array => [$start, $end], $this->starts, $this->ends);
    }

    private function holds(int $start, int $end): bool
    {
        // Among the intervals starting early enough the last one reaches furthest
        $index = $this->firstAtOrAfter($start + 1) - 1;

        return $index >= 0 && $this->ends[$index] >= $end;
    }

    private function firstAtOrAfter(int $start): int
    {
        $low = 0;
        $high = \count($this->starts);
        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            if ($this->starts[$middle] < $start) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        return $low;
    }
}
