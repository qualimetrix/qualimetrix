<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Evidence\DependencyModel\Unit;

use Generator;
use PhpParser\NodeTraverser;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ExternalClassSpellingInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\GraphInputEvidence;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Observation\GraphObservation;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Observation\GraphQueries;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Observation\GraphRecords;
use Qualimetrix\Analysis\Evidence\DependencyModel\DependencyGraphBuilder;
use Qualimetrix\Analysis\Evidence\DependencyModel\Extraction\DependencyVisitor;
use Qualimetrix\Analysis\Evidence\DependencyModel\GraphGrowth;
use Qualimetrix\Analysis\Evidence\DependencyModel\Observation\DeclarationRecord;
use Qualimetrix\Analysis\Evidence\DependencyModel\Observation\GraphRecord;
use Qualimetrix\Analysis\Evidence\DependencyModel\Observation\GraphRecordStream;
use Qualimetrix\Analysis\Evidence\DependencyModel\Observation\OccurrenceRecord;
use Qualimetrix\Analysis\Evidence\DependencyModel\Observation\OutgoingIndex;
use Qualimetrix\Analysis\Evidence\DependencyModel\Observation\OutgoingReader;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\DeclarationRegistrarFactory;
use Qualimetrix\Core\Ast\NameResolution;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Infrastructure\Ast\DocumentedTypeSyntaxFactory;
use RuntimeException;
use UnexpectedValueException;
use WeakReference;

#[CoversClass(GraphRecords::class)]
#[CoversClass(GraphGrowth::class)]
#[CoversClass(GraphRecord::class)]
#[CoversClass(GraphRecordStream::class)]
#[CoversClass(DeclarationRecord::class)]
#[CoversClass(OccurrenceRecord::class)]
#[CoversClass(OutgoingIndex::class)]
#[CoversClass(OutgoingReader::class)]
final class GraphRecordsTest extends TestCase
{
    #[Test]
    public function itIndexesDistinctObjectsRepresentingTheSameDeclarationAsOneRun(): void
    {
        $rows = self::records();
        $left = GraphRecords::decode($rows, self::resolver(), 1000, 10000)->input;
        $right = GraphRecords::decode($rows, self::resolver(), 1000, 10000)->input;
        self::assertNotSame($left->dependencies[0]->source, $right->dependencies[0]->source);
        $input = new GraphInputEvidence([...$left->dependencies, ...$right->dependencies], $left->declarations, $left->canonicalByFold, $left->lookups);
        $graph = GraphObservation::capture($input, self::resolver(), 10000, 100000);
        self::assertNotNull($graph);
        $index = iterator_to_array(GraphRecords::outgoingIndex($graph, static function (): void {}));
        self::assertSame([['source', 1, 3, 1], ['source', 2, 4, 0], ['run', 0, 0, 2]], $index);
        $selection = self::direct(iterator_to_array(GraphRecords::encode($graph)), $index, 'App\A', 1);
        self::assertSame((new GraphQueries($graph))->neighbors('App\A', 'deps', 1, null, 1), $selection);
    }

    #[Test]
    public function itMatchesFullPreviewsAcrossDisjointPhysicalRunsAndDuplicateSites(): void
    {
        $original = self::observe(<<<'PHP'
            <?php
            namespace App;
            class A extends a { function f() { new Thing(); new Thing(); new \Closure(); } }
            class B { function f() { new a(); } }
            if (false) { class a { function g() { new THING(); new Other(); } } }
            PHP);
        $rows = iterator_to_array(GraphRecords::encode($original));
        [$rows[7], $rows[8]] = [$rows[8], $rows[7]];
        $graph = GraphRecords::decode($rows, self::resolver(), 100000, 1000000);
        $index = iterator_to_array(GraphRecords::outgoingIndex($graph, static function (): void {}));
        self::assertSame(['source', 1, 6, 3], $index[0]);
        self::assertSame([['run', 0, 0, 3], ['run', 0, 4, 1], ['run', 2, 5, 2]], \array_slice($index, 5, 3));
        $queries = new GraphQueries($graph);
        foreach ($graph->input->canonicalByFold as $name) {
            foreach ([1, 50] as $limit) {
                self::assertSame($queries->neighbors($name, 'deps', 1, null, $limit), self::direct($rows, $index, $name, $limit));
            }
        }
    }

    #[Test]
    #[TestWith(['graph', 0, 1, \PHP_INT_MAX])]
    #[TestWith(['graph', 0, 4, 0])]
    #[TestWith(['graph', 0, 4, 2])]
    #[TestWith(['graph', 1, 1, 'Wrong'])]
    #[TestWith(['graph', 2, 1, 1])]
    #[TestWith(['graph', 2, 2, 'Unknown'])]
    #[TestWith(['graph', 2, 4, 0])]
    #[TestWith(['graph', 3, 3, 'external'])]
    #[TestWith(['graph', 4, 2, 'Different'])]
    #[TestWith(['graph', 4, 3, 'invalid'])]
    #[TestWith(['outgoing', 0, 1, 2])]
    #[TestWith(['outgoing', 0, 2, 2])]
    #[TestWith(['outgoing', 0, 3, \PHP_INT_MAX])]
    #[TestWith(['outgoing', 2, 1, 1])]
    #[TestWith(['outgoing', 2, 2, \PHP_INT_MAX])]
    #[TestWith(['outgoing', 2, 3, 0])]
    #[TestWith(['outgoing', 2, 3, '1'])]
    public function itRejectsDamagedOutgoingEvidence(string $section, int $row, int $column, mixed $value): void
    {
        $rows = self::records();
        $graph = GraphRecords::decode($rows, self::resolver(), 100000, 1000000);
        $sections = ['graph' => $rows, 'outgoing' => iterator_to_array(GraphRecords::outgoingIndex($graph, static function (): void {}))];
        $sections[$section][$row][$column] = $value;
        $this->expectException(UnexpectedValueException::class);
        self::direct($sections['graph'], $sections['outgoing'], 'App\A', 1);
    }

    #[Test]
    public function itRejectsOverlappingRunsAndShortReadsAndChargesSlicesTogether(): void
    {
        $graph = self::observe('<?php class A { function f() { new B(); new B(); } }');
        $rows = iterator_to_array(GraphRecords::encode($graph));
        $index = iterator_to_array(GraphRecords::outgoingIndex($graph, static function (): void {}));
        $overlap = [['source', 1, 3, 2], $index[1], ['run', 0, 0, 1], ['run', 0, 0, 1]];
        foreach ([[$overlap, 1000], [\array_slice($index, 0, -1), 1000], [$index, 250]] as [$input, $budget]) {
            try {
                self::direct($rows, $input, 'A', 1, $budget);
                self::fail('Accepted invalid slices.');
            } catch (UnexpectedValueException) {
                self::addToAssertionCount(1);
            }
        }
    }

    /**
     * @param array<array<mixed>> $graph
     * @param array<array<mixed>> $index
     *
     * @return array<string,mixed>
     */
    private static function direct(array $graph, array $index, string $name, int $limit, int $entries = 100000): array
    {
        return GraphRecords::direct(
            static function (string $section, int $first, int $count) use ($graph, $index): array {
                self::assertGreaterThan(0, $count);

                return \array_slice($section === 'graph' ? $graph : $index, $first - 1, $count);
            },
            static fn(): string => $name,
            $limit,
            $entries,
            1000000,
            static function (): void {},
        );
    }

    #[Test]
    #[TestWith(['rows'])]
    #[TestWith(['admission'])]
    #[TestWith(['spelling'])]
    #[TestWith(['statuses'])]
    public function itPreservesOperationalRefusalsDuringAndAfterRecordConsumption(string $phase): void
    {
        $graph = self::observe('<?php class A { function f() {' . implode('', array_map(
            static fn(int $i): string => "new Thing{$i}();",
            range(1, 100),
        )) . '} }');
        $rows = (static function () use ($graph): Generator {
            yield from GraphRecords::encode($graph);
        })();
        $closed = new class implements ExternalClassSpellingInterface {
            public int $calls = 0;

            public function declaredSpelling(string $className): ?string
            {
                ++$this->calls;

                return null;
            }
        };
        $failure = new RuntimeException('Out of memory allowance.');
        $checkpoint = static function (int $bytes) use ($failure, $phase, $rows, $closed): void {
            $current = match (true) {
                $rows->valid() => 'rows',
                $closed->calls === 0 => 'admission',
                $closed->calls < 100 => 'spelling',
                default => 'statuses',
            };
            if ($current === $phase && $bytes >= 1024) {
                throw $failure;
            }
        };
        try {
            GraphRecords::decode($rows, $closed, 100000, 1000000, $checkpoint);
            self::fail('Graph growth escaped its checkpoint.');
        } catch (RuntimeException $error) {
            self::assertSame($failure, $error);
        }
    }

    #[Test]
    public function itSharesRewrittenPathsAcrossRepeatedDeclarationsAndSitesWithoutRetainingTheCheckpoint(): void
    {
        $name = str_repeat('Long', 3000) . '\\C';
        $variant = strtolower($name);
        $rows = [['counts', 33, 2, 1, 0], ['declaration', $name, 'a.php', 0, 'class', false, false]];
        for ($i = 0; $i < 32; ++$i) {
            $rows[] = ['declaration', $variant, 'b.php', $i, 'class', false, false];
        }
        $rows[] = ['edge', 32, $name, 'extends', 7, null, null, false, false, true];
        $rows[] = ['edge', 3, $variant, 'new', 8, null, null, false, false, false];
        $rows[] = ['node', $variant, $name, 'declared'];
        $largest = 0;
        $checkpoint = static function (int $bytes) use (&$largest): void {
            $largest = max($largest, $bytes);
        };
        $reference = WeakReference::create($checkpoint);
        $graph = GraphRecords::decode($rows, self::resolver(), 100000, 100000000, $checkpoint);
        $facts = $graph->facts($checkpoint);
        unset($checkpoint);
        self::assertNull($reference->get());
        self::assertGreaterThan(0, $largest);
        self::assertSame($rows, iterator_to_array(GraphRecords::encode($graph)));
        self::assertEquals($graph->facts(), $facts);
        $declarations = $facts->getClassLikeDeclarations();
        self::assertCount(33, $declarations);
        self::assertSame($declarations[1]->logical, $declarations[32]->logical);
        self::assertSame([], $facts->getAllDependencies());
        self::assertCount(1, $facts->getDeclarationDependencies());
        $edge = $facts->getDeclarationDependencies()[0];
        self::assertSame($declarations[32]->declaration, $edge->source);
        self::assertSame($declarations[1]->logical, $edge->target);
        self::assertSame($declarations[1]->logical->symbolPath, $edge->sourceLogical());
    }

    #[Test]
    public function itPreservesSignaturePerOccurrenceThroughReplayAndCanonicalization(): void
    {
        $graph = self::observe('<?php class A { private b $x; public b $y; } class B {}');
        $rows = iterator_to_array(GraphRecords::encode($graph));
        self::assertCount(10, $rows[3]);
        self::assertFalse($rows[3][9]);
        self::assertTrue($rows[4][9]);
        $restored = GraphRecords::decode($rows, self::resolver(), 1000, 10000);
        foreach ([$restored->graph(), $restored->facts()] as $projection) {
            $edges = $projection->getAllDependencies();
            self::assertSame(['B', 'B'], array_map(static fn(Dependency $edge): string => $edge->targetLogical()->toString(), $edges));
            self::assertFalse($edges[0]->isSignature());
            self::assertTrue($edges[1]->isSignature());
        }
    }

    #[Test]
    public function itRequiresTheSignatureFieldEvenForAnImplementationEdge(): void
    {
        $rows = self::records();
        unset($rows[2][9]);
        $this->expectException(UnexpectedValueException::class);
        GraphRecords::decode($rows, self::resolver(), 1000, 10000);
    }

    #[Test]
    public function itRefusesANonBooleanSignatureOnANativeType(): void
    {
        $rows = iterator_to_array(GraphRecords::encode(self::observe('<?php class A { public B $x; }')));
        $rows[2][9] = 1;
        $this->expectException(UnexpectedValueException::class);
        GraphRecords::decode($rows, self::resolver(), 1000, 10000);
    }

    #[Test]
    public function itChargesTheSignatureSlotForEachOccurrence(): void
    {
        $rows = self::records();
        GraphRecords::decode($rows, self::resolver(), 161, 10000);
        $this->expectException(UnexpectedValueException::class);
        GraphRecords::decode($rows, self::resolver(), 160, 10000);
    }

    #[Test]
    public function itRestoresOrderedPhysicalFactsAndEveryGraphProjection(): void
    {
        $graph = self::observe(<<<'PHP'
            <?php
            namespace App;
            class Alone {}
            interface I extends \Countable {}
            #[Marker]
            class A extends a {
                use T { foo as __toString; }
                /** @var DocsOnly */
                private ?Thing $property;
                function run(): void {
                    new Thing(); new Thing();
                    new class extends Base {};
                }
            }
            if (false) { class A { function __toString() { return ''; } function f() { new Other(); } } }
            PHP);
        $restored = GraphRecords::decode(GraphRecords::encode($graph), self::resolver(), 100000, 1000000);
        self::assertEquals($graph->input, $restored->input);
        self::assertSame($graph->statusByFold, $restored->statusByFold);
        self::assertSame($graph->input->canonicalByFold, $restored->input->canonicalByFold);
        self::assertEquals($graph->graph(), $restored->graph());
        self::assertSame(iterator_to_array(GraphRecords::encode($graph)), iterator_to_array(GraphRecords::encode($restored)));
        $edges = $restored->input->dependencies;
        $types = array_column($edges, 'type');
        self::assertContains(DependencyType::Docblock, $types);
        self::assertContains(DependencyType::Attribute, $types);
        self::assertContains(DependencyType::PropertyType, $types);
        self::assertSame('external', $restored->statusByFold['app\thing']);
        self::assertSame('unresolved', $restored->statusByFold['app\docsonly']);
        self::assertSame('declared', $restored->statusByFold['app\alone']);
        $new = array_keys($types, DependencyType::New_, true);
        self::assertCount(3, $new);
        self::assertEquals($edges[$new[0]], $edges[$new[1]]);
        self::assertSame(1, $edges[$new[2]]->source->ordinal->value);
    }

    #[Test]
    public function itRequiresCountsEvenForAnEmptyGraph(): void
    {
        $graph = self::observe('<?php');
        self::assertEquals($graph, GraphRecords::decode(GraphRecords::encode($graph), self::resolver(), 1, 1));
        $this->expectException(UnexpectedValueException::class);
        GraphRecords::decode([], self::resolver(), 1, 1);
    }

    #[Test]
    #[TestWith([0, 1, -1])]
    #[TestWith([0, 2, '1'])]
    #[TestWith([0, 3, \PHP_INT_MAX])]
    #[TestWith([1, 0, 'edge'])]
    #[TestWith([1, 1, '12'])]
    #[TestWith([1, 2, './a.php'])]
    #[TestWith([1, 2, '../a.php'])]
    #[TestWith([1, 3, -1])]
    #[TestWith([1, 4, 'unknown'])]
    #[TestWith([1, 5, 1])]
    #[TestWith([2, 1, 1])]
    #[TestWith([2, 2, 'Unknown'])]
    #[TestWith([2, 3, 'unknown'])]
    #[TestWith([2, 3, 'attribute'])]
    #[TestWith([2, 3, 'type_hint'])]
    #[TestWith([2, 4, 0])]
    #[TestWith([2, 4, 1.0])]
    #[TestWith([2, 5, 'nullable'])]
    #[TestWith([2, 6, 'property'])]
    #[TestWith([2, 7, true])]
    #[TestWith([2, 8, true])]
    #[TestWith([2, 9, null])]
    #[TestWith([2, 9, true])]
    #[TestWith([2, 10, false])]
    #[TestWith([3, 1, 'app\thing'])]
    #[TestWith([3, 1, '42'])]
    #[TestWith([3, 2, 'a'])]
    #[TestWith([3, 3, 'external'])]
    #[TestWith([4, 3, 'declared'])]
    #[TestWith([5, 1, ['invalid']])]
    #[TestWith([5, 2, null])]
    public function itRejectsMalformedOrInconsistentRecords(int $row, int $column, mixed $value): void
    {
        $records = self::records();
        $records[$row][$column] = $value;
        $this->expectException(UnexpectedValueException::class);
        GraphRecords::decode($records, self::resolver(), 1000, 10000);
    }

    #[Test]
    #[TestWith(['attribute', 6, 'invalid'])]
    #[TestWith(['type_hint', 5, 'invalid'])]
    #[TestWith(['attribute', 6, 1])]
    #[TestWith(['property_type', 5, false])]
    public function itRefusesUnknownOrMistypedOccurrenceDetails(string $kind, int $column, mixed $value): void
    {
        $rows = self::records();
        $rows[2][3] = $kind;
        $rows[2][$column] = $value;
        $this->expectException(UnexpectedValueException::class);
        GraphRecords::decode($rows, self::resolver(), 1000, 10000);
    }

    #[Test]
    public function itRejectsDuplicateDeclarationsOrderingTruncationAndTrailingData(): void
    {
        $rows = self::records();
        $duplicate = $rows;
        $duplicate[0][1] = 2;
        array_splice($duplicate, 1, 0, [$rows[1]]);
        $reordered = $rows;
        [$reordered[3], $reordered[4]] = [$rows[4], $rows[3]];
        $keyed = $rows;
        $keyed[1]['end'] = array_pop($keyed[1]);
        foreach ([$duplicate, $reordered, $keyed, \array_slice($rows, 0, -1), [...$rows, null]] as $invalid) {
            try {
                GraphRecords::decode($invalid, self::resolver(), 1000, 10000);
                self::fail('Invalid graph accepted.');
            } catch (UnexpectedValueException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    #[TestWith(['interface', 'extends'])]
    #[TestWith(['trait', 'extends'])]
    #[TestWith(['interface', 'implements'])]
    public function itChecksInheritanceAgainstTheExactSource(string $kind, string $relation): void
    {
        $rows = self::records();
        $rows[1][4] = $kind;
        $rows[2][3] = $relation;
        $this->expectException(UnexpectedValueException::class);
        GraphRecords::decode($rows, self::resolver(), 1000, 10000);
    }

    #[Test]
    #[TestWith([100, 10000])]
    #[TestWith([1000, 100])]
    public function itEnforcesReplayLimitsBeforeSpelling(int $entries, int $bytes): void
    {
        $closed = $this->createMock(ExternalClassSpellingInterface::class);
        $closed->expects(self::never())->method('declaredSpelling');
        $this->expectException(UnexpectedValueException::class);
        GraphRecords::decode(self::records(), $closed, $entries, $bytes);
    }

    #[Test]
    public function itRejectsAnUnavailableClosedAnswer(): void
    {
        $closed = $this->createMock(ExternalClassSpellingInterface::class);
        $closed->expects(self::once())->method('declaredSpelling')->willThrowException(new RuntimeException());
        $this->expectException(UnexpectedValueException::class);
        GraphRecords::decode(self::records(), $closed, 1000, 10000);
    }

    /** @return list<list<mixed>> */
    private static function records(): array
    {
        $graph = self::observe('<?php namespace App; class A { function f() { new Thing(); } }');

        return iterator_to_array(GraphRecords::encode($graph), false);
    }

    private static function observe(string $code): GraphObservation
    {
        $ast = (new ParserFactory())->createForNewestSupportedVersion()->parse($code);
        self::assertNotNull($ast);
        NameResolution::resolve($ast);
        $registrar = (new DeclarationRegistrarFactory())->createForFile();
        $visitor = new DependencyVisitor(DocumentedTypeSyntaxFactory::create());
        $visitor->beginFile(RelativePath::fromString("a\xff.php"), $registrar->index());
        (new NodeTraverser($registrar, $visitor))->traverse($ast);
        $builder = new DependencyGraphBuilder(self::resolver());
        $input = $builder->buildObserved($visitor->dependencies(), $visitor->classLikeDeclarations())->input;
        self::assertNotNull($input);
        $graph = GraphObservation::capture($input, self::resolver(), 100000, 1000000);
        self::assertNotNull($graph);

        return $graph;
    }

    private static function resolver(): ExternalClassSpellingInterface
    {
        return new class implements ExternalClassSpellingInterface {
            public function declaredSpelling(string $className): ?string
            {
                return $className === 'App\Thing' ? 'App\Thing' : null;
            }
        };
    }
}
