<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Evidence\Coupling\Unit\Rfc;

use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\Coupling\Rfc\RfcCollector;
use Qualimetrix\Analysis\Evidence\Coupling\Rfc\RfcCompositionRows;
use Qualimetrix\Analysis\Evidence\Coupling\Rfc\RfcGlobalCollector;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\TraitComposition\TraitCompositionOwner;
use Qualimetrix\Analysis\Evidence\Measurement\Repository\InMemoryMetricRepository;
use Qualimetrix\Core\Symbol\MetricSubject;
use Qualimetrix\Core\Symbol\TraitComposition\Contract\TraitCompositionFailure;
use Qualimetrix\Tests\Analysis\Evidence\Coupling\Support\Rfc\RfcMeasurement;

#[CoversClass(RfcCollector::class)]
#[CoversClass(RfcCompositionRows::class)]
#[CoversClass(RfcGlobalCollector::class)]
final class RfcCompositionTest extends TestCase
{
    #[Test]
    public function itProjectsOnlyDirectCompositionEvidence(): void
    {
        $source = new RfcCollector();
        $check = new RfcGlobalCollector();
        self::assertSame(TraitCompositionOwner::Rfc, $source->owner());
        self::assertSame($source->owner(), $check->owner());
        self::assertNotSame($source->getVisitor(), $source->forComposition()->getVisitor());
        self::assertNotSame($source->forComposition()->getVisitor(), $source->forComposition()->getVisitor());
        [$graph, $repository] = RfcMeasurement::composition([
            'T.php' => '<?php trait T { public string $p { get => call(); } private function M() { work(); } }',
            'C.php' => '<?php interface I { function f(); } class C { function f() {} } enum E { use T; function f() {} }',
        ]);
        self::assertSame([], iterator_to_array($repository->allCallables()));
        $check->prepareCompositionCheck($graph, $repository)();
        $tags = [];
        foreach (RfcMeasurement::byName($repository) as $name => $bag) {
            self::assertSame([], $bag->all());
            $tags[$name] = array_column($bag->entries(RfcCollector::FACTS), 'tag');
        }
        self::assertSame([
            'T' => ['composition', 'method'],
            'I' => ['composition'],
            'C' => ['composition'],
            'E' => ['composition', 'trait', 'method'],
        ], $tags);
    }

    #[Test]
    #[DataProvider('cases')]
    public function itMatchesFullCompositionWithoutCallableEvidence(string $code, ?string $message): void
    {
        $files = ['Input.php' => '<?php ' . $code];
        [$graph, $repository] = RfcMeasurement::composition($files);
        $operation = (new RfcGlobalCollector())->prepareCompositionCheck($graph, $repository);
        foreach ([$operation, static fn() => RfcMeasurement::measure($files)] as $run) {
            try {
                $run();
                self::assertNull($message);
            } catch (TraitCompositionFailure $failure) {
                self::assertSame('E', $failure->declaration?->logical->toString());
                self::assertSame($message, $failure->getMessage());
            }
        }
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function cases(): iterable
    {
        $traits = 'trait A { function m() {} } trait B { function M() {} } ';
        $override = 'enum E { use A, B; function M() {} }';
        yield 'nestedAnon' => [$traits . 'new class { function f() { ' . $override . ' } };', 'Conflicting trait methods for m'];
        yield 'nestedNamed' => [$traits . 'class Outer { function f() { ' . $override . ' } }', null];
        yield 'sibling override' => [$traits . 'new class {}; ' . $override, null];
        yield 'class and trait' => ['trait T {} if (false) { class t {} } enum E { use T { x as y; } }', null];
        yield 'duplicate traits' => ['trait T {} if (false) { trait T {} } enum E { use T { x as y; } }', null];
        yield 'qualified alias' => [$traits . 'enum E { use A, B { A::m insteadof B; B::m as private n; } }', null];
        yield 'ambiguous alias' => [$traits . 'enum E { use A, B { A::m insteadof B; m as n; } }', 'Ambiguous trait alias for method m'];
        yield 'unknown alias' => ['trait T {} trait E { use T { x as y; } }', 'Unknown trait alias method x'];
        yield 'incomplete read' => ['trait T { use Missing; } enum E { use T { x as y; } }', null];
        yield 'first consumer' => ['class Caller { function f() { Later::ping(); } } trait T {} enum E { use T { x as y; } } enum Later { use T { z as y; } }', 'Unknown trait alias method x'];
    }

    #[Test]
    #[DataProvider('corruptions')]
    public function itRefusesDamagedEvidenceBeforeAnEarlierSourceFailure(string $damage): void
    {
        [$graph, $repository] = RfcMeasurement::composition([
            'A.php' => '<?php trait Bad { use Missing { Z::m as n; } }',
            'B.php' => '<?php trait T { use X { m as n; } function m() {} }',
        ]);
        $broken = new InMemoryMetricRepository();
        foreach ($graph->getClassLikeDeclarations() as $fact) {
            $subject = MetricSubject::declaration($fact->declaration);
            $bag = $repository->getSubject($subject);
            if ($fact->declaration->logical->toString() === 'T') {
                $rows = $bag->entries(RfcCollector::FACTS);
                match ($damage) {
                    'missing' => $rows = [],
                    'truncated' => array_pop($rows),
                    'duplicate' => $rows[1] = $rows[0],
                    'ordinal' => $rows[0]['key'] .= '#2',
                    'kind' => $rows[0]['kind'] = 'Stmt_Class',
                    'tag' => $rows[1]['tag'] = 'unknown',
                    'group' => $rows[2]['group'] = -1,
                    'alias' => $rows[2]['alias'] = true,
                    'method' => $rows[3]['abstract'] = 1,
                    default => self::fail("Unknown damage case: {$damage}"),
                };
                $bag = new MetricBag();
                foreach ($rows as $row) {
                    $bag = $bag->withEntry(RfcCollector::FACTS, $row);
                }
            }
            $broken->addSubject($subject, $bag, $fact->declaration->file, 1);
        }
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('RFC');
        (new RfcGlobalCollector())->prepareCompositionCheck($graph, $broken);
    }

    /** @return iterable<string, array{string}> */
    public static function corruptions(): iterable
    {
        foreach (['missing', 'truncated', 'duplicate', 'ordinal', 'kind', 'tag', 'group', 'alias', 'method'] as $damage) {
            yield $damage => [$damage];
        }
    }
}
