<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Evidence\DependencyModel\Unit\Reach;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Observation\GraphObservation;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachIndex;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachLimit;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachOutput;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachTree;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachWork;
use Qualimetrix\Analysis\Evidence\DependencyModel\DependencyGraphBuilder;
use Qualimetrix\Analysis\Evidence\DependencyModel\Extraction\DependencyLocation;
use Qualimetrix\Analysis\Evidence\DependencyModel\Reach\BreadthFirst;
use Qualimetrix\Analysis\Evidence\DependencyModel\Reach\ShortestPaths;
use Qualimetrix\Analysis\Evidence\DependencyModel\UnplacedExternalClassSpelling;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\ClassType;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\LogicalClassPath;
use Qualimetrix\Core\Symbol\SymbolPath;

/** @phpstan-type Row array{string, string, int} */
#[CoversClass(ReachIndex::class)]
#[CoversClass(ShortestPaths::class)]
#[CoversClass(BreadthFirst::class)]
final class ReachIndexTest extends TestCase
{
    #[Test]
    public function itAgreesWithExhaustiveSimplePathsOnEveryThreeVertexGraph(): void
    {
        $edges = [['A', 'B', 1], ['A', 'C', 2], ['B', 'C', 3], ['B', 'A', 4], ['C', 'B', 5], ['C', 'A', 6]];
        for ($mask = 0; $mask < 64; ++$mask) {
            $rows = [];
            foreach ($edges as $bit => $edge) {
                if (($mask & (1 << $bit)) !== 0) {
                    $rows[] = $edge;
                }
            }
            self::comparePaths(['A', 'B', 'C'], $rows);
        }
    }

    #[Test]
    public function itPrefersTheLeastForwardPrefixEvenWhenTheOtherSuffixComesFirst(): void
    {
        $nodes = ['S', 'A', 'B', 'Y', 'Z', 'T', 'U'];
        $rows = [
            ['S', 'B', 1], ['S', 'A', 10], ['S', 'A', 2], ['S', 'A', 2],
            ['A', 'Z', 4], ['B', 'Y', 5], ['Z', 'T', 6], ['Y', 'T', 7],
            ['T', 'S', 8], ['U', 'A', 9],
        ];
        self::comparePaths($nodes, $rows);
        self::comparePaths($nodes, array_reverse($rows));
    }

    /**
     * @param list<string> $nodes
     * @param list<Row> $rows
     */
    private static function comparePaths(array $nodes, array $rows): void
    {
        $index = self::index($nodes, $rows);
        foreach ($nodes as $from) {
            $forward = $index->multiSourceReach([$from]);
            foreach ($nodes as $to) {
                $reverse = $index->multiSourceReach([$to], direction: 'reverse');
                $routes = self::paths($rows, $from, $to, []);
                usort($routes, static fn(array $a, array $b): int => [
                    \count($a), array_column($a, 1), array_column($a, 2),
                ] <=> [
                    \count($b), array_column($b, 1), array_column($b, 2),
                ]);
                self::assertRoute($routes[0] ?? null, $forward, $to);
                self::assertRoute($routes[0] ?? null, $reverse, $from);
            }
        }
    }

    /**
     * @param list<Row> $rows
     * @param array<string,true> $seen
     *
     * @return list<list<Row>>
     */
    private static function paths(array $rows, string $name, string $to, array $seen): array
    {
        if ($name === $to) {
            return [[]];
        }
        $seen[$name] = true;
        $paths = [];
        foreach ($rows as $row) {
            if ($row[0] === $name && !isset($seen[$row[1]])) {
                foreach (self::paths($rows, $row[1], $to, $seen) as $suffix) {
                    $paths[] = [$row, ...$suffix];
                }
            }
        }

        return $paths;
    }

    /** @param list<Row>|null $expected */
    private static function assertRoute(?array $expected, ReachTree $tree, string $name): void
    {
        self::assertSame($expected !== null, $tree->reaches($name));
        self::assertSame($expected === null ? null : \count($expected), $tree->distance($name));
        $path = $tree->shortestPath($name, new ReachOutput());
        self::assertSame($expected, $path === null ? null : array_map(static fn(Dependency $edge): array => [
            $edge->sourceLogical()->toString(), $edge->targetLogical()->toString(), $edge->location->line(),
        ], $path));
    }

    #[Test]
    public function itSharesVisitedNamesBetweenPassesAndAdmitsOnlySelectedSites(): void
    {
        $index = self::index(['A', 'B', 'C', 'D', 'Z'], [
            ['A', 'C', 1], ['B', 'C', 2], ['B', 'C', 3], ['C', 'D', 4], ['D', 'B', 5],
        ]);
        $both = $index->multiSourceReach(['B', 'A', 'A']);
        self::assertSame(['A', 'B', 'C', 'D'], iterator_to_array($both->names()));
        self::assertRoute([['A', 'C', 1], ['C', 'D', 4]], $both, 'D');
        $first = $index->multiSourceReach(['A'], static fn(string $name): bool => $name !== 'D');
        $second = $index->multiSourceReach(['C', 'B', 'Z'], static fn(string $name): bool => !$first->reaches($name));
        self::assertSame(['B', 'Z'], iterator_to_array($second->names()));
        $reverse = $index->multiSourceReach(
            ['D', 'Z'],
            static fn(string $name): bool => $name !== 'A',
            static fn(Dependency $edge): bool => $edge->location->line() !== 2,
            'reverse',
        );
        self::assertRoute([['B', 'C', 3], ['C', 'D', 4]], $reverse, 'B');
        self::assertRoute(null, $reverse, 'A');
        self::assertRoute(null, $index->multiSourceReach(['D'], direction: 'reverse', depth: 1), 'B');
        self::assertRoute([], $index->multiSourceReach(['Z']), 'Z');
    }

    #[Test]
    public function itPreservesPhysicalOrdinalsAndDocumentedSitesAcrossLiveAndDetachedFacts(): void
    {
        $first = self::declaration('A');
        $second = self::declaration('A', 1);
        $edges = [];
        foreach ([$second, $first] as $source) {
            $edges[] = Dependency::ofKind(
                $source,
                new LogicalClassPath(SymbolPath::fromClassFqn('Outside')),
                DependencyType::Docblock,
                new DependencyLocation($source->file, 3),
            );
        }
        $resolver = new UnplacedExternalClassSpelling();
        $build = (new DependencyGraphBuilder($resolver))->buildObserved($edges, self::facts([$first, $second]));
        self::assertNotNull($build->input);
        $observation = GraphObservation::capture($build->input, $resolver, \PHP_INT_MAX, \PHP_INT_MAX);
        self::assertNotNull($observation);
        foreach ([$build->graph, $observation->facts()] as $facts) {
            $index = new ReachIndex($facts, new ReachWork());
            $tree = $index->multiSourceReach(['Outside'], direction: 'reverse');
            $path = $tree->shortestPath('A', new ReachOutput());
            self::assertNotNull($path);
            self::assertSame($first->toCanonical(), $path[0]->source->toCanonical());
            self::assertSame(DependencyType::Docblock, $path[0]->type);
            self::assertRoute([['A', 'Outside', 3]], $index->multiSourceReach(['A']), 'Outside');
        }
        $this->expectException(InvalidArgumentException::class);
        (new ReachIndex($build->graph, new ReachWork()))->multiSourceReach(['Outside']);
    }

    #[Test]
    public function itReusesTheChosenReverseSuccessorAcrossWitnessesWithSharedDeadEnds(): void
    {
        $rows = [['X', 'M', 1], ['Y', 'M', 2], ['M', 'T', 3]];
        for ($i = 0; $i < 100; ++$i) {
            $rows[] = ['M', 'Dead' . $i, 4 + $i];
        }
        // Index 107, discover 4, inspect 3 incoming + 103 outgoing, reconstruct 4.
        $index = self::index(['M', 'T', 'X', 'Y'], $rows, 221);
        $tree = $index->multiSourceReach(['T'], direction: 'reverse');
        self::assertRoute([['X', 'M', 1], ['M', 'T', 3]], $tree, 'X');
        self::assertRoute([['Y', 'M', 2], ['M', 'T', 3]], $tree, 'Y');
    }

    #[Test]
    public function itTraversesTheGraphSpellingWhileRetainingTheWrittenSource(): void
    {
        $index = self::index(['A', 'B', 'C'], [['A', 'b', 1], ['b', 'C', 2]]);
        $tree = $index->multiSourceReach(['A']);
        self::assertRoute([['A', 'B', 1], ['B', 'C', 2]], $tree, 'C');
        $path = $tree->shortestPath('C', new ReachOutput());
        self::assertNotNull($path);
        self::assertSame('b', $path[1]->source->logical->toString());
    }

    #[Test]
    public function itRefusesAWholeWitnessWhenTheLastHopDoesNotFit(): void
    {
        $index = self::index(['A', 'B', 'C'], [['A', 'B', 1], ['B', 'C', 2]]);
        $tree = $index->multiSourceReach(['A']);
        $output = new ReachOutput(preview: 2);
        $output->reserveResult(['C']);
        try {
            $tree->shortestPath('C', $output);
            self::fail('A truncated preview must not escape.');
        } catch (ReachLimit $error) {
            self::assertSame('preview', $error->dimension);
            self::assertSame(2, $error->limit);
        }
        $this->expectException(ReachLimit::class);
        $tree->shortestPath('B', new ReachOutput(512));
    }

    #[Test]
    public function itChargesCachedAdjacencyToEachBanWithoutChangingEarlierTrees(): void
    {
        $index = self::index(['A', 'B'], [['A', 'B', 1]], 7);
        $first = $index->multiSourceReach(['A']);
        $second = $index->forOperation(new ReachWork(6))->multiSourceReach(['A']);
        self::assertTrue($second->reaches('B'));
        self::assertRoute([['A', 'B', 1]], $first, 'B');
        $this->expectException(ReachLimit::class);
        $second->shortestPath('B', new ReachOutput());
    }

    #[Test]
    public function itChargesIndexDiscoveryReverseSelectionAndEveryReconstructedHop(): void
    {
        // Two declarations, one occurrence, two discoveries, one incoming inspection,
        // one outgoing inspection for the successor and one witness step.
        foreach ([8, 9, 7, 6, 5, 4, 3, 2, 1] as $limit) {
            try {
                $index = self::index(['A', 'B'], [['A', 'B', 1]], $limit);
                $tree = $index->multiSourceReach(['B', 'B'], direction: 'reverse');
                self::assertRoute([['A', 'B', 1]], $tree, 'A');
                self::assertGreaterThanOrEqual(8, $limit);
            } catch (ReachLimit $error) {
                self::assertLessThan(8, $limit);
                self::assertSame('work', $error->dimension);
                self::assertSame($limit, $error->limit);
            }
        }
    }

    /**
     * @param list<string> $names
     * @param list<Row> $rows
     */
    private static function index(array $names, array $rows, int $limit = 100_000): ReachIndex
    {
        $edges = [];
        foreach ($rows as [$from, $to, $line]) {
            $source = self::declaration($from);
            $edges[] = Dependency::ofKind(
                $source,
                new LogicalClassPath(SymbolPath::fromClassFqn($to)),
                DependencyType::New_,
                new DependencyLocation($source->file, $line),
            );
        }
        $builder = new DependencyGraphBuilder(new UnplacedExternalClassSpelling());
        $graph = $builder->build($edges, self::facts(array_map(self::declaration(...), $names)))->graph;

        return new ReachIndex($graph, new ReachWork($limit));
    }

    private static function declaration(string $name, int $rank = 0): DeclarationPath
    {
        return DeclarationPath::of(SymbolPath::fromClassFqn($name), RelativePath::fromString('file.php'), DeclarationOrdinal::fromRank($rank));
    }

    /**
     * @param list<DeclarationPath> $paths
     *
     * @return list<ClassLikeDeclaration>
     */
    private static function facts(array $paths): array
    {
        return array_map(static fn(DeclarationPath $path): ClassLikeDeclaration => ClassLikeDeclaration::of($path, ClassType::Class_, false, false), $paths);
    }
}
