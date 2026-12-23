<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Query\Diff;

use Closure;

/**
 * Cancel equal occurrences one at a time. Each section has a fixed column order.
 *
 * @phpstan-type Row array<string, string|int|bool|null>
 * @phpstan-type Changes array{added:list<Row>, removed:list<Row>, omitted:array{added:int, removed:int}}
 */
final class RowDiff
{
    public const array EMPTY = ['added' => [], 'removed' => [], 'omitted' => ['added' => 0, 'removed' => 0]];

    /**
     * @param list<Row> $before
     * @param list<Row> $after
     *
     * @return Changes
     */
    public static function rows(array $before, array $after, int $limit): array
    {
        return self::project($before, $after, $limit, static fn(array $row): array => $row);
    }

    /**
     * Sort shallow copies of the input lists so large graphs need no second table of edge records.
     *
     * @template T
     *
     * @param list<T> $before
     * @param list<T> $after
     * @param Closure(T): Row $row
     *
     * @return Changes
     */
    public static function project(array $before, array $after, int $limit, Closure $row): array
    {
        if ($before === $after) {
            return self::EMPTY;
        }
        $compare = static fn($a, $b): int => self::compare($row($a), $row($b));
        usort($before, $compare);
        usort($after, $compare);
        $result = self::EMPTY;
        $left = \count($before);
        $right = \count($after);
        $i = $j = 0;
        while ($i < $left || $j < $right) {
            $order = match (true) {
                $i === $left => 1,
                $j === $right => -1,
                default => $compare($before[$i], $after[$j]),
            };
            if ($order === 0) {
                ++$i;
                ++$j;
                continue;
            }
            if ($order < 0) {
                $side = 'removed';
                $item = $before[$i++];
            } else {
                $side = 'added';
                $item = $after[$j++];
            }
            if (\count($result[$side]) < $limit) {
                $result[$side][] = $row($item);
            } else {
                ++$result['omitted'][$side];
            }
        }

        return $result;
    }

    /**
     * Numeric-looking strings are byte identities. Null, false and zero are different facts.
     *
     * @param Row $left
     * @param Row $right
     */
    private static function compare(array $left, array $right): int
    {
        foreach ($left as $field => $value) {
            $other = $right[$field];
            if ($value === $other) {
                continue;
            }
            if (\is_string($value) && \is_string($other)) {
                return strcmp($value, $other);
            }

            $type = strcmp(\gettype($value), \gettype($other));

            return $type !== 0 ? $type : $value <=> $other;
        }

        return 0;
    }
}
