<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Query;

use LogicException;
use SplPriorityQueue;
use UnderflowException;

/**
 * One operation on the unmarked part of a selected component.
 *
 * @phpstan-type Links array<string,array{string,string,int,int}>
 * @phpstan-type Cut array<string,true>
 * @phpstan-type Cost array{classPairs:int,references:int}
 */
final class CycleCut
{
    /** @var array<string,int> */
    private array $visited = [];
    private int $stamp = 0;

    public function __construct(private int $steps = 5_000_000) {}

    /**
     * Keys are ordered endpoint names separated by NUL. Each value carries the endpoints and both costs.
     *
     * @param Links $links
     *
     * @return array{cut:Cut,cost:Cost,minimality:string,lowerBound?:Cost,referenceBoundAtEqualPairs?:bool,restorationComplete?:bool}|null
     */
    public function solve(array $links, int $originalSize): ?array
    {
        ksort($links, \SORT_STRING);
        $parts = CycleComponents::internalLinks($links);
        if ($parts === []) {
            return null;
        }
        $cut = $cyclic = [];
        $exact = $originalSize <= 18;
        foreach ($parts as [$names, $internal]) {
            $cut += $exact ? self::exact($names, $internal) : self::greedy($names, $internal);
            $cyclic += $internal;
        }
        $details = ['minimality' => 'proven'];
        if (!$exact) {
            $details = [
                'minimality' => 'not_proven',
                'lowerBound' => self::bound($parts),
                'referenceBoundAtEqualPairs' => true,
                'restorationComplete' => $this->restore($cyclic, $cut),
            ];
        }

        return [
            'cut' => $cut,
            'cost' => self::cost(array_intersect_key($links, $cut)),
        ] + $details;
    }

    /**
     * Positive costs make an optimal cut the backward links of some order.
     * Earlier links occupy higher bits: at equal cost the first differing link wins.
     *
     * @param list<string> $names
     * @param Links $links
     *
     * @return Cut
     */
    private static function exact(array $names, array $links): array
    {
        $rank = array_flip($names);
        $arcs = [];
        $i = 0;
        foreach ($links as [$from, $to, $pairs, $references]) {
            $arcs[1 << $rank[$from]][] = [1 << $rank[$to], $pairs, $references, intdiv($i, 8), 128 >> ($i % 8)];
            ++$i;
        }
        $size = 1 << \count($names);
        $bits = [str_repeat("\0", intdiv($i + 7, 8))];
        $p = $r = [0];
        for ($set = 1; $set < $size; ++$set) {
            $p[$set] = \PHP_INT_MAX;
            $r[$set] = 0;
            for ($left = $set; $left > 0; $left ^= $last) {
                $last = $left & -$left;
                $prefix = $set ^ $last;
                [$a, $b, $mask] = self::append($arcs[$last], $prefix, $p[$prefix], $r[$prefix], $bits[$prefix]);
                $order = [$a, $b] <=> [$p[$set], $r[$set]];
                if (($order === 0 ? strcmp($bits[$set], $mask) : $order) < 0) {
                    $p[$set] = $a;
                    $r[$set] = $b;
                    $bits[$set] = $mask;
                }
            }
        }
        $mask = $bits[$size - 1];
        $keys = array_filter(array_keys($links), static fn(int $i): bool => (\ord($mask[intdiv($i, 8)]) & (128 >> ($i % 8))) !== 0, \ARRAY_FILTER_USE_KEY);

        return array_fill_keys($keys, true);
    }

    /**
     * @param list<array{int,int,int,int,int}> $arcs
     *
     * @return array{int,int,string}
     */
    private static function append(array $arcs, int $prefix, int $pairs, int $references, string $bits): array
    {
        foreach ($arcs as [$target, $p, $r, $byte, $bit]) {
            if (($prefix & $target) !== 0) {
                $pairs += $p;
                $references += $r;
                $bits[$byte] = \chr(\ord($bits[$byte]) | $bit);
            }
        }

        return [$pairs, $references, $bits];
    }

    /**
     * @param list<string> $names
     * @param Links $links
     *
     * @return Cut
     */
    private static function greedy(array $names, array $links): array
    {
        $rank = array_flip($names);
        $out = $cut = [];
        $pairs = $references = array_fill_keys($names, 0);
        foreach ($links as $key => [$from, $to, $p, $r]) {
            $pairs[$to] -= $p;
            $references[$to] -= $r;
            $out[$from][] = $key;
        }
        /** @var SplPriorityQueue<array{int,int,int}, string> $queue */
        $queue = new SplPriorityQueue();
        $queue->setExtractFlags(SplPriorityQueue::EXTR_DATA);
        foreach ($names as $name) {
            $queue->insert($name, [$pairs[$name], $references[$name], -$rank[$name]]);
        }
        while (!$queue->isEmpty()) {
            $name = $queue->extract();
            if (!\is_string($name)) {
                throw new LogicException('Expected a group name from the ordering queue.');
            }
            // Priorities only increase, so older entries always follow the winner.
            if (!isset($rank[$name])) {
                continue;
            }
            unset($rank[$name]);
            foreach ($out[$name] as $key) {
                [, $to, $p, $r] = $links[$key];
                if (!isset($rank[$to])) {
                    $cut[$key] = true;
                    continue;
                }
                $pairs[$to] += $p;
                $references[$to] += $r;
                $queue->insert($to, [$pairs[$to], $references[$to], -$rank[$to]]);
            }
        }

        return $cut;
    }

    /**
     * @param Links $links
     * @param Cut $cut
     */
    private function restore(array $links, array &$cut): bool
    {
        $out = [];
        foreach ($links as $key => [$from, $to]) {
            $out[$from][$key] = $to;
        }
        $order = array_keys($cut);
        usort($order, static function (string $a, string $b) use ($links): int {
            $cost = [$links[$b][2], $links[$b][3]] <=> [$links[$a][2], $links[$a][3]];

            return $cost === 0 ? strcmp($b, $a) : $cost;
        });
        try {
            foreach ($order as $key) {
                $this->charge();
                [$from, $to] = $links[$key];
                if (!$this->reaches($out, $cut, $to, $from)) {
                    unset($cut[$key]);
                }
            }
        } catch (UnderflowException) {
            return false;
        }

        return true;
    }

    private function charge(): void
    {
        if ($this->steps === 0) {
            throw new UnderflowException('Cycle cut restoration budget exhausted.');
        }
        --$this->steps;
    }

    /**
     * @param array<string,array<string,string>> $out
     * @param Cut $cut
     */
    private function reaches(array $out, array $cut, string $start, string $goal): bool
    {
        $this->charge();
        $this->visited[$start] = ++$this->stamp;
        $queue = [$start];
        for ($i = 0; isset($queue[$i]); ++$i) {
            foreach ($out[$queue[$i]] as $key => $target) {
                $this->charge();
                if (isset($cut[$key]) || ($this->visited[$target] ?? null) === $this->stamp) {
                    continue;
                }
                $this->charge();
                if ($target === $goal) {
                    return true;
                }
                $this->visited[$target] = $this->stamp;
                $queue[] = $target;
            }
        }

        return false;
    }

    /**
     * Reciprocal cycles are edge-disjoint. Without one, at least one link must still go.
     *
     * @param array<int,array{list<string>,non-empty-array<string,array{string,string,int,int}>}> $parts
     *
     * @return Cost
     */
    private static function bound(array $parts): array
    {
        $required = [];
        foreach ($parts as [, $links]) {
            $choices = [];
            $costs = array_map(static fn(array $edge): array => [$edge[2], $edge[3]], $links);
            foreach ($links as $key => [$from, $to]) {
                $reverse = $to . "\0" . $from;
                if (strcmp($key, $reverse) < 0 && isset($costs[$reverse])) {
                    $choices[] = min($costs[$key], $costs[$reverse]);
                }
            }
            $required[] = $choices === [] ? [min($costs)] : $choices;
        }
        $weights = array_merge(...$required);

        return ['classPairs' => array_sum(array_column($weights, 0)), 'references' => array_sum(array_column($weights, 1))];
    }

    /**
     * @param Links $links
     *
     * @return Cost
     */
    private static function cost(array $links): array
    {
        return ['classPairs' => array_sum(array_column($links, 2)), 'references' => array_sum(array_column($links, 3))];
    }
}
