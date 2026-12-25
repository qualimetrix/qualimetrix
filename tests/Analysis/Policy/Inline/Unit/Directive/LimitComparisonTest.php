<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Inline\Unit\Directive;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Finding\Contract\Control\ControlScope;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Location;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\ThresholdBoundary;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Analysis\Finding\Contract\Threshold\LimitWatch;
use Qualimetrix\Analysis\Finding\Contract\Threshold\ThresholdOverride;
use Qualimetrix\Analysis\Policy\Inline\Directive\Audit\AuthoredDirectiveGroup;
use Qualimetrix\Analysis\Policy\Inline\Directive\Audit\LimitComparison;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\MetricSubject;
use Qualimetrix\Core\Symbol\SymbolPath;

#[CoversClass(LimitComparison::class)]
final class LimitComparisonTest extends TestCase
{
    private const string FILE = 'src/Sample.php';

    private const string RULE = 'coupling.cbo';

    /**
     * @param array{int|null, int|null} $with
     * @param array{int|null, int|null} $without
     * @param list<string> $looserAxes
     */
    #[Test]
    #[DataProvider('provideBoundaryChanges')]
    public function itComparesBoundaryByBoundaryInBothDirections(array $with, array $without, bool $tightens, bool $loosens, array $looserAxes): void
    {
        $subject = self::subject('render');
        $higher = LimitComparison::of(
            self::group([$subject]),
            self::watch([$subject], ThresholdBoundary::whereHigherIsWorse(...$with)),
            self::watch([$subject], ThresholdBoundary::whereHigherIsWorse(...$without)),
        );
        $mirror = static fn(?int $value): ?int => $value === null ? null : 100 - $value;
        $lower = LimitComparison::of(
            self::group([$subject]),
            self::watch([$subject], ThresholdBoundary::whereLowerIsWorse(...array_map($mirror, $with))),
            self::watch([$subject], ThresholdBoundary::whereLowerIsWorse(...array_map($mirror, $without))),
        );

        foreach ([$higher, $lower] as $comparison) {
            self::assertNotNull($comparison);
            self::assertSame([$tightens, $loosens], [$comparison->tightens, $comparison->loosens]);
            self::assertSame($looserAxes, $comparison->explain([])->looserAxes);
        }
    }

    /** @return iterable<string, array{array{int|null, int|null}, array{int|null, int|null}, bool, bool, list<string>}> */
    public static function provideBoundaryChanges(): iterable
    {
        $base = [10, 20];
        yield 'both stricter' => [[9, 9], $base, true, false, []];
        yield 'warning stricter, error equal' => [[9, 20], $base, true, false, []];
        yield 'warning equal, error stricter' => [[10, 15], $base, true, false, []];
        yield 'equal' => [$base, $base, false, false, []];
        yield 'both looser' => [[30, 30], $base, false, true, []];
        yield 'warning looser, error equal' => [[15, 20], $base, false, true, []];
        yield 'warning looser, error stricter' => [[15, 15], $base, true, true, ['warning']];
        yield 'warning stricter, error looser' => [[5, 30], $base, true, true, ['error']];
        yield 'a boundary only the directive gives' => [[10, 20], [10, null], true, false, []];
        yield 'a boundary the directive removes' => [[10, null], [10, 20], false, true, []];
    }

    #[Test]
    public function itReadsASubjectJudgedInOneRunOnly(): void
    {
        $subject = self::subject('render');
        $judged = self::watch([$subject], ThresholdBoundary::whereHigherIsWorse(10));
        $silent = new LimitWatch([self::RULE => [$subject]]);
        $group = self::group([$subject]);

        $added = LimitComparison::of($group, $judged, $silent);
        self::assertSame([true, false], [$added?->tightens, $added?->loosens]);
        $dropped = LimitComparison::of($group, $silent, $judged);
        self::assertSame([false, true], [$dropped?->tightens, $dropped?->loosens]);
        self::assertNull(LimitComparison::of($group, $silent, $silent));
    }

    /** Findings publish a rounded value: 49.96 prints 50 and has passed 50. */
    #[Test]
    public function itTrustsTheNamedBoundaryOverARoundedValue(): void
    {
        $subject = self::subject('render');
        $comparison = LimitComparison::of(
            self::group([$subject]),
            self::watch([$subject], ThresholdBoundary::whereLowerIsWorse(50, 50)),
            self::watch([$subject], ThresholdBoundary::whereLowerIsWorse(30, 50)),
        );
        self::assertNotNull($comparison);

        self::assertTrue($comparison->isPassedIn([self::finding($subject, self::RULE)]));
        self::assertFalse($comparison->isPassedIn([self::finding($subject, 'coupling.ce'), self::finding(self::subject('mount'), self::RULE)]));
    }

    #[Test]
    public function itNamesABoundaryThatIsLooserOnOneSubjectOnly(): void
    {
        $class = self::subject('render');
        $method = self::subject('mount');
        $with = self::watch([$class, $method], ThresholdBoundary::whereHigherIsWorse(25));
        $without = new LimitWatch([self::RULE => [$class, $method]]);
        $without->recordLimit(self::RULE, $class, ThresholdBoundary::whereHigherIsWorse(30));
        $without->recordLimit(self::RULE, $method, ThresholdBoundary::whereHigherIsWorse(10));

        $comparison = LimitComparison::of(self::group([$class, $method]), $with, $without);

        self::assertNotNull($comparison);
        self::assertSame([true, true, ['warning']], [$comparison->tightens, $comparison->loosens, $comparison->explain([])->looserAxes]);
    }

    /**
     * @param list<MetricSubject> $subjects
     * @param list<ThresholdBoundary> $boundaries
     */
    private static function watch(array $subjects, array $boundaries): LimitWatch
    {
        $watch = new LimitWatch([self::RULE => $subjects]);
        foreach ($subjects as $subject) {
            $watch->recordLimit(self::RULE, $subject, $boundaries);
        }

        return $watch;
    }

    private static function finding(MetricSubject $subject, string $rule): Finding
    {
        return new Finding(
            location: new Location(RelativePath::fromString(self::FILE), 1),
            subject: $subject,
            symbolPath: $subject->toSymbolPath(),
            ruleName: $rule,
            code: $rule,
            message: 'below 50',
            severity: Severity::Error,
            metricValue: 50.0,
            threshold: 50,
        );
    }

    /** @param non-empty-list<MetricSubject> $subjects */
    private static function group(array $subjects): AuthoredDirectiveGroup
    {
        return AuthoredDirectiveGroup::of(self::FILE, 5, self::RULE, array_map(
            static fn(MetricSubject $subject): ThresholdOverride => new ThresholdOverride(self::RULE, 9, 9, 5, $subject, ControlScope::Callable),
            $subjects,
        ));
    }

    private static function subject(string $method): MetricSubject
    {
        return MetricSubject::declaration(DeclarationPath::of(
            SymbolPath::forMethod('App', 'Widget', $method),
            RelativePath::fromString(self::FILE),
            DeclarationOrdinal::fromRank(0),
        ));
    }
}
