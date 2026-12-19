<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Core\Unit\Graph;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Core\Graph\ShortestCycle;
use Qualimetrix\Core\Graph\StronglyConnectedComponents;

#[CoversClass(StronglyConnectedComponents::class)]
#[CoversClass(ShortestCycle::class)]
final class DirectedGraphTest extends TestCase
{
    #[Test]
    public function itHandlesEmptyInputsAndIgnoresSelfLoopsForCycles(): void
    {
        $loops = static fn(string $node): array => [$node];

        self::assertSame([], StronglyConnectedComponents::of([], $loops));
        self::assertSame([['a'], ['b']], StronglyConnectedComponents::of(['b', 'a'], $loops));
        self::assertSame([], ShortestCycle::through('a', $loops));
        self::assertSame([], ShortestCycle::through('a', static fn(string $node): array => []));
    }

    #[Test]
    public function itFollowsSuccessorOnlyNodesAndIgnoresRepeatedGeneratorKeys(): void
    {
        $seeds = static function (): iterable {
            yield 0 => 'z';
            yield 0 => 'a';
            yield 0 => 'a';
        };
        $successors = static function (string $node): iterable {
            foreach (match ($node) {
                'a' => ['b', 'c', 'c'],
                'b' => ['a', 'd'],
                'c' => ['d'],
                'd' => ['c'],
                default => [],
            } as $next) {
                yield 0 => $next;
            }
        };

        self::assertSame([['a', 'b'], ['c', 'd'], ['z']], StronglyConnectedComponents::of($seeds(), $successors));
        self::assertSame(['a', 'b', 'a'], ShortestCycle::through('a', $successors));
    }

    #[Test]
    public function itKeepsOpaqueStringIdentitiesAndOrdersThemByBytes(): void
    {
        $successors = static fn(string $node): array => match ($node) {
            '' => ['0'],
            '0' => ['00'],
            '00' => [''],
            '2', '10' => ['+1'],
            '+1' => ['2', '10'],
            default => [],
        };

        self::assertSame(
            [['', '0', '00'], ['+1', '10', '2'], ['-1'], ['1']],
            StronglyConnectedComponents::of(['1', '2', '-1', '0'], $successors),
        );
        self::assertSame(['0', '00', '', '0'], ShortestCycle::through('0', $successors));
        self::assertSame(['+1', '10', '+1'], ShortestCycle::through('+1', $successors));
    }

    #[Test]
    public function itBreaksShortestTiesByTheWholePathRegardlessOfInputOrder(): void
    {
        $graph = [
            's' => ['s', 'p', 'a'],
            'a' => ['b'],
            'b' => ['c'],
            'c' => ['d'],
            'd' => ['s'],
            'p' => ['y', 'x', 'x'],
            'y' => ['e'],
            'x' => ['z'],
            'e' => ['s'],
            'z' => ['s'],
            'tail' => ['s'],
        ];
        foreach ([$graph, array_reverse(array_map('array_reverse', $graph))] as $edges) {
            $successors = static fn(string $node): array => $edges[$node];
            self::assertSame(
                [['a', 'b', 'c', 'd', 'e', 'p', 's', 'x', 'y', 'z'], ['tail']],
                StronglyConnectedComponents::of(array_keys($edges), $successors),
            );
            self::assertSame(['s', 'p', 'x', 'z', 's'], ShortestCycle::through('s', $successors));
            self::assertSame([], ShortestCycle::through('tail', $successors));
            self::assertMatchesOracle($edges, 'Branching graph');
        }
    }

    #[Test]
    public function itTraversesATenThousandNodeChainAndRing(): void
    {
        $nodes = array_map(strval(...), range(0, 9_999));
        $sorted = $nodes;
        sort($sorted, \SORT_STRING);
        $chain = static fn(string $node): array => $node === '9999' ? [] : [(string) ((int) $node + 1)];
        $ring = static fn(string $node): array => $node === '9999' ? ['0'] : $chain($node);

        self::assertSame(
            array_map(static fn(string $node): array => [$node], $sorted),
            StronglyConnectedComponents::of(['0'], $chain),
        );
        self::assertSame([], ShortestCycle::through('0', $chain));
        self::assertSame([$sorted], StronglyConnectedComponents::of(['0'], $ring));
        self::assertSame([...$nodes, '0'], ShortestCycle::through('0', $ring));
    }

    #[Test]
    public function itMatchesMutualReachabilityAndSimpleCyclesOnEveryThreeNodeGraph(): void
    {
        $nodes = ['c', 'b', 'a'];
        for ($mask = 0; $mask < 512; ++$mask) {
            $graph = [];
            $bit = 1;
            foreach ($nodes as $from) {
                $graph[$from] = [];
                foreach ($nodes as $to) {
                    if (($mask & $bit) !== 0) {
                        $graph[$from][] = $to;
                    }
                    $bit <<= 1;
                }
            }

            self::assertMatchesOracle($graph, "Edge mask: $mask");
        }
    }

    /** @param array<string, list<string>> $graph */
    private static function assertMatchesOracle(array $graph, string $case): void
    {
        $successors = static fn(string $node): array => $graph[$node];
        self::assertSame(
            self::mutuallyReachableGroups($graph),
            StronglyConnectedComponents::of(array_keys($graph), $successors),
            $case,
        );
        foreach (array_keys($graph) as $start) {
            $cycles = iterator_to_array(self::simpleCycles($graph, [$start]), false);
            // PHP compares lists by length first, then by value for these alphabetic labels.
            sort($cycles);
            self::assertSame($cycles[0] ?? [], ShortestCycle::through($start, $successors), "$case, start: $start");
        }
    }

    /**
     * @param array<string, list<string>> $graph
     *
     * @return list<list<string>>
     */
    private static function mutuallyReachableGroups(array $graph): array
    {
        $nodes = array_keys($graph);
        sort($nodes, \SORT_STRING);
        $reachable = [];
        foreach ($graph as $node => $targets) {
            $reachable[$node] = array_fill_keys([$node, ...$targets], true);
        }

        foreach ($nodes as $via) {
            foreach ($nodes as $from) {
                if (isset($reachable[$from][$via])) {
                    $reachable[$from] += $reachable[$via];
                }
            }
        }

        $groups = [];
        foreach ($nodes as $from) {
            $members = [];
            foreach ($nodes as $to) {
                if (isset($reachable[$from][$to], $reachable[$to][$from])) {
                    $members[] = $to;
                }
            }
            if ($members[0] === $from) {
                $groups[] = $members;
            }
        }

        return $groups;
    }

    /**
     * @param array<string, list<string>> $graph
     * @param non-empty-list<string> $path
     *
     * @return iterable<list<string>>
     */
    private static function simpleCycles(array $graph, array $path): iterable
    {
        foreach ($graph[$path[array_key_last($path)]] as $next) {
            if ($next === $path[0] && \count($path) > 1) {
                yield [...$path, $next];
            } elseif (!\in_array($next, $path, true)) {
                yield from self::simpleCycles($graph, [...$path, $next]);
            }
        }
    }
}
