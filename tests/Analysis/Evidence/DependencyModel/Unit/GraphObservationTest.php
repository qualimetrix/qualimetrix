<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Evidence\DependencyModel\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\AttributeSite;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyLocationInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ExternalClassSpellingInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\GraphInputEvidence;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Observation\GraphObservation;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\TypeShape;
use Qualimetrix\Analysis\Evidence\DependencyModel\DependencyGraphBuilder;
use Qualimetrix\Analysis\Evidence\DependencyModel\Extraction\DependencyLocation;
use Qualimetrix\Analysis\Evidence\DependencyModel\Observation\GraphAdmission;
use Qualimetrix\Analysis\Evidence\DependencyModel\Observation\ReplayBudget;
use Qualimetrix\Analysis\Evidence\DependencyModel\Observation\SpellingReplay;
use Qualimetrix\Analysis\Evidence\DependencyModel\Projection\DependencyFacts;
use Qualimetrix\Analysis\Evidence\DependencyModel\UnplacedExternalClassSpelling;
use Qualimetrix\Analysis\Finding\Contract\Location;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\ClassType;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\LogicalClassPath;
use Qualimetrix\Core\Symbol\SymbolPath;
use RuntimeException;
use WeakReference;

#[CoversClass(GraphObservation::class)]
#[CoversClass(GraphAdmission::class)]
#[CoversClass(ReplayBudget::class)]
#[CoversClass(SpellingReplay::class)]
#[CoversClass(DependencyGraphBuilder::class)]
#[CoversClass(DependencyFacts::class)]
final class GraphObservationTest extends TestCase
{
    #[Test]
    public function itRequiresAnExactClassSiteForSelfInheritanceEvenWithAnIdenticallyNamedClass(): void
    {
        $owner = self::fact('A');
        $edges = [self::edge($owner, 'a', DependencyType::Extends)];
        $declarations = [$owner];
        foreach ([['a.php', 1], ['b.php', 0]] as [$file, $ordinal]) {
            $path = DeclarationPath::of(SymbolPath::fromClassFqn('A'), RelativePath::fromString($file), DeclarationOrdinal::fromRank($ordinal));
            $other = ClassLikeDeclaration::of($path, ClassType::Interface_, false, false);
            $declarations[] = $other;
            $edges[] = self::edge($other, 'a', DependencyType::Extends);
        }
        $input = (new DependencyGraphBuilder(self::resolver()))->buildObserved($edges, $declarations)->input;
        self::assertNotNull($input);
        $graph = GraphObservation::capture($input, self::resolver(), 100000, 1000000);
        self::assertNotNull($graph);
        $facts = $graph->facts();
        self::assertCount(1, $facts->getDeclarationDependencies());
        self::assertSame($owner->declaration, $facts->getDeclarationDependencies()[0]->source);
    }

    #[Test]
    #[TestWith([1])]
    #[TestWith([2])]
    #[TestWith([3])]
    public function itChecksEachGrowingOccurrenceListDuringProjectionAndFiltering(int $list): void
    {
        $owner = self::fact('A');
        $edges = array_fill(0, 100, self::edge($owner, 'B', DependencyType::Implements));
        $input = (new DependencyGraphBuilder(self::resolver()))->buildObserved($edges, [$owner])->input;
        self::assertNotNull($input);
        $graph = GraphObservation::capture($input, self::resolver(), 100000, 1000000);
        self::assertNotNull($graph);
        $failure = new RuntimeException();
        $seen = 0;
        try {
            $graph->facts(static function (int $bytes) use ($failure, &$seen, $list): void {
                // Each of the canonical, ordinary and declaration lists grows past 64 entries.
                if ($bytes >= 2048 && ++$seen === $list) {
                    throw $failure;
                }
            });
            self::fail('Unchecked occurrence list.');
        } catch (RuntimeException $error) {
            self::assertSame($failure, $error);
        }
    }

    #[Test]
    #[TestWith(['physical'])]
    #[TestWith(['logical'])]
    public function itChecksThePhysicalSelfInheritanceIndexAndTheLogicalInventorySeparately(string $index): void
    {
        $declarations = [];
        for ($i = 0; $i < 100; ++$i) {
            $name = $index === 'physical' ? 'A' : "A{$i}";
            $path = DeclarationPath::of(SymbolPath::fromClassFqn($name), RelativePath::fromString('a.php'), DeclarationOrdinal::fromRank($i));
            $declarations[] = ClassLikeDeclaration::of($path, ClassType::Class_, false, false);
        }
        $edges = $index === 'physical' ? [self::edge($declarations[99], 'a', DependencyType::Extends)] : [];
        $input = (new DependencyGraphBuilder(self::resolver()))->buildObserved($edges, $declarations)->input;
        self::assertNotNull($input);
        $graph = GraphObservation::capture($input, self::resolver(), 100000, 1000000);
        self::assertNotNull($graph);
        $failure = new RuntimeException();
        try {
            $graph->facts(static function (int $bytes) use ($failure): void {
                // Only the growing hash index exceeds the packed declaration list.
                if ($bytes >= 4096) {
                    throw $failure;
                }
            });
            self::fail('Unchecked declaration index.');
        } catch (RuntimeException $error) {
            self::assertSame($failure, $error);
        }
    }

    #[Test]
    public function itReplaysEveryProjectionAfterDroppingTheGraphAndBothReaders(): void
    {
        $live = self::resolver();
        $closed = self::resolver();
        $builder = new DependencyGraphBuilder($live);
        self::assertTrue($builder->usesSpelling($live));
        self::assertFalse($builder->usesSpelling($closed));
        $owner = self::fact('App\Sub\A');
        $repeat = self::edge($owner, 'Vendor\b');
        $edges = [
            self::edge($owner, 'Vendor\B', DependencyType::Docblock),
            $repeat,
            self::edge($owner, 'vendor\B'),
            self::edge($owner, 'vendor\b'),
            $repeat,
            self::edge($owner, 'app\sub\a', DependencyType::Extends),
            self::edge($owner, 'app\sub\a'),
            self::edge($owner, 'countable', DependencyType::Implements),
            self::edge($owner, 'RuntimeException', DependencyType::Extends),
            self::edge($owner, 'Docs\Only', DependencyType::Docblock),
        ];
        $build = $builder->buildObserved($edges, [$owner, self::fact('Exception')]);
        self::assertNotNull($build->input);
        $observation = GraphObservation::capture($build->input, $closed, \PHP_INT_MAX, \PHP_INT_MAX);
        self::assertNotNull($observation);
        self::assertSame($edges, $observation->input->dependencies);
        self::assertSame([
            ['Vendor\b', null], ['vendor\B', 'Vendor\B'], ['countable', null],
            ['RuntimeException', null], ['Docs\Only', null],
        ], $observation->input->lookups);
        self::assertSame([
            'app\sub\a' => 'declared', 'exception' => 'declared', 'vendor\b' => 'external',
            'countable' => 'external', 'runtimeexception' => 'external', 'docs\only' => 'unresolved',
        ], $observation->statusByFold);
        $graph = $observation->graph();
        self::assertOrderedFacts($observation);
        self::assertEquals($build->graph, $graph);
        self::assertNotSame($build->graph, $graph);
        self::assertEquals($build->graph->getDeclarationDependencies(), $graph->getDeclarationDependencies());
        self::assertEquals($build->graph->getOrdinaryNamespaces(), $graph->getOrdinaryNamespaces());
        self::assertSame(1, $graph->getNamespaceCe(SymbolPath::forNamespace('App')));
        self::assertCount(4, $graph->getClassDependencies($owner->declaration->logical));
        $references = array_map(WeakReference::create(...), [$live, $closed, $build->graph, $graph]);
        unset($builder, $build, $live, $closed, $graph);
        foreach ($references as $reference) {
            self::assertNull($reference->get());
        }
        $first = $observation->graph();
        $second = $observation->graph();
        self::assertNotSame($first, $second);
        self::assertEquals($first, $second);
    }

    #[Test]
    public function itRefusesChangedAnswersEvenWhenTheFallbackAndTheWinnerAreIdentical(): void
    {
        $fact = self::fact('A');
        $input = (new DependencyGraphBuilder(self::resolver()))->buildObserved([
            self::edge($fact, 'Vendor\B'), self::edge($fact, 'X'),
        ], [$fact])->input;
        self::assertNotNull($input);
        $miss = new UnplacedExternalClassSpelling();
        self::assertNull(GraphObservation::capture($input, $miss, 1000, 10000));
        $map = $input->canonicalByFold;
        $wrong = $map;
        $wrong['x'] = 'x';
        foreach ([
            [$wrong, $input->lookups],
            [$map, array_reverse($input->lookups)],
            [$map, [['Vendor\B', 'Vendor\B']]],
            [$map, [...$input->lookups, ['X', null]]],
            [$map, [['vendor\B', 'Vendor\B'], ['X', null]]],
            [$map, [['Vendor\B', null], ['X', null]]],
            [$map, [['Vendor\B', 'Other'], ['X', null]]],
        ] as [$canonical, $lookups]) {
            $changed = new GraphInputEvidence($input->dependencies, [$fact], $canonical, $lookups);
            self::assertNull(GraphObservation::capture($changed, self::resolver(), 1000, 10000));
        }
        self::assertNotNull(GraphObservation::capture($input, self::resolver(), 1000, 10000));
    }

    #[Test]
    public function itReservesBothInventoriesAndRepeatedParentScopesBeforeLookup(): void
    {
        $fact = self::fact('App\A');
        $miss = new UnplacedExternalClassSpelling();
        $builder = new DependencyGraphBuilder($miss);
        $deep = str_repeat('N\\', 100) . 'B';
        $shallow = str_repeat('N', 200) . 'B';
        $closed = $this->createMock(ExternalClassSpellingInterface::class);
        $closed->expects(self::never())->method('declaredSpelling');
        foreach ([$deep, $shallow] as $name) {
            $edge = self::edge($fact, $name, DependencyType::Docblock);
            $input = $builder->buildObserved([$edge], [$fact])->input;
            self::assertNotNull($input);
            if ($name === $deep) {
                self::assertNull(GraphObservation::capture($input, $closed, 1000, \PHP_INT_MAX));
                self::assertNull(GraphObservation::capture($input, $closed, \PHP_INT_MAX, 20000));
            } else {
                self::assertNotNull(GraphObservation::capture($input, $miss, 1000, 20000));
            }
            $repeated = $builder->buildObserved(array_fill(0, 20, $edge), [$fact])->input;
            self::assertNotNull($repeated);
            self::assertNull(GraphObservation::capture($repeated, $closed, 1000, \PHP_INT_MAX));
            self::assertNull(GraphObservation::capture($repeated, $closed, \PHP_INT_MAX, 20000));
        }
    }

    #[Test]
    public function itChargesParentScopesPerNativeOccurrenceEvenWithOneSpellingQuestion(): void
    {
        $fact = self::fact('App\A');
        $miss = new UnplacedExternalClassSpelling();
        $builder = new DependencyGraphBuilder($miss);
        $deep = self::edge($fact, str_repeat('N\\', 100) . 'B');
        $shallow = self::edge($fact, str_repeat('N', 200) . 'B');
        $single = $builder->buildObserved([$deep], [$fact])->input;
        $flat = $builder->buildObserved(array_fill(0, 64, $shallow), [$fact])->input;
        $many = $builder->buildObserved(array_fill(0, 64, $deep), [$fact]);
        self::assertNotNull($single);
        self::assertNotNull($flat);
        self::assertNotNull($many->input);
        self::assertCount(1, $single->lookups);
        self::assertSame($single->lookups, $many->input->lookups);
        self::assertNotNull(GraphObservation::capture($single, $miss, 10000, 1000000));
        self::assertNotNull(GraphObservation::capture($flat, $miss, 10000, 1000000));

        $closed = $this->createMock(ExternalClassSpellingInterface::class);
        $closed->expects(self::never())->method('declaredSpelling');
        self::assertNull(GraphObservation::capture($many->input, $closed, 10000, \PHP_INT_MAX));
        self::assertNull(GraphObservation::capture($many->input, $closed, \PHP_INT_MAX, 1000000));
        $accepted = GraphObservation::capture($many->input, $miss, 120000, 20000000);
        self::assertNotNull($accepted);
        self::assertCount(64, $accepted->graph()->getAllDependencies());
        self::assertEquals($many->graph, $accepted->graph());
    }

    #[Test]
    public function itReservesEscapedDeclarationKeysAndTheOtherEndOfEveryCrossing(): void
    {
        $symbol = SymbolPath::fromClassFqn(str_repeat('App\\', 64) . 'A');
        $path = DeclarationPath::of($symbol, RelativePath::fromString(str_repeat('%#', 1000) . '.php'), DeclarationOrdinal::fromRank(0));
        $fact = ClassLikeDeclaration::of($path, ClassType::Class_, false, false);
        $miss = new UnplacedExternalClassSpelling();
        $builder = new DependencyGraphBuilder($miss);
        $input = $builder->buildObserved([], [$fact])->input;
        self::assertNotNull($input);
        self::assertNull(GraphObservation::capture($input, $miss, \PHP_INT_MAX, 215000));
        self::assertNotNull(GraphObservation::capture($input, $miss, \PHP_INT_MAX, 230000));
        $edge = self::edge($fact, str_repeat("\xFF", 2000));
        $crossing = $builder->buildObserved([$edge], [$fact])->input;
        self::assertNotNull($crossing);
        self::assertNull(GraphObservation::capture($crossing, $miss, \PHP_INT_MAX, 600000));
        self::assertNotNull(GraphObservation::capture($crossing, $miss, \PHP_INT_MAX, 1000000));
    }

    #[Test]
    #[TestWith(['b.php', 42])]
    #[TestWith([null, 42])]
    #[TestWith(['a.php', null])]
    #[TestWith(['a.php', 0])]
    #[TestWith(['a.php', -1])]
    public function itRefusesAnInvalidSiteAfterAValidRosterRead(?string $file, ?int $line): void
    {
        $fact = self::fact('A');
        $site = $this->createMock(DependencyLocationInterface::class);
        $site->expects(self::exactly(2))->method('file')->willReturn(
            $fact->declaration->file,
            $file === null ? null : RelativePath::fromString($file),
        );
        $site->expects(self::exactly(2))->method('line')->willReturn(42, $line);
        $edge = Dependency::ofKind($fact->declaration, new LogicalClassPath(SymbolPath::fromClassFqn('X')), DependencyType::New_, $site);
        $input = new GraphInputEvidence([$edge], [$fact], ['a' => 'A', 'x' => 'X'], [['X', null]]);

        // Model the earlier roster check without depending on Run's private validator.
        self::assertSame($edge->source->file, $edge->location->file());
        self::assertSame(42, $edge->location->line());
        self::assertNull(GraphObservation::capture($input, self::resolver(), 1000, 10000));
    }

    #[Test]
    public function itChecksTheFileEvenWhenTheLocationIsAlreadyImmutable(): void
    {
        $fact = self::fact('A');
        $site = new DependencyLocation(RelativePath::fromString('b.php'), 42);
        $edge = Dependency::ofKind($fact->declaration, new LogicalClassPath(SymbolPath::fromClassFqn('X')), DependencyType::New_, $site);
        $input = new GraphInputEvidence([$edge], [$fact], ['a' => 'A', 'x' => 'X'], [['X', null]]);

        self::assertNull(GraphObservation::capture($input, self::resolver(), 1000, 10000));
    }

    #[Test]
    public function itFreezesTheValidatedCoordinatesOnceForEveryDependencyType(): void
    {
        $fact = self::fact('A');
        $source = $fact->declaration;
        $target = new LogicalClassPath(SymbolPath::fromClassFqn('X'));
        foreach (DependencyType::cases() as $type) {
            $site = $this->createMock(DependencyLocationInterface::class);
            $site->expects(self::exactly(2))->method('file')->willReturn($source->file, RelativePath::fromString('a.php'));
            $site->expects(self::exactly(2))->method('line')->willReturn(3, 42);
            $edge = match ($type) {
                DependencyType::Attribute => Dependency::ofAttribute($source, $target, $site, AttributeSite::NestedClass, true),
                DependencyType::TypeHint, DependencyType::PropertyType, DependencyType::ConstantType =>
                    Dependency::ofType($source, $target, $type, $site, TypeShape::Dnf, isSignature: true),
                DependencyType::Extends => Dependency::ofClassLike($source, $target, $type, $site, false, true),
                DependencyType::Implements, DependencyType::TraitUse => Dependency::ofClassLike($source, $target, $type, $site, true, false),
                default => Dependency::ofKind($source, $target, $type, $site),
            };
            $input = new GraphInputEvidence([$edge], [$fact], ['a' => 'A', 'x' => 'X'], [['X', null]]);
            self::assertSame($source->file, $site->file());
            self::assertSame(3, $site->line());
            $observation = GraphObservation::capture($input, self::resolver(), 1000, 10000);
            self::assertNotNull($observation, $type->value);
            $copy = $observation->input->dependencies[0];
            self::assertNotSame($site, $copy->location);
            self::assertSame('a.php', $copy->location->file()?->value());
            self::assertSame(42, $copy->location->line());
            self::assertSame($source, $copy->source);
            self::assertSame($edge->sourceLogical(), $copy->sourceLogical());
            self::assertSame($target, $copy->target);
            self::assertSame($type, $copy->type);
            self::assertSame($edge->shape, $copy->shape);
            self::assertSame($edge->attributeSite, $copy->attributeSite);
            self::assertSame($edge->describesNestedAnonymousClass, $copy->describesNestedAnonymousClass);
            self::assertSame($edge->interfaceExtends, $copy->interfaceExtends);
            self::assertSame($edge->isSignature(), $copy->isSignature());
            self::assertSame($copy, $observation->graph()->getAllDependencies()[0]);
        }
    }

    #[Test]
    public function itFreezesForeignLocationsAndReferencedAnswers(): void
    {
        $fact = self::fact('A');
        $site = new Location($fact->declaration->file, 42);
        $edge = Dependency::ofKind($fact->declaration, new LogicalClassPath(SymbolPath::fromClassFqn('X')), DependencyType::New_, $site);
        $answer = null;
        $input = new GraphInputEvidence([$edge], [$fact], ['a' => 'A', 'x' => 'X'], [['X', &$answer]]);
        $observation = GraphObservation::capture($input, self::resolver(), 1000, 10000);
        self::assertNotNull($observation);
        $answer = 'x';
        self::assertSame([['X', null]], $observation->input->lookups);
        $location = $observation->graph()->getAllDependencies()[0]->location;
        self::assertNotSame($site, $location);
        self::assertSame($site->toString(), $location->toString());
    }

    #[Test]
    public function itProjectsDeclarationOnlyEdgesNestedHeadersAndCyclesInEncounterOrder(): void
    {
        $first = self::fact('App\A');
        $second = self::fact('app\a');
        $other = self::fact('App\B');
        $nested = Dependency::ofClassLike(
            $second->declaration,
            new LogicalClassPath(SymbolPath::fromClassFqn('App\Base')),
            DependencyType::Extends,
            new DependencyLocation($second->declaration->file, 8),
            true,
            false,
        );
        $builder = new DependencyGraphBuilder(self::resolver());
        foreach ([
            [],
            [self::edge($first, 'Countable', DependencyType::Implements)],
            [$nested, self::edge($other, 'app\a'), self::edge($second, 'App\B')],
        ] as $edges) {
            $input = $builder->buildObserved($edges, [$second, $other, $first, self::fact('Isolate')])->input;
            self::assertNotNull($input);
            $observation = GraphObservation::capture($input, self::resolver(), 10000, 100000);
            self::assertNotNull($observation);
            self::assertOrderedFacts($observation);
        }
    }

    private static function assertOrderedFacts(GraphObservation $observation): void
    {
        $full = $observation->graph();
        $facts = $observation->facts();
        self::assertEquals($full->getClassLikeDeclarations(), $facts->getClassLikeDeclarations());
        self::assertEquals($full->getDeclarationDependencies(), $facts->getDeclarationDependencies());
        self::assertEquals($full->getOrdinaryClasses(), $facts->getOrdinaryClasses());
        self::assertEquals($full->getAllDependencies(), $facts->getAllDependencies());
    }

    private static function resolver(): ExternalClassSpellingInterface
    {
        return new class implements ExternalClassSpellingInterface {
            public function declaredSpelling(string $className): ?string
            {
                return \in_array($className, ['Vendor\B', 'vendor\B'], true) ? 'Vendor\B' : null;
            }
        };
    }

    private static function fact(string $name): ClassLikeDeclaration
    {
        $path = DeclarationPath::of(SymbolPath::fromClassFqn($name), RelativePath::fromString('a.php'), DeclarationOrdinal::fromRank(0));

        return ClassLikeDeclaration::of($path, ClassType::Class_, false, false);
    }

    private static function edge(ClassLikeDeclaration $fact, string $target, DependencyType $type = DependencyType::New_): Dependency
    {
        return Dependency::ofKind(
            $fact->declaration,
            new LogicalClassPath(SymbolPath::fromClassFqn($target)),
            $type,
            new DependencyLocation($fact->declaration->file, 3),
        );
    }
}
