<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Query\Metrics;

use Closure;

/** Rank the observed population before projecting any limited lists. */
final readonly class MetricRanking
{
    /** @param Closure(int):void $checkpoint */
    public function __construct(
        private RankCriteria $criteria,
        private int $limit,
        private Closure $checkpoint,
        private ?MetricJoin $join,
    ) {}

    /**
     * @param list<array<string,mixed>> $rows
     *
     * @return array<string,mixed>
     */
    public function answer(array $rows): array
    {
        $population = new RankPopulation($this->criteria->minimum);
        $ordered = $eligible = $missing = $nonfinite = [];
        ($this->checkpoint)(256 * \count($rows));
        foreach ($rows as $row) {
            $subject = $row['subject'];
            if (!$population->accepts($row['status'], $row['quality'], $row['value'])) {
                if ($this->join !== null && $row['status'] === 'missing') {
                    $missing[$subject] = true;
                } elseif ($this->join !== null && $row['value'] === null) {
                    $nonfinite[$subject] = true;
                }
                continue;
            }
            if ($this->includeSubject($subject, $eligible)) {
                $ordered[] = $row;
            }
        }
        ($this->checkpoint)(96 * \count($ordered));
        usort($ordered, $this->compare(...));
        $answer = [
            'key' => $this->criteria->key,
            'level' => $this->criteria->level,
            'minimum' => $this->criteria->minimum,
            'totals' => $population->totals(),
        ];
        if ($this->join !== null) {
            $answer['join'] = $this->join->summary($eligible, $missing, $nonfinite);
        }
        $answer['rows'] = $this->preview($ordered);

        return $answer;
    }

    /** @param array<string,true> $eligible */
    private function includeSubject(string $subject, array &$eligible): bool
    {
        if ($this->join === null) {
            return true;
        }
        // Join totals include eligible subjects even when they have no qualifying sites.
        $eligible[$subject] = true;

        return $this->join->countFor($subject) > 0;
    }

    /**
     * @param array<string,mixed> $left
     * @param array<string,mixed> $right
     */
    private function compare(array $left, array $right): int
    {
        if ($this->join !== null && $this->criteria->mode === 'consumers') {
            $owners = $this->join->countFor($right['subject']) <=> $this->join->countFor($left['subject']);
            if ($owners !== 0) {
                return $owners;
            }
        }
        $value = RecordedNumber::compare($right['value'], $left['value']);

        return $value === 0 ? strcmp($left['subject'], $right['subject']) : $value;
    }

    /**
     * @param list<array<string,mixed>> $ordered
     *
     * @return array{items:list<array<string,mixed>>,total:int,omitted:int}
     */
    private function preview(array $ordered): array
    {
        $total = \count($ordered);
        $take = min($total, $this->limit);
        ($this->checkpoint)(32 * $take);
        $items = [];
        for ($i = 0; $i < $take; ++$i) {
            $row = $ordered[$i];
            if ($this->join !== null) {
                ($this->checkpoint)(2048);
                $row['join'] = $this->join->preview($row['subject']);
            }
            $items[] = $row;
        }

        return ['items' => $items, 'total' => $total, 'omitted' => $total - $take];
    }
}
