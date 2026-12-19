<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Evidence\Cohesion\Unit;

use Closure;
use LogicException;
use PhpParser\NodeTraverser;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\Cohesion\CohesionCompositionCollector;
use Qualimetrix\Analysis\Evidence\Cohesion\CohesionFactWire;
use Qualimetrix\Analysis\Evidence\Cohesion\LcomCollector;
use Qualimetrix\Analysis\Evidence\Cohesion\LcomVisitor;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\ClassWithMetrics;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\DeclarationRegistrarFactory;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\TraitComposition\TraitCompositionOwner;
use Qualimetrix\Analysis\Evidence\Measurement\Repository\InMemoryMetricRepository;
use Qualimetrix\Core\Ast\NameResolution;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\ClassType;
use Qualimetrix\Core\Symbol\TraitComposition\Contract\TraitCompositionFailure;

#[CoversClass(LcomCollector::class)]
#[CoversClass(LcomVisitor::class)]
#[CoversClass(CohesionCompositionCollector::class)]
#[CoversClass(CohesionFactWire::class)]
final class CompositionProjectionTest extends TestCase
{
    #[Test]
    public function itKeepsOnlyHeadersAndCompositionInputs(): void
    {
        $source = new LcomCollector();
        $projection = $source->forComposition();
        self::assertSame(TraitCompositionOwner::Cohesion, $source->owner());
        self::assertSame($source->owner(), (new CohesionCompositionCollector())->owner());
        self::assertNotSame($projection->getVisitor(), $source->forComposition()->getVisitor());
        $classes = self::project('interface I {} enum E {} class A { function m() {} }
            trait T { function f() { $this->g($this->x); } }
            class B { function __construct(private int $x) {} use T; }', $projection);
        self::assertCount(3, $classes);
        self::assertSame(
            [['declaration'], ['declaration', 'declaredMethod'], ['declaration', 'declaredMethod', 'trait']],
            array_map(static fn(ClassWithMetrics $class): array => array_column($class->metrics->entries(LcomCollector::FACTS), 'tag'), $classes),
        );
        $projection->reset();
        self::assertSame([], self::project('function f() {}', $projection));
    }

    #[Test]
    #[DataProvider('refusals')]
    public function itBindsSourceFailuresOnlyWhenInvoked(string $source, string $message): void
    {
        $check = self::prepare(self::project($source));
        try {
            $check();
            self::fail('Expected composition failure');
        } catch (TraitCompositionFailure $failure) {
            self::assertSame('C', $failure->declaration?->logical->toString());
            self::assertStringContainsString($message, $failure->getMessage());
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function refusals(): iterable
    {
        yield 'nested enum' => ['class C { function f() { enum E { use Missing { Z::m as n; } } } }', 'unused trait'];
        yield 'class does not obscure trait' => ['trait T {} if (false) { class T {} } class C { use T { x as y; } }', 'Unknown trait alias'];
        yield 'conflict' => ['trait A { function m() {} } trait B { function M() {} } class C { use A,B; }', 'Conflicting'];
        yield 'alias' => ['trait A { function m() {} } class C { use a { A::m as m; } }', 'Conflicting'];
        yield 'nested use' => ['trait A {} trait B { use A { A::x as y; } } class C { use B; }', 'Unknown trait method'];
    }

    #[Test]
    #[DataProvider('accepted')]
    public function itAcceptsValidOrUnreadUses(string $source): void
    {
        self::prepare(self::project($source))();
        $this->addToAssertionCount(1);
    }

    /** @return iterable<string, array{string}> */
    public static function accepted(): iterable
    {
        yield 'empty' => [''];
        yield 'no consumer' => ['trait T { use Missing { Z::m as n; } } class C {}'];
        yield 'duplicate trait' => ['trait T {} if (false) { trait T {} } class C { use T { x as y; } }'];
        yield 'anonymous' => ['class C { function f() { new class { use Missing { Z::m as n; } }; } }'];
        yield 'override' => ['trait A { function m() {} } trait B { function m() {} } class C { function M() {} use A,B; }'];
        yield 'adaptations' => ['namespace N; trait A { function m() {} } trait B { function m() {} }
            class C { use A,B { A::m insteadof B; B::m as private n; } }'];
    }

    #[Test]
    #[DataProvider('corruption')]
    public function itValidatesLaterPayloadsBeforeAnySourceRefusal(int $index, string $field, string|int $value): void
    {
        $classes = self::project('class C { use Missing { Z::m as n; } } class D { use T { x as y; } function f() {} }');
        $last = $classes[1];
        $rows = $last->metrics->entries(LcomCollector::FACTS);
        $rows[$index][$field] = $value;
        $bag = new MetricBag();
        foreach ($rows as $row) {
            $bag = $bag->withEntry(LcomCollector::FACTS, $row);
        }
        $corrupt = new ClassWithMetrics($last->declarationPath, $last->startFilePos, $last->line, $bag);
        $this->expectException(LogicException::class);
        self::prepare([$classes[0], $corrupt]);
    }

    /** @return iterable<string, array{int, string, string|int}> */
    public static function corruption(): iterable
    {
        yield 'identity' => [0, 'key', 'wrong#2'];
        yield 'kind' => [0, 'kind', 'enum'];
        yield 'truncated' => [0, 'rowCount', 5];
        yield 'duplicate header' => [1, 'tag', 'declaration'];
        yield 'unknown' => [1, 'tag', 'other'];
        yield 'abstract' => [1, 'abstract', 0];
        yield 'group' => [2, 'group', 1];
        yield 'alias' => [3, 'method', 1];
    }

    #[Test]
    public function itRequiresEvenAnEmptyClassHeader(): void
    {
        [$class] = self::project('class C {}');
        $this->expectException(LogicException::class);
        self::prepare([new ClassWithMetrics($class->declarationPath, $class->startFilePos, $class->line, new MetricBag())]);
    }

    /** @return list<ClassWithMetrics> */
    private static function project(string $source, ?LcomCollector $projection = null): array
    {
        $projection ??= (new LcomCollector())->forComposition();
        $ast = (new ParserFactory())->createForNewestSupportedVersion()->parse('<?php ' . $source) ?? [];
        NameResolution::resolve($ast);
        $registrar = (new DeclarationRegistrarFactory())->createForFile();
        $projection->useDeclarationIndex($registrar->index());
        (new NodeTraverser($registrar, $projection->getVisitor()))->traverse($ast);

        return $projection->getClassesWithMetrics(RelativePath::fromString('src/Test.php'));
    }

    /**
     * @param list<ClassWithMetrics> $classes
     *
     * @return Closure(): void
     */
    private static function prepare(array $classes): Closure
    {
        $repository = new InMemoryMetricRepository();
        $declarations = [];
        foreach ($classes as $class) {
            $bag = unserialize(serialize($class->metrics));
            self::assertInstanceOf(MetricBag::class, $bag);
            $repository->addSubject($class->subject, $bag, $class->declarationPath->file, $class->line);
            $kind = ($bag->entries(LcomCollector::FACTS)[0]['kind'] ?? '') === 'trait' ? ClassType::Trait_ : ClassType::Class_;
            $declarations[] = ClassLikeDeclaration::of($class->declarationPath, $kind, false, false);
        }
        $graph = self::createStub(DependencyGraphInterface::class);
        $graph->method('getClassLikeDeclarations')->willReturn($declarations);

        return (new CohesionCompositionCollector())->prepareCompositionCheck($graph, $repository);
    }
}
