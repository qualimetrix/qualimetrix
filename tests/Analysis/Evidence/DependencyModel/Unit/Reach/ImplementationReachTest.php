<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Evidence\DependencyModel\Unit\Reach;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachIndex;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachLimit;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachOutput;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachTree;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachWork;
use Qualimetrix\Analysis\Evidence\DependencyModel\DependencyGraphBuilder;
use Qualimetrix\Analysis\Evidence\DependencyModel\Extraction\DependencyLocation;
use Qualimetrix\Analysis\Evidence\DependencyModel\Reach\Adjacency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Reach\DemandedTypes;
use Qualimetrix\Analysis\Evidence\DependencyModel\Reach\Hop;
use Qualimetrix\Analysis\Evidence\DependencyModel\Reach\ShortestPaths;
use Qualimetrix\Analysis\Evidence\DependencyModel\UnplacedExternalClassSpelling;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\ClassType;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\LogicalClassPath;
use Qualimetrix\Core\Symbol\SymbolPath;

/**
 * Rows read "source kind target"; their position is the line.
 *
 * @phpstan-import-type Step from ReachTree
 */
#[CoversClass(ReachIndex::class)]
#[CoversClass(DemandedTypes::class)]
#[CoversClass(Adjacency::class)]
#[CoversClass(Hop::class)]
#[CoversClass(ShortestPaths::class)]
final class ImplementationReachTest extends TestCase
{
    /**
     * @param list<string> $rows
     * @param string $reached Classes the entry reaches, in name order.
     */
    #[Test]
    #[DataProvider('provideDemand')]
    public function itDescendsOnlyFromATypeSomeoneAsksFor(array $rows, string $reached): void
    {
        $index = self::index($rows);
        $names = [...$index->multiSourceReach(['Entry'])->names()];
        sort($names);
        self::assertSame($reached, implode(' ', $names));
        foreach (['Entry', 'Port', 'Base', 'Impl', 'Sibling', 'External'] as $target) {
            self::assertSame(
                \in_array($target, $names, true),
                $index->multiSourceReach([$target], direction: 'reverse')->reaches('Entry'),
                $target,
            );
        }
    }

    /** @return iterable<string, array{list<string>, string}> */
    public static function provideDemand(): iterable
    {
        yield 'a port and its adapter' => [['Entry type_hint Port', 'Impl implements Port'], 'Entry Impl Port'];
        yield 'an enum or class in PHPDoc' => [['Entry docblock Port', 'Impl implements Port'], 'Entry Impl Port'];
        yield 'a service locator key' => [['Entry class_const_fetch Port', 'Impl implements Port'], 'Entry Impl Port'];
        yield 'an abstract base between them' => [
            ['Entry type_hint Port', 'Base implements Port', 'Impl extends Base'], 'Base Entry Impl Port',
        ];
        yield 'an interface extending the port' => [
            ['Entry type_hint Port', 'Base extends Port', 'Impl implements Base'], 'Base Entry Impl Port',
        ];
        yield 'siblings under a shared parent' => [['Entry extends Base', 'Sibling extends Base'], 'Base Entry'];
        yield 'siblings under a parent named in its generic PHPDoc' => [
            ['Entry extends Base', 'Entry docblock Base', 'Sibling extends Base'], 'Base Entry',
        ];
        yield 'an anonymous subtype does not excuse the PHPDoc' => [
            ['Entry anonymous Base', 'Entry docblock Base', 'Sibling extends Base'], 'Base Entry Sibling',
        ];
        yield 'siblings of a reached adapter' => [
            ['Entry new Impl', 'Impl implements Port', 'Sibling implements Port'], 'Entry Impl Port',
        ];
        yield 'an exact instance' => [['Entry new Base', 'Impl extends Base'], 'Base Entry'];
        yield 'an applied attribute' => [['Entry attribute Base', 'Impl extends Base'], 'Base Entry'];
        yield 'a parent that asks for itself' => [
            ['Entry extends Base', 'Base type_hint Base', 'Base type_hint Port', 'Port type_hint Base', 'Impl extends Base'],
            'Base Entry Impl Port',
        ];
        yield 'a type outside the project' => [['Entry type_hint External', 'Impl implements External'], 'Entry External'];
        yield 'an external parent of a demanded type' => [
            ['Entry type_hint Port', 'Port extends External', 'Impl implements External'], 'Entry External Port',
        ];
        yield 'an anonymous implementation' => [['Entry type_hint Port', 'Impl anonymous Port'], 'Entry Port'];
        yield 'a trait and its users' => [['Entry type_hint Base', 'Impl trait_use Base'], 'Base Entry'];
        yield 'an entry point names itself only' => [['Impl implements Entry'], 'Entry'];
        yield 'an inheritance cycle' => [
            ['Entry type_hint Base', 'Base extends Impl', 'Impl extends Base'], 'Base Entry Impl',
        ];
    }

    #[Test]
    public function itAgreesWithTheDefinitionOnEveryThreeClassGraph(): void
    {
        $names = ['A', 'B', 'C'];
        $pairs = [['A', 'B'], ['A', 'C'], ['B', 'A'], ['B', 'C'], ['C', 'A'], ['C', 'B']];
        for ($code = 0; $code < 4 ** 6; ++$code) {
            $rows = [];
            foreach ($pairs as $digit => [$from, $to]) {
                $kind = ['', 'type_hint', 'new', 'implements'][intdiv($code, 4 ** $digit) % 4];
                if ($kind !== '') {
                    $rows[] = $from . ' ' . $kind . ' ' . $to;
                }
            }
            self::compareWithDefinition($names, $rows);
        }
    }

    #[Test]
    public function itPrefersTheLeastClassSequenceInBothDirectionsAndInputOrders(): void
    {
        // The descent offers the smaller middle name through the larger parent and vice versa.
        $rows = [
            'S extends P', 'S type_hint P', 'P type_hint Q', 'P new R', 'O extends P', 'O new T', 'Q new T', 'R type_hint T',
            'T implements Q', 'S new R', 'R extends P', 'T type_hint S',
        ];
        self::compareWithDefinition(['O', 'P', 'Q', 'R', 'S', 'T'], $rows);
        self::compareWithDefinition(['T', 'S', 'R', 'Q', 'P', 'O'], array_reverse($rows));

        // The descent wins by the name of the type it starts from, by the subtype's own
        // name, and over an ordinary step from a parent that is both named and demanded.
        foreach ([
            [['S new B', 'S type_hint A', 'Z extends A', 'B new Y', 'Y new T', 'Z new T', 'A extends B'], ['A', 'Z', 'T']],
            [['S type_hint P', 'P new Z', 'A extends P', 'A new T', 'Z new T'], ['P', 'A', 'T']],
            [['S extends P', 'S type_hint P', 'P new Z', 'A extends P', 'A new T', 'Z new T'], ['P', 'A', 'T']],
        ] as [$rows, $expected]) {
            foreach ([$rows, array_reverse($rows)] as $input) {
                $index = self::index($input);
                self::assertSame($expected, array_column(self::path($index->multiSourceReach(['S']), 'T'), 'to'));
                self::assertSame($expected, array_column(self::path($index->multiSourceReach(['T'], direction: 'reverse'), 'S'), 'to'));
            }
        }
    }

    #[Test]
    public function itMarksTheDescentAtTheSubtypeAndMayNameAClassTwice(): void
    {
        $index = self::index(['Entry new Base', 'Base new Helper', 'Helper type_hint Base', 'Impl extends Base']);
        $expected = [
            ['Entry', 'Base', 'new', 1],
            ['Base', 'Helper', 'new', 2],
            ['Helper', 'Base', 'type_hint', 3],
            ['Base', 'Impl', ReachTree::IMPLEMENTATION, 4],
        ];
        foreach ([[$index->multiSourceReach(['Entry']), 'Impl'], [$index->multiSourceReach(['Impl'], direction: 'reverse'), 'Entry']] as [$tree, $end]) {
            self::assertSame($expected, array_map(
                static fn(array $step): array => [$step['from'], $step['to'], $step['kind'], $step['edge']->location->line()],
                self::path($tree, $end),
            ));
            self::assertSame(4, $tree->distance($end));
        }
    }

    #[Test]
    public function itOmitsATypeThatOnlyLeadsDownFromTheConsumers(): void
    {
        $index = self::index(['Entry type_hint Port', 'Impl implements Port', 'Direct new Impl']);
        self::assertSame(['Direct', 'Entry', 'Impl'], self::names($index->multiSourceReach(['Impl'], direction: 'reverse')));
        self::assertSame(['Direct', 'Impl'], self::names($index->multiSourceReach(['Impl'], direction: 'reverse', depth: 1)));
    }

    #[Test]
    public function itLetsALaterPassDescendFromATypeTheEarlierOneOnlyNamed(): void
    {
        $index = self::index(['A new Base', 'B type_hint Base', 'Impl extends Base']);
        $first = $index->multiSourceReach(['A']);
        $second = $index->multiSourceReach(['B'], static fn(string $vertex): bool => !$first->reaches($vertex));
        self::assertSame(['A', 'Base'], self::names($first));
        self::assertSame(['B', 'Base', 'Impl'], self::names($second));

        $first = $index->multiSourceReach(['B']);
        $second = $index->multiSourceReach(['A'], static fn(string $vertex): bool => !$first->reaches($vertex));
        self::assertSame(['A'], self::names($second));
    }

    #[Test]
    public function itChargesTheDescentAndReservesItsPublishedKind(): void
    {
        $rows = ['A type_hint P', 'I implements P'];
        // Index 5 (3 declarations, 2 occurrences), connect 3 hops, discover 4 vertices
        // (P both demanded and named by I), inspect 3, reconstruct 2.
        self::assertCount(2, self::path(self::index($rows, 17)->multiSourceReach(['A']), 'I'));
        $tree = self::index($rows, 16)->multiSourceReach(['A']);
        try {
            $tree->shortestPath('I', new ReachOutput());
            self::fail('The last hop must be charged.');
        } catch (ReachLimit $limit) {
            self::assertSame('work', $limit->dimension);
        }
        // Two hops: 512 bytes each and four per character of both names, the kind and the file.
        $bytes = 2 * 512 + 4 * (2 + \strlen('type_hint') + 8 + 2 + \strlen('implementation') + 8);
        $tree = self::index($rows)->multiSourceReach(['A']);
        self::assertNotNull($tree->shortestPath('I', new ReachOutput($bytes)));
        $this->expectException(ReachLimit::class);
        $tree->shortestPath('I', new ReachOutput($bytes - 1));
    }

    /**
     * @param list<string> $names
     * @param list<string> $rows
     */
    private static function compareWithDefinition(array $names, array $rows): void
    {
        $index = self::index($rows, names: $names);
        $edges = array_map(static fn(string $row): array => explode(' ', $row), $rows);
        foreach ($names as $from) {
            $forward = $index->multiSourceReach([$from]);
            $routes = [];
            self::walk($edges, $from, false, [], [$from], $routes);
            foreach ($names as $to) {
                $candidates = $routes[$to] ?? [];
                usort($candidates, static fn(array $a, array $b): int => [\count($a), $a] <=> [\count($b), $b]);
                $expected = $candidates[0] ?? null;
                $context = implode(', ', $rows) . ": {$from} to {$to}";
                foreach ([[$forward, $to], [$index->multiSourceReach([$to], direction: 'reverse'), $from]] as [$tree, $end]) {
                    self::assertSame($expected !== null, $tree->reaches($end), $context);
                    self::assertSame($expected === null ? null : \count($expected) - 1, $tree->distance($end), $context);
                    if ($expected === null) {
                        self::assertNull($tree->shortestPath($end, new ReachOutput()), $context);
                        continue;
                    }
                    $steps = self::path($tree, $end);
                    self::assertSame($expected, [$from, ...array_column($steps, 'to')], $context);
                    self::assertJustified($edges, $steps, $context);
                }
            }
        }
    }

    /**
     * The definition itself: a walk that never repeats a class in the same state.
     *
     * @param list<list<string>> $edges
     * @param array<string, true> $seen
     * @param non-empty-list<string> $path
     * @param array<string, list<non-empty-list<string>>> $routes
     */
    private static function walk(array $edges, string $name, bool $demanded, array $seen, array $path, array &$routes): void
    {
        $state = $name . ($demanded ? '+' : '-');
        if (isset($seen[$state])) {
            return;
        }
        $seen[$state] = true;
        $routes[$name][] = $path;
        foreach ($edges as [$source, $kind, $target]) {
            if ($source === $name) {
                self::walk($edges, $target, $kind === 'type_hint', $seen, [...$path, $target], $routes);
            }
            if ($demanded && $target === $name && \in_array($kind, ['implements', 'extends'], true)) {
                self::walk($edges, $source, true, $seen, [...$path, $source], $routes);
            }
        }
    }

    /**
     * @param list<list<string>> $edges
     * @param list<Step> $steps
     */
    private static function assertJustified(array $edges, array $steps, string $context): void
    {
        $demanded = false;
        foreach ($steps as $step) {
            if ($step['kind'] === ReachTree::IMPLEMENTATION) {
                self::assertTrue($demanded, $context);
                $kinds = ['implements', 'extends'];
                [$source, $target] = [$step['to'], $step['from']];
            } else {
                $kinds = [$step['kind']];
                [$source, $target] = [$step['from'], $step['to']];
                $demanded = $step['kind'] === 'type_hint';
            }
            $line = $step['edge']->location->line();
            self::assertNotNull($line);
            [$from, $kind, $to] = $edges[$line - 1];
            self::assertSame([$source, $target], [$from, $to], $context);
            self::assertContains($kind, $kinds, $context);
        }
    }

    /** @return list<Step> */
    private static function path(ReachTree $tree, string $name): array
    {
        $path = $tree->shortestPath($name, new ReachOutput());
        self::assertNotNull($path);

        return $path;
    }

    /** @return list<string> */
    private static function names(ReachTree $tree): array
    {
        $names = [...$tree->names()];
        sort($names);

        return $names;
    }

    /**
     * @param list<string> $rows
     * @param list<string>|null $names Every class in the rows except External when omitted.
     */
    private static function index(array $rows, int $limit = 100_000, ?array $names = null): ReachIndex
    {
        $edges = $found = [];
        foreach ($rows as $position => $row) {
            [$from, $kind, $to] = explode(' ', $row);
            $found[$from] = $found[$to] = true;
            $source = self::declaration($from);
            $target = new LogicalClassPath(SymbolPath::fromClassFqn($to));
            $location = new DependencyLocation($source->file, $position + 1);
            $edges[] = $kind === 'anonymous'
                ? Dependency::ofClassLike($source, $target, DependencyType::Extends, $location, true, false)
                : Dependency::ofKind($source, $target, DependencyType::from($kind), $location);
        }
        $facts = array_map(
            static fn(string $name): ClassLikeDeclaration => ClassLikeDeclaration::of(self::declaration($name), ClassType::Class_, false, false),
            $names ?? array_values(array_diff(array_keys($found), ['External'])),
        );
        $graph = (new DependencyGraphBuilder(new UnplacedExternalClassSpelling()))->build($edges, $facts)->graph;

        return (new ReachIndex($graph, new ReachWork($limit)))->throughImplementations();
    }

    private static function declaration(string $name): DeclarationPath
    {
        return DeclarationPath::of(SymbolPath::fromClassFqn($name), RelativePath::fromString('file.php'), DeclarationOrdinal::fromRank(0));
    }
}
