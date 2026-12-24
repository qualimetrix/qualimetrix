<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Architecture\Unit\Reach;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyFactsInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachLimit;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachOutput;
use Qualimetrix\Analysis\Evidence\DependencyModel\DependencyGraphBuilder;
use Qualimetrix\Analysis\Evidence\DependencyModel\Extraction\DependencyLocation;
use Qualimetrix\Analysis\Evidence\DependencyModel\UnplacedExternalClassSpelling;
use Qualimetrix\Analysis\Policy\Architecture\Allow\LayerSelectorParser;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerDefinition;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerPolicy;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerRegistry;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MembershipSpec;
use Qualimetrix\Analysis\Policy\Architecture\Reach\ForbiddenRoutes;
use Qualimetrix\Analysis\Policy\Architecture\Reach\RouteBoundaries;
use Qualimetrix\Analysis\Policy\Architecture\Reach\RouteEvidence;
use Qualimetrix\Analysis\Policy\Architecture\Reach\RoutePosition;
use Qualimetrix\Analysis\Policy\Architecture\Reach\RouteScope;
use Qualimetrix\Analysis\Policy\Architecture\View\CoverageMode;
use Qualimetrix\Analysis\Policy\Architecture\View\NamedView;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewDefinition;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewSet;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\ClassType;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\LogicalClassPath;
use Qualimetrix\Core\Symbol\SymbolPath;

/**
 * @phpstan-type Row array{0:string,1:string,2:int,3?:int,4?:DependencyType}
 *
 * @phpstan-import-type ReachBan from LayerPolicy
 */
#[CoversClass(ForbiddenRoutes::class)]
#[CoversClass(RouteBoundaries::class)]
#[CoversClass(RouteEvidence::class)]
#[CoversClass(RoutePosition::class)]
#[CoversClass(RouteScope::class)]
final class ForbiddenRoutesTest extends TestCase
{
    #[Test]
    public function itMatchesExhaustiveSimplePathsAcrossCyclesTiesAndMergedExits(): void
    {
        $optional = [
            ['S', 'B', 1], ['B', 'A', 2], ['A', 'B', 3], ['B', 'T', 4],
            ['C', 'D', 5], ['D', 'A', 6], ['A', 'C', 7], ['D', 'T', 8],
        ];
        $views = new ViewSet([self::view([self::ban()])]);
        for ($mask = 0; $mask < 256; ++$mask) {
            $rows = [
                ['S', 'T', 9], ['S', 'A', 10], ['S', 'A', 11], ['A', 'S', 12],
                ['B', 'D', 13], ['B', 'D', 14], ['T', 'D', 15], ['C', 'T', 16],
            ];
            foreach ($optional as $bit => $row) {
                if (($mask & (1 << $bit)) !== 0) {
                    $rows[] = $row;
                }
            }
            $expected = [];
            self::enumerate($rows, ['S'], [], $expected);
            ksort($expected);
            foreach ([$rows, array_reverse($rows)] as $input) {
                $result = ForbiddenRoutes::evaluate(self::graph($input), $views, new ReachOutput());
                self::assertSame([], $result['gaps']);
                self::assertSame(array_column($expected, 2), self::lines($result['routes']), "mask {$mask}");
            }
        }
    }

    /**
     * Enumerate every physical path, then minimize by length, vertices and lines.
     *
     * @param list<Row> $rows
     * @param non-empty-list<string> $nodes
     * @param list<int> $lines
     * @param array<string,array{int,list<string>,list<int>}> $best
     */
    private static function enumerate(array $rows, array $nodes, array $lines, array &$best): void
    {
        $current = $nodes[array_key_last($nodes)];
        foreach ($rows as [$from, $to, $line]) {
            if ($from !== $current || \in_array($to, $nodes, true)) {
                continue;
            }
            if ($to !== 'T') {
                self::enumerate($rows, [...$nodes, $to], [...$lines, $line], $best);
            } elseif ($lines !== []) {
                $pair = $nodes[1] . $from;
                $candidate = [\count($lines), $nodes, [...$lines, $line]];
                if (!isset($best[$pair]) || $candidate < $best[$pair]) {
                    $best[$pair] = $candidate;
                }
            }
        }
    }

    #[Test]
    public function itDistinguishesActualBoundaryProductsFromLayerSizes(): void
    {
        $many = $one = [];
        for ($i = 0; $i < 30; ++$i) {
            $many[] = ["X{$i}S", 'Bridge', $i + 1];
            $one[] = ["X{$i}S", 'S', $i + 1];
        }
        for ($i = 0; $i < 40; ++$i) {
            $many[] = ['Bridge', "Y{$i}T", $i + 31];
            $one[] = ['T', "Y{$i}T", $i + 31];
        }
        $views = new ViewSet([self::view([self::ban()])]);
        $routes = ForbiddenRoutes::evaluate(self::graph($many), $views, new ReachOutput())['routes'];
        self::assertCount(1200, array_unique(array_map(serialize(...), self::lines($routes))));
        $one[] = ['S', 'Bridge', 71];
        $one[] = ['Bridge', 'T', 72];
        self::assertSame([[71, 72]], self::lines(ForbiddenRoutes::evaluate(self::graph($one), $views, new ReachOutput())['routes']));
    }

    #[Test]
    public function itSearchesFromTheSmallerSideEvenWithSharedDeadEnds(): void
    {
        $rows = [['S', 'A', 1], ['A', 'M', 2]];
        for ($i = 0; $i < 80; ++$i) {
            $rows[] = ['M', "B{$i}", 3];
            $rows[] = ["B{$i}", 'T', 4];
            $rows[] = ["Dead{$i}", 'M', 5];
            $rows[] = ['M', "End{$i}", 6];
        }
        $views = new ViewSet([self::view([self::ban()])], maxReachWork: 3000);
        $reverse = array_map(static fn(array $r): array => [strtr($r[1], 'ST', 'TS'), strtr($r[0], 'ST', 'TS'), 7 - $r[2]], $rows);
        foreach ([$rows, $reverse] as $input) {
            $routes = ForbiddenRoutes::evaluate(self::graph($input), $views, new ReachOutput())['routes'];
            self::assertCount(80, $routes);
            self::assertSame([4], array_values(array_unique(array_map(\count(...), self::lines($routes)))));
        }
    }

    #[Test]
    public function itReentersTheSameGroupAndRejectsMixedInteriorsForUnassigned(): void
    {
        $graph = self::graph([['S', 'A', 1], ['A', 'S', 2], ['A', 'B', 3], ['B', 'T', 4], ['S', 'T', 5]]);
        $view = self::view([
            self::ban('same', 's', 's'), self::ban('mixed'), self::ban('bare', via: 'unassigned'),
        ], ['s' => 'S', 't' => 'T', 'third' => 'B']);
        $routes = ForbiddenRoutes::evaluate($graph, new ViewSet([$view]), new ReachOutput())['routes'];
        self::assertSame(['mixed', 'same'], array_column($routes, 'ban'));
        self::assertSame([[1, 3, 4], [1, 2]], self::lines($routes));
    }

    #[Test]
    public function itSharesUnassignedSearchesAndJoinsOnlyMatchingCaptures(): void
    {
        $rows = $layers = [];
        for ($i = 0; $i < 30; ++$i) {
            $layers["s-{$i}"] = "Source{$i}";
            $layers["t-{$i}"] = "Target{$i}";
            $rows[] = ["Source{$i}", 'A', $i + 1];
            $rows[] = ['B', "Target{$i}", $i + 1];
        }
        $rows[] = ['A', 'B', 100];
        // Under "any", the other 29 targets are admitted interior vertices.
        foreach (['any' => 5800, 'unassigned' => 3100] as $via => $limit) {
            $view = self::view([self::ban('bound', 's-{m}', 't-{m}', $via)], $layers);
            $routes = ForbiddenRoutes::evaluate(self::graph($rows), new ViewSet([$view], maxReachWork: $limit), new ReachOutput())['routes'];
            self::assertCount(30, $routes);
            foreach (self::lines($routes) as [$exit, $middle, $entry]) {
                self::assertSame($exit, $entry);
                self::assertSame(100, $middle);
            }
        }
    }

    #[Test]
    public function itKeepsDoubtPerOccurrenceAcrossExpansionsEvenBesideAProvenRoute(): void
    {
        $graph = self::graph([['S', 'M', 1], ['S', 'M', 1], ['M', 'T', 2]]);
        $layers = ['s-one' => 'S', 's-two' => 'M', 't' => 'T', 'late' => 'S'];
        $view = self::view([
            self::ban('broad', 's-*'), self::ban('bare', 's-one', via: 'unassigned'),
            self::ban('inactive', 'empty-*'), self::ban('narrow', 's-one'),
        ], $layers, ['s-two' => true, 'late' => true]);
        $result = ForbiddenRoutes::evaluate($graph, new ViewSet([$view]), new ReachOutput());
        self::assertSame(['broad', 'narrow'], array_column($result['routes'], 'ban'));
        self::assertSame([0, 1, 2, 0, 1, 2], array_column($result['gaps'], 'ordinal'));
        self::assertSame(['broad', 'broad', 'broad', 'bare', 'bare', 'bare'], array_column($result['gaps'], 'ban'));
    }

    #[Test]
    public function itUnionsDoubtWithoutAdmittingAnUncertainBoundary(): void
    {
        $graph = self::graph([['S', 'M', 1], ['M', 'T', 2]]);
        $view = self::view([self::ban('both', 's-*')], ['s-a' => 'S', 's-b' => 'S', 't' => 'T'], ['s-a' => true]);
        $result = ForbiddenRoutes::evaluate($graph, new ViewSet([$view]), new ReachOutput());
        self::assertSame([], $result['routes']);
        self::assertSame([0], array_column($result['gaps'], 'ordinal'));
    }

    #[Test]
    public function itSeparatesKindsDeclarationsAndViewsButCollapsesRepeatedSites(): void
    {
        $graph = self::graph([
            ['S', 'A', 8], ['S', 'A', 1], ['S', 'A', 2, 1], ['S', 'A', 3, 0, DependencyType::Docblock],
            ['A', 'T', 10], ['A', 'T', 5], ['A', 'T', 6, 1], ['A', 'Outside', 7],
        ]);
        $views = new ViewSet([self::view([self::ban()], name: 'z'), self::view([self::ban()], name: 'a')]);
        $routes = ForbiddenRoutes::evaluate($graph, $views, new ReachOutput())['routes'];
        $expected = [[3, 5], [3, 6], [1, 5], [1, 6], [2, 5], [2, 6]];
        self::assertSame([...$expected, ...$expected], self::lines($routes));
        self::assertSame(['a', 'z'], array_values(array_unique(array_column($routes, 'view'))));
    }

    #[Test]
    public function itKeepsTheLeastForwardWitnessWhenAnotherExitChangesSearchDirection(): void
    {
        $rows = [
            ['S', 'A', 1], ['A', 'C', 2], ['C', 'Y', 3], ['Y', 'M', 4],
            ['A', 'B', 7], ['A', 'B', 5], ['B', 'Z', 6], ['Z', 'M', 8], ['M', 'T', 9],
        ];
        $views = new ViewSet([self::view([self::ban()])]);
        foreach ([$rows, [...$rows, ['S', 'Disconnected', 10]]] as $input) {
            $routes = ForbiddenRoutes::evaluate(self::graph($input), $views, new ReachOutput())['routes'];
            self::assertSame([[1, 5, 6, 8, 9]], self::lines($routes));
        }
    }

    #[Test]
    public function itDoesNotTreatAPortAsARouteToItsAdapters(): void
    {
        $graph = self::graph([
            ['S', 'Port', 1, 0, DependencyType::TypeHint],
            ['T', 'Port', 2, 0, DependencyType::Implements],
            ['Adapter', 'Port', 3, 0, DependencyType::Implements],
            ['Adapter', 'T', 4],
        ]);
        $bans = [self::ban(), self::ban('bare', via: 'unassigned')];
        $result = ForbiddenRoutes::evaluate($graph, new ViewSet([self::view($bans)]), new ReachOutput());
        self::assertSame(['routes' => [], 'gaps' => []], $result);
    }

    #[Test]
    public function itAllowsOnlyTerminalRolesForExternalTargets(): void
    {
        $graph = self::graph([['S', 'Outside', 1], ['S', 'M', 2], ['M', 'Outside', 3]]);
        $layers = ['s' => 'S', 't' => 'Outside'];
        $optional = self::view([self::ban()], $layers, ['t' => true]);
        $result = ForbiddenRoutes::evaluate($graph, new ViewSet([$optional]), new ReachOutput());
        self::assertSame([], $result['routes']);
        self::assertSame([2], array_column($result['gaps'], 'ordinal'));
        $certain = self::view([self::ban()], $layers);
        $proven = ForbiddenRoutes::evaluate($graph, new ViewSet([$certain]), new ReachOutput());
        self::assertSame([[2, 3]], self::lines($proven['routes']));
        self::assertSame([], $proven['gaps']);
    }

    #[Test]
    public function itRefusesLongInteriorNamesAndRepeatedGapOccurrencesBeforeReturningEvidence(): void
    {
        $name = str_repeat('Long', 2048);
        $long = self::graph([['S', 'A', 1], ['A', $name, 2], [$name, 'B', 3], ['B', 'T', 4]]);
        $gaps = self::graph([['S', 'M', 1], ['S', 'M', 1]]);
        $optional = self::view([self::ban()], optional: ['s' => true]);
        foreach ([[$long, self::view([self::ban()])], [$gaps, $optional]] as [$graph, $view]) {
            try {
                ForbiddenRoutes::evaluate($graph, new ViewSet([$view]), new ReachOutput(8192));
                self::fail('The repeated text or second gap cannot fit.');
            } catch (ReachLimit $error) {
                self::assertSame('output_bytes', $error->dimension);
            }
        }
    }

    #[Test]
    public function itChargesAdditionalOwnersOncePerPositionInEveryConcreteAnyPair(): void
    {
        $layers = [];
        for ($i = 0; $i < 20; ++$i) {
            $layers["s-{$i}"] = 'Node';
            $layers["t-{$i}"] = 'Node';
        }
        $optional = array_fill_keys(array_keys($layers), true);
        unset($optional['t-19']);
        $view = self::view([self::ban('wide', 's-*', 't-*')], $layers, $optional);
        $graph = self::graph([['FirstNode', 'SharedNode', 1], ['SharedNode', 'LastNode', 2]]);

        // 800 selector probes, five index facts, three declarations and two
        // physical gaps. Each pair sees two edges but only three new positions.
        $cost = 800 + 5 + 3 + 2 + 400 * (2 + 3 * 39);
        $result = ForbiddenRoutes::evaluate($graph, new ViewSet([$view], maxReachWork: $cost), new ReachOutput());
        self::assertSame([], $result['routes']);
        self::assertSame([0, 1], array_column($result['gaps'], 'ordinal'));

        try {
            ForbiddenRoutes::evaluate($graph, new ViewSet([$view], maxReachWork: $cost - 1), new ReachOutput());
            self::fail('A wide ban must pay for every additional possible owner.');
        } catch (ReachLimit $error) {
            self::assertSame('work', $error->dimension);
            self::assertSame($cost - 1, $error->limit);
        }
    }

    #[Test]
    public function itChargesEachBanSeparatelyAndAllOutputTogether(): void
    {
        $graph = self::graph([['S', 'A', 1], ['A', 'T', 2]]);
        $view = self::view([self::ban('one'), self::ban('two')]);
        // Two selector probes, five index facts, three declarations, two
        // occurrences, one root, one adjacency, one join and two hops.
        foreach ([17, 18] as $work) {
            $views = new ViewSet([$view], maxReachWork: $work);
            self::assertCount(2, ForbiddenRoutes::evaluate($graph, $views, new ReachOutput())['routes']);
        }
        foreach ([[16, 20000, 'work'], [17, 9000, 'output_bytes']] as [$work, $bytes, $dimension]) {
            try {
                ForbiddenRoutes::evaluate($graph, new ViewSet([$view], maxReachWork: $work), new ReachOutput($bytes));
                self::fail('No partial result may escape.');
            } catch (ReachLimit $error) {
                self::assertSame($dimension, $error->dimension);
            }
        }
    }

    /**
     * @param list<array{path:non-empty-list<Dependency>}> $routes
     *
     * @return list<list<int|null>>
     */
    private static function lines(array $routes): array
    {
        return array_map(static fn(array $route): array => array_map(static fn(Dependency $edge): ?int => $edge->location->line(), $route['path']), $routes);
    }

    /**
     * @param 'any'|'unassigned' $via
     *
     * @return ReachBan
     */
    private static function ban(string $name = 'ban', string $from = 's', string $to = 't', string $via = 'any'): array
    {
        return ['name' => $name, 'from' => LayerSelectorParser::parse($from), 'to' => LayerSelectorParser::parse($to), 'via' => $via];
    }

    /**
     * @param list<ReachBan> $bans
     * @param array<string,string> $layers
     * @param array<string,true> $optional
     */
    private static function view(array $bans, array $layers = ['s' => 'S', 't' => 'T'], array $optional = [], string $name = 'example'): ViewDefinition
    {
        $definitions = [];
        foreach ($layers as $layer => $suffix) {
            $definitions[] = new LayerDefinition($layer, new MembershipSpec(suffix: [$suffix]));
        }

        return new ViewDefinition(
            new LayerRegistry($definitions, provisionalLayers: $optional),
            new LayerPolicy([], forbidReach: $bans),
            CoverageMode::Ignore,
            named: new NamedView($name),
        );
    }

    /** @param list<Row> $rows */
    private static function graph(array $rows): DependencyFactsInterface
    {
        $facts = $edges = [];
        foreach ($rows as $row) {
            [$from, $to, $line] = $row;
            $source = self::declaration($from, $row[3] ?? 0);
            foreach ([$source, self::declaration($to, 0)] as $path) {
                if ($path->logical->toString() !== 'Outside') {
                    $facts[$path->toCanonical()] = ClassLikeDeclaration::of($path, ClassType::Class_, false, false);
                }
            }
            $edges[] = Dependency::ofKind(
                $source,
                new LogicalClassPath(SymbolPath::fromClassFqn($to)),
                $row[4] ?? DependencyType::New_,
                new DependencyLocation($source->file, $line),
            );
        }

        return (new DependencyGraphBuilder(new UnplacedExternalClassSpelling()))->build($edges, array_values($facts))->graph;
    }

    private static function declaration(string $name, int $rank): DeclarationPath
    {
        return DeclarationPath::of(SymbolPath::fromClassFqn($name), RelativePath::fromString('site.php'), DeclarationOrdinal::fromRank($rank));
    }
}
