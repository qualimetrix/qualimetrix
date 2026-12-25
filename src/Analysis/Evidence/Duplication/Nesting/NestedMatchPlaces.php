<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Duplication\Nesting;

/**
 * The widest places of one set of matches nested together in longer copies.
 *
 * The match with the most copies is shared between all sets; this object adds
 * what the set changes about it. The merged order is read as far as some
 * longer match asks and kept, so a place lost to another member is passed
 * over once.
 *
 * Places are known by their rank in reporting order.
 */
final class NestedMatchPlaces
{
    /** @var array<int, true> copies of the widespread match inside a wider place of the set */
    private array $dropped = [];

    /** @var list<int> the merged order as far as it was read */
    private array $order = [];

    private int $nextWidespread = 0;
    private int $nextOther = 0;

    /**
     * @param RankedIntervals $widespread copies of the match with the most copies
     * @param RankedIntervals $others places of the other matches, none inside a copy of the first
     */
    public function __construct(
        private readonly RankedIntervals $widespread,
        private readonly RankedIntervals $others,
    ) {
        foreach ($others->spans() as [$start, $end]) {
            foreach ($widespread->within($start, $end) as $rank) {
                $this->dropped[$rank] = true;
            }
        }
    }

    /**
     * Ranks of the first places that no copy of a longer match holds, and the
     * number of all such places.
     *
     * @param list<int> $copies of the longer match
     *
     * @return array{list<int>, int}
     */
    public function outside(array $copies, int $length, int $limit): array
    {
        $held = [];
        foreach ($copies as $start) {
            foreach ([...$this->widespread->within($start, $start + $length), ...$this->others->within($start, $start + $length)] as $rank) {
                if (!isset($this->dropped[$rank])) {
                    $held[$rank] = true;
                }
            }
        }
        $total = \count($this->widespread->order) - \count($this->dropped) + \count($this->others->order);

        return [$this->firstExcept($held, $limit), $total - \count($held)];
    }

    /**
     * @param array<int, true> $held
     *
     * @return list<int>
     */
    private function firstExcept(array $held, int $limit): array
    {
        $first = [];
        for ($index = 0; $limit > 0; $index++) {
            $rank = $this->order[$index] ?? $this->readNext();
            if ($rank === null) {
                break;
            }
            if (!isset($held[$rank])) {
                $first[] = $rank;
                $limit--;
            }
        }

        return $first;
    }

    private function readNext(): ?int
    {
        while (isset($this->dropped[$this->widespread->order[$this->nextWidespread] ?? -1])) {
            $this->nextWidespread++;
        }
        $widespread = $this->widespread->order[$this->nextWidespread] ?? \PHP_INT_MAX;
        $other = $this->others->order[$this->nextOther] ?? \PHP_INT_MAX;
        if ($widespread === $other) {
            return null;
        }
        $widespread < $other ? $this->nextWidespread++ : $this->nextOther++;

        return $this->order[] = min($widespread, $other);
    }
}
