<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Evidence\DependencyModel\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Observation\GraphObservation;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Observation\GraphQueries;
use Qualimetrix\Analysis\Evidence\DependencyModel\DependencyGraphBuilder;
use Qualimetrix\Analysis\Evidence\DependencyModel\Extraction\DependencyLocation;
use Qualimetrix\Analysis\Evidence\DependencyModel\Query\CycleComponents;
use Qualimetrix\Analysis\Evidence\DependencyModel\Query\EdgeSelection;
use Qualimetrix\Analysis\Evidence\DependencyModel\Query\Membership;
use Qualimetrix\Analysis\Evidence\DependencyModel\Query\OccurrenceSite;
use Qualimetrix\Analysis\Evidence\DependencyModel\Query\Reachability;
use Qualimetrix\Analysis\Evidence\DependencyModel\Query\ShortestPaths;
use Qualimetrix\Analysis\Evidence\DependencyModel\Query\Traversal;
use Qualimetrix\Analysis\Evidence\DependencyModel\UnplacedExternalClassSpelling;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\ClassType;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\LogicalClassPath;
use Qualimetrix\Core\Symbol\SymbolPath;

#[CoversClass(GraphQueries::class)]
#[CoversClass(CycleComponents::class)]
#[CoversClass(EdgeSelection::class)]
#[CoversClass(Membership::class)]
#[CoversClass(Traversal::class)]
#[CoversClass(Reachability::class)]
#[CoversClass(ShortestPaths::class)]
#[CoversClass(OccurrenceSite::class)]
final class GraphQueriesTest extends TestCase
{
    #[Test]
    public function itReturnsOnlyDirectCallersWithTheirOwnSitesAtDepthOne(): void
    {
        $query = self::query([
            ['SecondController', 'FilterExpressionReader', 12],
            ['FirstController', 'FilterExpressionReader', 7],
            ['FilterExpressionReader', 'FilterToken', 4],
        ]);
        $items = $query->neighbors('FilterExpressionReader', 'dependents', 1, null, 50)['items'];
        self::assertSame(['FirstController', 'SecondController'], array_column($items, 'name'));
        foreach ($items as $index => $item) {
            self::assertSame([[
                'from' => $item['name'], 'to' => 'FilterExpressionReader',
                'file' => $item['name'] . '.php', 'line' => [7, 12][$index], 'kind' => 'new',
            ]], $item['members'][0]['sites']);
        }
        $token = $query->neighbors('FilterToken', 'dependents', 1, null, 50);
        self::assertSame(['FilterExpressionReader'], array_column($token['items'], 'name'));
    }

    #[Test]
    public function itKeepsTiedFinalOccurrencesAndFiltersEachHopBeforeMeasuringDistance(): void
    {
        $query = self::query([
            ['A', 'D', 3, DependencyType::Docblock], ['A', 'B', 1], ['A', 'C', 2],
            ['C', 'D', 1], ['B', 'D', 9], ['B', 'D', 2], ['B', 'D', 2],
            ['D', 'A', 1], ['C', 'Other', 1, DependencyType::Docblock],
        ]);
        $all = $query->neighbors('A', 'deps', 1, null, 10);
        self::assertSame('docblock', $all['items'][2]['members'][0]['sites'][0]['kind']);
        $filtered = $query->neighbors('A', 'deps', 4, 'new', 10);
        self::assertSame(['B', 'C', 'D'], array_column($filtered['items'], 'name'));
        $member = $filtered['items'][2]['members'][0];
        self::assertSame(2, $member['depth']);
        self::assertSame(['B', 'B', 'B', 'C'], array_column($member['sites'], 'from'));
        self::assertSame([2, 2, 9, 1], array_column($member['sites'], 'line'));
        $reverse = $query->neighbors('D', 'dependents', 2, 'new', 10);
        self::assertSame(['B', 'C'], array_column($reverse['items'][0]['members'][0]['sites'], 'to'));
    }

    #[Test]
    public function itGroupsAfterTraversalBeforeLimitingEveryListIndependently(): void
    {
        $query = self::query([['A', 'B', 1], ['B', "D\xff", 5], ['B', "D\xff", 1], ['A', 'Z', 1]]);
        $result = $query->neighbors('A', 'deps', 2, null, 1, static fn(string $class): array => match ($class) {
            'B' => [],
            'Z' => ['second', 'first'],
            default => ['first', 'first'],
        });
        self::assertSame(2, $result['omitted']); // The second named group and the unassigned bucket.
        $group = $result['items'][0];
        self::assertSame('first', $group['name']);
        self::assertSame(1, $group['omitted']);
        $member = $group['members'][0];
        self::assertSame("D\xff", $member['class']);
        self::assertSame(1, $member['omitted']);
        self::assertSame([1], array_column($member['sites'], 'line'));
    }

    #[Test]
    public function itSelectsLogicalSequencesAndSitesIndependentlyOfEncounterOrder(): void
    {
        $edges = [
            ['A', 'C', 3], ['C', 'D', 4], ['A', 'B', 13], ['B', 'D', 6],
            ['A', 'B', 2], ['A', 'B', 2, DependencyType::Docblock], ['D', 'A', 1], ['Isolate', 'Elsewhere', 1],
        ];
        $query = self::query($edges);
        $result = $query->paths('A', 'D', 5, 5);
        self::assertSame($result, self::query(array_reverse($edges))->paths('A', 'D', 5, 5));
        self::assertCount(2, $result['items']);
        self::assertSame(['B', 'D'], array_column($result['items'][0]['steps'], 'to'));
        self::assertSame(['C', 'D'], array_column($result['items'][1]['steps'], 'to'));
        self::assertSame([2, 6], array_column($result['items'][0]['steps'], 'line'));
        self::assertSame('docblock', $result['items'][0]['steps'][0]['kind']);
        self::assertSame(1, $query->paths('A', 'D', 1, 5)['omitted']);
        self::assertSame(1, $query->paths('A', 'D', 5, 1)['omitted']);
        self::assertSame([], $query->paths('A', 'Isolate', 5, 5)['items']);
        self::assertSame([['from' => 'A', 'to' => 'A', 'steps' => [], 'omitted' => 0]], $query->paths('A', 'A', 5, 5)['items']);
    }

    #[Test]
    public function itBoundsExponentialTiesWithoutEnumeratingTheHiddenSuffixes(): void
    {
        $edges = [];
        for ($i = 0; $i < 70; ++$i) {
            foreach (['B', 'C'] as $branch) {
                $edges[] = ['A' . $i, $branch . $i, 1];
                $edges[] = [$branch . $i, 'A' . ($i + 1), 2];
            }
        }
        $query = self::query($edges);
        $small = $query->paths('A0', 'A3', 3, 10);
        self::assertFalse($small['lowerBound']);
        self::assertSame(5, $small['omitted']);
        self::assertSame(['B0', 'A1', 'C1', 'A2', 'B2', 'A3'], array_column($small['items'][2]['steps'], 'to'));
        $large = $query->paths('A0', 'A70', 2, 3);
        self::assertTrue($large['lowerBound']);
        self::assertSame(\PHP_INT_MAX - 2, $large['omitted']);
        self::assertSame([137, 137], array_column($large['items'], 'omitted'));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Reduce --max-paths or --limit');
        $query->paths('A0', 'A70', 355, 355);
    }

    #[Test]
    public function itFiltersDirectedOccurrencesWithoutMultiplyingRepeatedLabels(): void
    {
        $rows = [
            ['C', 'B', 1], ['A', 'B', 10], ['A', 'B', 3], ['A', 'B', 3],
            ['A', 'B', 3, DependencyType::Docblock], ['B', 'A', 1], ['A', 'A', 2],
        ];
        $labels = static fn(string $name): array => [
            'groups' => $name === 'B' ? ['right', 'right'] : ['left', 'both'],
            'uncertain' => $name === 'A',
            'provisional' => $name === 'B',
        ];
        $query = self::query($rows);
        $result = $query->edges('left', 'right', 3, $labels);
        self::assertSame($result, self::query(array_reverse($rows))->edges('left', 'right', 3, $labels));
        self::assertSame(2, $result['omitted']);
        self::assertSame(['docblock', 'new', 'new'], array_column($result['items'], 'kind'));
        self::assertSame($result['items'][1], $result['items'][2]);
        self::assertSame([
            'from' => 'A', 'to' => 'B', 'file' => 'A.php', 'line' => 3, 'kind' => 'docblock',
            'uncertain' => true, 'provisional' => true,
        ], $result['items'][0]);
        self::assertCount(1, $query->edges('right', 'left', 10, $labels)['items']);
        self::assertSame([], $query->edges('A', 'A', 10)['items']);
        self::assertCount(4, $query->edges('A', 'B', 10)['items']);
    }

    #[Test]
    public function itUsesEligibleClassEdgesAndOrdinaryGroupCrossings(): void
    {
        $query = self::query([
            ['X', 'RuntimeException', 1, DependencyType::Extends], ['RuntimeException', 'X', 2],
            ['A', 'B', 3, DependencyType::Docblock], ['B', 'C', 4], ['C', 'A', 5],
            ['Y', 'Z', 6], ['Z', 'Y', 7], ['C', 'Y', 8],
        ]);
        self::assertSame(['extends'], array_column($query->edges('X', 'RuntimeException', 1)['items'], 'kind'));
        self::assertSame([
            'items' => [['members' => ['A'], 'omitted' => 2]],
            'omitted' => 1, 'uncertain' => false, 'provisional' => false,
        ], $query->cycles(1));
        self::assertSame([['A', 'B', 'C'], ['Y', 'Z']], array_column($query->cycles(10)['items'], 'members'));
        $groups = $query->cycles(10, static fn(string $name): array => [
            'groups' => [$name], 'uncertain' => false, 'provisional' => false,
        ]);
        self::assertSame([['A', 'B', 'C'], ['RuntimeException', 'X'], ['Y', 'Z']], array_column($groups['items'], 'members'));
    }

    #[Test]
    public function itProjectsCrossingsWithoutInventingPathsThroughUnassignedClasses(): void
    {
        $rows = [['A', 'B', 1], ['C', 'D', 2], ['B', 'C', 3], ['B', 'U', 4], ['U', 'A', 5]];
        $groups = static fn(string $name): array => [
            'groups' => match ($name) {
                'A' => ['10', 'S'],
                'B', 'C' => ['2'],
                'D' => ['10'],
                default => [],
            },
            'uncertain' => $name === 'U',
            'provisional' => $name === 'D',
        ];
        $query = self::query($rows);
        $result = $query->cycles(10, $groups);
        self::assertSame($result, self::query(array_reverse($rows))->cycles(10, $groups));
        self::assertSame([
            'items' => [['members' => ['10', '2'], 'omitted' => 0]],
            'omitted' => 0, 'uncertain' => true, 'provisional' => true,
        ], $result);
        self::assertCount(1, $query->edges('2', '2', 10, $groups)['items']);
        $incomplete = self::query([['A', 'B', 1], ['B', 'U', 2], ['U', 'A', 3]]);
        $empty = ['items' => [], 'omitted' => 0, 'uncertain' => true, 'provisional' => false];
        self::assertSame($empty, $incomplete->cycles(10, $groups));
        self::assertSame($empty, $incomplete->edges('2', '10', 10, $groups));
    }

    #[Test]
    public function itDoesNotTurnAlternativeOwnersOfOneEdgeIntoACycle(): void
    {
        $result = self::query([['A', 'B', 1], ['C', 'D', 2], ['D', 'C', 3]])->cycles(10, static fn(string $name): array => [
            'groups' => $name < 'C' ? ['left', 'right'] : [$name],
            'uncertain' => $name < 'C',
            'provisional' => false,
        ]);
        self::assertSame([['C', 'D']], array_column($result['items'], 'members'));
        self::assertTrue($result['uncertain']);
    }

    #[Test]
    public function itHandlesOverlappingMembershipsWithoutExpandingTheirCartesianProduct(): void
    {
        $labels = array_map(strval(...), range(1, 5000));
        $calls = [];
        $result = self::query([['A', 'B', 1], ['A', 'B', 2]])->cycles(2, static function (string $name) use (&$calls, $labels): array {
            $calls[] = $name;

            return ['groups' => $labels, 'uncertain' => false, 'provisional' => true];
        });
        self::assertSame(['A', 'B'], $calls);
        self::assertSame([['members' => ['1', '10'], 'omitted' => 4998]], $result['items']);
        self::assertTrue($result['provisional']);
    }

    /** @param list<array{0: string, 1: string, 2: int, 3?: DependencyType}> $rows */
    private static function query(array $rows): GraphQueries
    {
        $facts = $edges = [];
        foreach ($rows as $row) {
            [$from, $to, $line] = $row;
            $source = DeclarationPath::of(SymbolPath::fromClassFqn($from), RelativePath::fromString($from . '.php'), DeclarationOrdinal::fromRank(0));
            $facts[$from] = ClassLikeDeclaration::of($source, ClassType::Class_, false, false);
            $edges[] = Dependency::ofKind(
                $source,
                new LogicalClassPath(SymbolPath::fromClassFqn($to)),
                $row[3] ?? DependencyType::New_,
                new DependencyLocation($source->file, $line),
            );
        }
        $resolver = new UnplacedExternalClassSpelling();
        $input = (new DependencyGraphBuilder($resolver))->buildObserved($edges, array_values($facts))->input;
        self::assertNotNull($input);
        $observation = GraphObservation::capture($input, $resolver, \PHP_INT_MAX, \PHP_INT_MAX);
        self::assertNotNull($observation);

        return new GraphQueries($observation);
    }
}
