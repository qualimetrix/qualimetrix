<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Evidence\DependencyModel\Unit;

use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\DependencyModel\Query\CycleCut;

/**
 * @phpstan-type Links array<string,array{string,string,int,int}>
 */
#[CoversClass(CycleCut::class)]
final class CycleCutTest extends TestCase
{
    #[Test]
    public function itMatchesExhaustiveRemovalAndBoundsTheSameOptimumOnSeededGraphs(): void
    {
        for ($seed = 0; $seed < 60; ++$seed) {
            $links = [];
            foreach (['ab', 'bc', 'cd', 'da', 'ac', 'bd', 'ca', 'cb', 'dc', 'ba'] as $name) {
                $draw = crc32("$seed:$name");
                if ($draw % 4 === 0) {
                    continue;
                }
                $pairs = 1 + intdiv($draw, 4) % 3;
                $links[$name[0] . "\0" . $name[1]] = [$name[0], $name[1], $pairs, $pairs + intdiv($draw, 12) % 3];
            }
            $exact = (new CycleCut())->solve($links, 4);
            $heuristic = (new CycleCut())->solve($links, 19);
            if (self::acyclic($links)) {
                self::assertNull($exact);
                self::assertNull($heuristic);
                continue;
            }
            self::assertNotNull($exact);
            self::assertNotNull($heuristic);
            self::assertSame('proven', $exact['minimality']);
            self::assertSame('not_proven', $heuristic['minimality']);
            self::assertSame($heuristic, (new CycleCut())->solve(array_reverse($links, true), 19));
            $optimum = self::minimum($links);
            self::assertSame($optimum, self::score(array_intersect_key($links, $exact['cut'])), "seed $seed");
            self::assertSame([$optimum[0], $optimum[1]], array_values($exact['cost']));
            self::assertTrue(array_values($heuristic['lowerBound'] ?? throw new LogicException()) <= array_values($exact['cost']));
            self::assertTrue(array_values($exact['cost']) <= array_values($heuristic['cost']));
            self::assertTrue($heuristic['restorationComplete'] ?? false);
            foreach ([$exact, $heuristic] as $answer) {
                $kept = array_diff_key($links, $answer['cut']);
                self::assertTrue(self::acyclic($kept));
                self::assertSame(array_values($answer['cost']), \array_slice(self::score(array_diff_key($links, $kept)), 0, 2));
                foreach ($answer['cut'] as $key => $_) {
                    self::assertFalse(self::acyclic($kept + [$key => $links[$key] ?? throw new LogicException()]));
                }
            }
        }
    }

    #[Test]
    public function itRestoresTheMostExpensiveRedundantLinkFirstAndStopsSafelyMidSearch(): void
    {
        $links = [];
        foreach (['ab' => 6, 'ac' => 3, 'ad' => 7, 'bc' => 3, 'bd' => 5, 'ca' => 3, 'cd' => 1, 'da' => 5, 'db' => 1, 'dc' => 6] as $name => $cost) {
            $links[$name[0] . "\0" . $name[1]] = [$name[0], $name[1], $cost, $cost];
        }
        $partial = (new CycleCut(10))->solve($links, 19);
        $restored = (new CycleCut(11))->solve($links, 19);
        self::assertNotNull($partial);
        self::assertNotNull($restored);
        self::assertArrayHasKey("a\0b", $partial['cut']);
        self::assertSame($restored['cut'], array_diff_key($partial['cut'], ["a\0b" => true]));
        foreach ([$partial, $restored] as $result) {
            self::assertFalse($result['restorationComplete'] ?? true);
            self::assertSame('not_proven', $result['minimality']);
            self::assertTrue(self::acyclic(array_diff_key($links, $result['cut'])));
        }
    }

    #[Test]
    public function itChoosesTheTierOnceAndKeepsTheSameWeightedOrderForLargeCycles(): void
    {
        foreach ([18, 19, 1000, 1001] as $size) {
            $links = [];
            for ($i = 0; $i < $size; ++$i) {
                $from = "g$i";
                $to = 'g' . (($i + 1) % $size);
                $links[$from . "\0" . $to] = [$from, $to, 1, $i === 7 ? 1 : 2];
            }
            $result = (new CycleCut())->solve($links, $size);
            self::assertNotNull($result);
            self::assertSame($size === 18 ? 'proven' : 'not_proven', $result['minimality']);
            self::assertSame(["g7\0g8" => true], $result['cut']);
        }
    }

    /** @param Links $links */
    private static function acyclic(array $links): bool
    {
        while ($links !== []) {
            $targets = array_column($links, 1);
            $next = array_filter($links, static fn(array $edge): bool => \in_array($edge[0], $targets, true));
            if ($next === $links) {
                return false;
            }
            $links = $next;
        }

        return true;
    }

    /**
     * @param Links $links
     *
     * @return array{int,int,string}
     */
    private static function minimum(array $links): array
    {
        $best = self::score($links);
        for ($mask = 0; $mask < (1 << \count($links)); ++$mask) {
            $cut = [];
            foreach (array_keys($links) as $i => $key) {
                if (($mask & (1 << $i)) !== 0) {
                    $cut[$key] = $links[$key];
                }
            }
            if (self::acyclic(array_diff_key($links, $cut))) {
                $best = min($best, self::score($cut));
            }
        }

        return $best;
    }

    /**
     * @param Links $links
     *
     * @return array{int,int,string}
     */
    private static function score(array $links): array
    {
        ksort($links, \SORT_STRING);

        return [array_sum(array_column($links, 2)), array_sum(array_column($links, 3)), implode(',', array_keys($links))];
    }
}
