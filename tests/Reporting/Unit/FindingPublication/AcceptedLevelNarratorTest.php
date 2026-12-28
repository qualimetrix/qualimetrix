<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Reporting\Unit\FindingPublication;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Finding\Contract\Channel\AcceptedLevel;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Location;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\MetricSubject;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Reporting\FindingPublication\AcceptedLevelNarrator;

#[CoversClass(AcceptedLevelNarrator::class)]
final class AcceptedLevelNarratorTest extends TestCase
{
    #[Test]
    public function itNarratesAnUncomparedAcceptedLevelWithoutClaimingABreach(): void
    {
        foreach ([new AcceptedLevel([25], 1), new AcceptedLevel(null, 2)] as $accepted) {
            $finding = self::baseFinding(metricValue: 31)->reportedUncompared($accepted, 'paths-differ');
            self::assertSame('not compared: paths-differ', AcceptedLevelNarrator::describe($finding));
        }
    }

    #[Test]
    public function itReturnsNullWhenNoAcceptedLevelIsPresent(): void
    {
        self::assertNull(AcceptedLevelNarrator::describe(self::baseFinding()));
    }

    #[Test]
    public function itDescribesAMagnitudeBreachWithTheCurrentValue(): void
    {
        $finding = self::baseFinding(metricValue: 31)
            ->reportedAsBreach(new AcceptedLevel([25.0], 1));

        self::assertSame('worsened: accepted at 25, now 31', AcceptedLevelNarrator::describe($finding));
    }

    #[Test]
    public function itTrimsTrailingZerosOnBothSides(): void
    {
        $finding = self::baseFinding(metricValue: 31.0)
            ->reportedAsBreach(new AcceptedLevel([25.500000], 1));

        self::assertSame('worsened: accepted at 25.5, now 31', AcceptedLevelNarrator::describe($finding));
    }

    #[Test]
    public function itListsMultipleAcceptedMagnitudesForAGroupOfMoreThanOne(): void
    {
        $finding = self::baseFinding(metricValue: 40)
            ->reportedAsBreach(new AcceptedLevel([20.0, 30.0], 2));

        self::assertSame('worsened: accepted at 20, 30, now 40', AcceptedLevelNarrator::describe($finding));
    }

    #[Test]
    public function itOmitsNowWhenTheMagnitudeChannelHasNoCurrentMetricValue(): void
    {
        $finding = self::baseFinding(metricValue: null)
            ->reportedAsBreach(new AcceptedLevel([25.0], 1));

        self::assertSame('worsened: accepted at 25', AcceptedLevelNarrator::describe($finding));
    }

    #[Test]
    public function itOmitsNowWhenTheCurrentMetricValueIsNonFinite(): void
    {
        $finding = self::baseFinding(metricValue: \NAN)
            ->reportedAsBreach(new AcceptedLevel([25.0], 1));

        self::assertSame('worsened: accepted at 25', AcceptedLevelNarrator::describe($finding));
    }

    #[Test]
    public function itDescribesAnOccurrenceBreachAsACountWithoutInventingANowValue(): void
    {
        $finding = self::baseFinding(metricValue: null)
            ->reportedAsBreach(new AcceptedLevel(null, 3, 4));

        self::assertSame('worsened: accepted at 3 occurrences, now 4', AcceptedLevelNarrator::describe($finding));
    }

    #[Test]
    public function itSingularizesASingleOccurrence(): void
    {
        $finding = self::baseFinding(metricValue: null)
            ->reportedAsBreach(new AcceptedLevel(null, 1, 2));

        self::assertSame('worsened: accepted at 1 occurrence, now 2', AcceptedLevelNarrator::describe($finding));
    }

    #[Test]
    public function itIgnoresAMetricValuePresentOnAnOccurrenceChannel(): void
    {
        // A fixed metric marker is unrelated to the measured group size.
        $finding = self::baseFinding(metricValue: 1.0)
            ->reportedAsBreach(new AcceptedLevel(null, 3, 4));

        self::assertSame('worsened: accepted at 3 occurrences, now 4', AcceptedLevelNarrator::describe($finding));
    }

    private static function baseFinding(int|float|null $metricValue = null): Finding
    {
        return new Finding(
            location: new Location(RelativePath::fromString('src/Foo.php'), 10),
            subject: MetricSubject::declaration(DeclarationPath::of(SymbolPath::forMethod('App', 'Foo', 'bar'), RelativePath::fromString('src/Foo.php'), DeclarationOrdinal::fromRank(0))),
            symbolPath: SymbolPath::forMethod('App', 'Foo', 'bar'),
            ruleName: 'complexity.ccn',
            code: 'complexity.ccn',
            message: 'Cyclomatic complexity exceeds threshold',
            severity: Severity::Warning,
            metricValue: $metricValue,
        );
    }
}
