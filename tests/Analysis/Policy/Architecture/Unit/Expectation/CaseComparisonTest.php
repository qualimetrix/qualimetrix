<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Architecture\Unit\Expectation;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Location;
use Qualimetrix\Analysis\Finding\Contract\OccurrenceKey;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\ExpectationCase;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\HypotheticalProject;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\LayerAnswer;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\Mismatch;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\Objection;
use Qualimetrix\Analysis\Policy\Architecture\Expectation\CaseComparison;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\MetricSubject;
use Qualimetrix\Core\Symbol\SymbolPath;

#[CoversClass(CaseComparison::class)]
#[CoversClass(Objection::class)]
#[CoversClass(LayerAnswer::class)]
final class CaseComparisonTest extends TestCase
{
    private const string VIOLATION = 'architecture.layer-violation';
    private const string INTERNAL = 'architecture.internal-access';
    private const string REACH = 'architecture.forbidden-reach';
    private const string UNASSIGNED = 'architecture.unassigned-class';

    /**
     * @param list<string> $classes
     * @param array<string, string> $expected
     * @param list<array{0: string, 1: string, 2: list<int>, 3?: string}> $objections view, rule, links, why harmless
     * @param array<string, list<string|LayerAnswer|null>> $layers view => answer per class
     * @param list<array{?string, string}> $mismatches view and actual answer
     */
    #[Test]
    #[DataProvider('cases')]
    public function itComparesTheExactAnswer(array $classes, array $expected, array $objections, array $layers, array $mismatches): void
    {
        self::assertNotSame([], $classes);
        $answers = [];
        foreach ($layers as $view => $written) {
            foreach ($written as $index => $layer) {
                $answers[$view][$classes[$index]] = $layer instanceof LayerAnswer ? $layer : new LayerAnswer($layer, [$layer]);
            }
        }
        $kind = \count($classes) > 1 ? 'new' : null;
        $links = [];
        for ($i = 1; $i < \count($classes); ++$i) {
            $links[] = $classes[$i - 1] . ' -new-> ' . $classes[$i];
        }
        $steps = \count($classes) - 1;
        $case = new ExpectationCase(0, [], $classes, $kind, $expected, $steps === 0 ? [] : range(1, $steps), new HypotheticalProject([], [], $classes, [], links: [...$links, 'A -implements-> Fact'], asked: $steps));

        self::assertSame($mismatches, array_map(
            static fn(Mismatch $mismatch): array => [$mismatch->view, $mismatch->actual],
            (new CaseComparison($case, array_map(self::objection(...), $objections), $answers))->mismatches(),
        ));
    }

    /** @return iterable<string, array{list<string>, array<string, string>, list<array{0: string, 1: string, 2: list<int>, 3?: string}>, array<string, list<string|LayerAnswer|null>>, list<array{?string, string}>}> */
    public static function cases(): iterable
    {
        $pair = ['A', 'B'];
        $route = ['A', 'B', 'C'];
        $both = ['v' => ['a', 'b'], 'w' => ['x', 'y']];
        $open = new LayerAnswer('b', ['ent', 'b'], ['ent'], ['B']);
        $provisional = new LayerAnswer('b', ['b', null]);
        $silenced = new LayerAnswer('b', ['b'], ['ent']);
        $green = 'as warning, which "fail_on" lets pass';

        yield 'allowed everywhere' => [$pair, [], [], $both, []];
        yield 'refused where nothing was expected' => [$pair, [], [['w', self::VIOLATION, [1]]], $both, [['w', self::VIOLATION]]];
        yield 'refused as expected' => [$pair, ['v' => self::VIOLATION], [['v', self::VIOLATION, [1]]], $both, []];
        yield 'expected refusal is gone' => [$pair, ['v' => self::VIOLATION], [], $both, [['v', 'allowed']]];
        yield 'another rule refuses' => [$pair, ['v' => self::VIOLATION], [['v', self::INTERNAL, [1]]], $both, [['v', self::INTERNAL]]];
        yield 'another view refuses too' => [$pair, ['v' => self::VIOLATION], [['v', self::VIOLATION, [1]], ['w', self::VIOLATION, [1]]], $both, [['w', self::VIOLATION]]];
        yield 'harmless objection is no refusal' => [$pair, ['v' => self::VIOLATION], [['v', self::VIOLATION, [1], $green]], $both, [['v', self::VIOLATION . ' ' . $green]]];
        yield 'the words of a report are no answer' => [$pair, ['v' => self::VIOLATION . ' ' . $green], [['v', self::VIOLATION, [1], $green]], $both, [['v', self::VIOLATION . ' ' . $green]]];
        yield 'harmless objection is no permission' => [$pair, ['v' => 'allowed'], [['v', self::VIOLATION, [1], $green]], $both, [['v', self::VIOLATION . ' ' . $green]]];
        yield 'harmless objection in an unnamed view' => [$pair, [], [['w', self::VIOLATION, [1], $green]], $both, [['w', self::VIOLATION . ' ' . $green]]];
        yield 'one view without a layer is silent' => [$pair, [], [], ['v' => ['a', null], 'w' => ['x', 'y']], []];
        yield 'named permission needs both layers' => [$pair, ['v' => 'allowed'], [], ['v' => ['a', null], 'w' => ['x', 'y']], [['v', 'unassigned']]];
        yield 'a class no view knows' => [$pair, [], [], ['v' => ['a', null], 'w' => ['x', null]], [[null, 'unassigned']]];
        yield 'expected lack of a layer' => [$pair, ['v' => 'unassigned'], [], ['v' => ['a', null]], []];
        yield 'an objection to a stated fact does not answer the question' => [$pair, ['v' => self::VIOLATION], [['v', self::VIOLATION, [2]]], $both, [['v', 'allowed'], ['v', self::VIOLATION]]];
        yield 'an open layer is no permission' => [$pair, [], [], ['v' => ['a', $open]], [['v', 'undecided']]];
        yield 'an open layer is no refusal' => [$pair, ['v' => self::VIOLATION], [['v', self::VIOLATION, [1]]], ['v' => ['a', $open]], [['v', 'undecided']]];
        yield 'an owner that may vanish is open' => [$pair, [], [], ['v' => ['a', $provisional]], [['v', 'undecided']]];
        yield 'a layer without an answer is open though it cannot own the class' => [$pair, [], [], ['v' => ['a', $silenced]], [['v', 'undecided']]];

        yield 'route allowed over a class without a layer' => [$route, [], [], ['v' => ['a', null, 'c']], []];
        yield 'forbidden route' => [$route, ['v' => self::REACH], [['v', self::REACH, [1, 2]]], ['v' => ['a', null, 'c']], []];
        yield 'forbidden route through a stated fact' => [$route, ['v' => self::REACH], [['v', self::REACH, [1, 3]]], ['v' => ['a', null, 'c']], [['v', 'allowed'], ['v', self::REACH]]];
        yield 'direct refusal of a step' => [$route, [], [['v', self::VIOLATION, [2]]], ['v' => ['a', 'b', 'c']], [['v', self::VIOLATION]]];
        yield 'open middle of a route' => [$route, [], [], ['v' => ['a', $open, 'c']], [['v', 'undecided']]];

        yield 'class in its layer' => [['A'], ['v' => 'a'], [], ['v' => ['a'], 'w' => ['x']], []];
        yield 'class in another layer' => [['A'], ['v' => 'b'], [], ['v' => ['a']], [['v', 'a']]];
        yield 'unassigned whatever the rule says' => [['A'], ['v' => 'unassigned'], [['v', self::UNASSIGNED, []]], ['v' => [null]], []];
        yield 'refused for want of a layer' => [['A'], ['v' => self::UNASSIGNED], [['v', self::UNASSIGNED, []]], ['v' => [null]], []];
        yield 'nobody minds the missing layer' => [['A'], ['v' => self::UNASSIGNED], [], ['v' => [null]], [['v', 'unassigned']]];
        yield 'refused in an unnamed view' => [['A'], ['v' => 'a'], [['w', self::UNASSIGNED, []]], ['v' => ['a'], 'w' => [null]], [['w', self::UNASSIGNED]]];
        yield 'only a witness lacks a layer' => [['A'], ['v' => 'a'], [['v', self::UNASSIGNED, []]], ['v' => ['a']], []];
    }

    /** @param array{0: string, 1: string, 2: list<int>, 3?: string} $written */
    private static function objection(array $written): Objection
    {
        $locations = array_map(static fn(int $line): Location => new Location(RelativePath::fromString('case.php'), $line), $written[2]);
        $path = SymbolPath::fromClassFqn('A');

        return Objection::of(new Finding(
            location: array_pop($locations) ?? Location::none(),
            subject: MetricSubject::aggregate(SymbolPath::forProject()),
            symbolPath: $path,
            ruleName: $written[1],
            code: $written[1],
            message: 'objects',
            severity: Severity::Error,
            relatedLocations: $locations,
            occurrenceKey: OccurrenceKey::semantic('test', ['view' => $written[0]]),
        ), $written[3] ?? null);
    }
}
