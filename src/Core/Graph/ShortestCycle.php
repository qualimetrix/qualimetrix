<?php

declare(strict_types=1);

namespace Qualimetrix\Core\Graph;

final class ShortestCycle
{
    /**
     * A shortest directed cycle through the start, including the closing vertex.
     * Ignores self-loops. Returns an empty list if no such cycle exists.
     * FIFO traversal with bytewise neighbour order breaks ties by the whole path.
     *
     * @param callable(string): iterable<string> $successors
     *
     * @return list<string>
     */
    public static function through(string $node, callable $successors): array
    {
        $queue = [$node];
        $predecessor = [$node => $node];
        for ($head = 0; isset($queue[$head]); ++$head) {
            $current = $queue[$head];
            foreach (self::ordered($successors($current)) as $target) {
                if ($target === $node && $current !== $node) {
                    return self::close($node, $current, $predecessor);
                }
                if (!isset($predecessor[$target])) {
                    $predecessor[$target] = $current;
                    $queue[] = $target;
                }
            }
        }

        return [];
    }

    /**
     * @param iterable<string> $targets
     *
     * @return list<string>
     */
    private static function ordered(iterable $targets): array
    {
        $unique = [];
        foreach ($targets as $target) {
            // Numeric string keys can become integers; retain the original value.
            $unique[$target] = $target;
        }
        sort($unique, \SORT_STRING);

        return $unique;
    }

    /**
     * @param array<string, string> $predecessor
     *
     * @return list<string>
     */
    private static function close(string $node, string $current, array $predecessor): array
    {
        $reverse = [$node];
        while ($current !== $node) {
            $reverse[] = $current;
            $current = $predecessor[$current];
        }
        $reverse[] = $node;

        return array_reverse($reverse);
    }
}
