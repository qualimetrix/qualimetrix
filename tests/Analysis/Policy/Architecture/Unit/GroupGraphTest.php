<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Architecture\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Finding\Contract\Location;
use Qualimetrix\Analysis\Policy\Architecture\GroupCycle\Explanation\ViewCycles;
use Qualimetrix\Analysis\Policy\Architecture\GroupCycle\Topology\GroupGraph;
use Qualimetrix\Analysis\Policy\Architecture\GroupCycle\Topology\ReturnPaths;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\LogicalClassPath;
use Qualimetrix\Core\Symbol\SymbolPath;

#[CoversClass(GroupGraph::class)]
#[CoversClass(ReturnPaths::class)]
final class GroupGraphTest extends TestCase
{
    #[Test]
    public function itSeparatesComponentsSharingTheirFirstMemberAcrossReports(): void
    {
        $keys = [];
        foreach (['B', 'C'] as $other) {
            $graph = new GroupGraph();
            $graph->add('A', $other, self::dependency(1));
            $graph->add($other, 'A', self::dependency(2));
            $cycles = new ViewCycles('roles', $graph->components(), null);
            $out = $cycles->allowed('A', $other, null, '');
            $back = $cycles->allowed($other, 'A', null, '');
            self::assertNotNull($out);
            self::assertNotNull($back);
            self::assertSame($out->groupingKey(), $back->groupingKey());
            self::assertStringContainsString('architecture.views.default', $out->sharedAdvice());
            $keys[] = $out->groupingKey();
        }
        self::assertNotSame($keys[0], $keys[1]);
    }

    #[Test]
    public function itReturnsSimplePathsMadeOfActualTransitionsInEveryFourNodeGraph(): void
    {
        $nodes = ['0', '00', '-1', 'A'];
        $dependency = self::dependency(1);
        for ($bits = 0; $bits < 4096; ++$bits) {
            $graph = new GroupGraph();
            $edges = [];
            $bit = 1;
            foreach ($nodes as $from) {
                foreach ($nodes as $to) {
                    if ($from === $to) {
                        continue;
                    }
                    if (($bit & $bits) !== 0) {
                        $graph->add($from, $to, $dependency);
                        $edges[$from][$to] = true;
                    }
                    $bit <<= 1;
                }
            }
            $reachable = $edges;
            foreach ($nodes as $via) {
                foreach ($nodes as $from) {
                    if (isset($reachable[$from][$via])) {
                        $reachable[$from] += $reachable[$via] ?? [];
                    }
                }
            }
            $index = $graph->components();
            foreach ($nodes as $from) {
                foreach ($nodes as $to) {
                    if (!isset($edges[$from][$to])) {
                        continue;
                    }
                    $component = $index->forDirection($from, $to);
                    self::assertSame(isset($reachable[$to][$from]), $component !== null);
                    if ($component === null) {
                        continue;
                    }
                    $path = $component->returnPath($from, $to);
                    if (isset($edges[$to][$from])) {
                        self::assertCount(1, $path);
                    }
                    $cursor = $to;
                    $visited = [$cursor => true];
                    foreach ($path as $hop) {
                        self::assertSame($cursor, $hop->from);
                        self::assertTrue(isset($edges[$cursor][$hop->to]));
                        self::assertArrayNotHasKey($hop->to, $visited);
                        $cursor = $hop->to;
                        $visited[$cursor] = true;
                    }
                    self::assertSame($from, $cursor);
                }
            }
        }
    }

    #[Test]
    public function itCountsPairsOnceAndSelectsANumericLineRegardlessOfInsertionOrder(): void
    {
        $sites = [self::dependency(12), self::dependency(2), self::dependency(1, DependencyType::StaticCall), self::dependency(1, source: 'Other')];
        $keys = [];
        foreach ([$sites, array_reverse($sites)] as $order) {
            $graph = new GroupGraph();
            $graph->add('A', 'A', $sites[0]);
            $graph->add('A', 'B', $sites[0]);
            foreach ($order as $site) {
                $graph->add('B', 'A', $site);
            }
            $index = $graph->components();
            self::assertNull($index->forDirection('A', 'A'));
            $component = $index->forDirection('A', 'B');
            self::assertNotNull($component);
            [$hop] = $component->returnPath('A', 'B');
            self::assertSame(2, $hop->pairs);
            self::assertStringContainsString('Client.php:2', $hop->witness);
            $keys[] = $component->digest;
        }
        self::assertSame($keys[0], $keys[1]);
    }

    #[Test]
    public function itBuildsOneLongReturnPathWithoutRecursiveTraversal(): void
    {
        $graph = new GroupGraph();
        $site = self::dependency(1);
        for ($i = 0; $i < 10000; ++$i) {
            $graph->add((string) $i, (string) (($i + 1) % 10000), $site);
        }
        $component = $graph->components()->forDirection('0', '1');
        self::assertNotNull($component);
        self::assertCount(9999, $component->returnPath('0', '1'));
    }

    private static function dependency(int $line, DependencyType $kind = DependencyType::New_, string $source = 'Client'): Dependency
    {
        $file = RelativePath::fromString('Client.php');
        return Dependency::ofKind(
            DeclarationPath::of(SymbolPath::forClass('App', $source), $file, DeclarationOrdinal::fromRank(0)),
            new LogicalClassPath(SymbolPath::forClass('App', 'Target')),
            $kind,
            new Location($file, $line),
        );
    }
}
