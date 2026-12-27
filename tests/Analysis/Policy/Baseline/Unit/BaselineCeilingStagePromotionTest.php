<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Baseline\Unit;

use PHPUnit\Framework\Attributes\CoversClass;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Finding\Contract\Channel\AcceptedLevel;
use Qualimetrix\Analysis\Finding\Contract\Filter\FindingFilterStage;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Analysis\Policy\Baseline\Ceiling\BaselineCeilingStage;
use Qualimetrix\Analysis\Policy\Baseline\Ceiling\GroupCeilingVerdict;
use Qualimetrix\Analysis\Policy\Baseline\Contract\Entry\BaselineEntry;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Tests\Analysis\Policy\Baseline\Fixtures\CeilingStageFixtures;
use Qualimetrix\Tests\Analysis\Policy\Baseline\Support\FindingFactory;

/**
 * A *measured* breach is reported at Error, carries the level it was
 * accepted at, and reports every member of its group.
 *
 * The fail-safe half of the same rule lives in
 * {@see BaselineCeilingStageFailSafeTest}; the pair matters more than either
 * half, since promotion without scoping turns one hand-edited line into a
 * red build and scoping without promotion leaves every Warning-severity
 * channel free to grow behind a baseline.
 */
#[CoversClass(BaselineCeilingStage::class)]
#[CoversClass(GroupCeilingVerdict::class)]
final class BaselineCeilingStagePromotionTest extends TestCase
{
    use CeilingStageFixtures;

    private const string DUPLICATION = 'duplication.clone';

    #[Test]
    public function itClearsAFormerUncomparedReasonWhenTheFindingBecomesAMeasuredBreach(): void
    {
        $finding = FindingFactory::magnitude(SymbolPath::forMethod('App', 'Foo', 'bar'), 20);
        $level = new AcceptedLevel([15.0], 1);

        $uncompared = $finding->reportedUncompared($level, 'metadata-unknown');
        $breach = $uncompared->reportedAsBreach($level);

        self::assertSame('metadata-unknown', $uncompared->uncomparedReason);
        self::assertSame(Severity::Error, $breach->severity);
        self::assertSame($level, $breach->acceptedLevel);
        self::assertNull($breach->uncomparedReason);
        self::assertSame($finding->subject, $breach->subject);
        self::assertSame($finding->occurrenceKey, $breach->occurrenceKey);
    }

    #[Test]
    public function itIdentifiesItselfAsTheBaselineStage(): void
    {
        $stage = self::stageOver(self::baselineOf([]));

        self::assertSame(FindingFilterStage::Baseline, $stage->stage());
        self::assertSame(FindingFilterStage::Baseline, $stage->apply([])->stage);
    }

    #[Test]
    public function itPromotesEveryMemberOfAMeasuredBreachAndNamesTheAcceptedMagnitudes(): void
    {
        $stage = self::stageOver(self::baselineOf([
            self::magnitudeEntry(self::duplicationFinding(1.0), [40, 100]),
        ]));

        $reported = $stage->apply([
            self::duplicationFinding(60, 1),
            self::duplicationFinding(100, 2),
        ])->findings;

        self::assertSame([Severity::Error, Severity::Error], self::severitiesOf($reported));

        foreach ($reported as $finding) {
            self::assertNotNull($finding->acceptedLevel);
            self::assertSame([40.0, 100.0], $finding->acceptedLevel->magnitudes);
            self::assertSame(2, $finding->acceptedLevel->count);
            self::assertSame('40, 100', $finding->acceptedLevel->describe());
        }
    }

    /**
     * The design cannot tell which member is new, so a breach reports
     * the whole group. Loud on occurrence channels, and pinned so it is not
     * silently "fixed" into reporting one.
     */
    #[Test]
    public function itReportsFourErrorsWhenAGroupOfFourExceedsACountOfThree(): void
    {
        $goto = FindingFactory::occurrence(self::someFile());
        $stage = self::stageOver(self::baselineOf([self::occurrenceEntry($goto, 3)]));

        $reported = $stage->apply([$goto, $goto, $goto, $goto])->findings;

        self::assertCount(4, $reported);
        self::assertSame(
            [Severity::Error, Severity::Error, Severity::Error, Severity::Error],
            self::severitiesOf($reported),
        );
        self::assertNotNull($reported[0]->acceptedLevel);
        self::assertNull($reported[0]->acceptedLevel->magnitudes, 'an occurrence channel accepts a count, not a value');
        foreach ($reported as $member) {
            self::assertSame('worsened', $member->baselineVerdict);
            self::assertSame(4, $member->acceptedLevel?->currentCount);
        }
        self::assertSame('3 occurrences', $reported[0]->acceptedLevel->describe());
    }

    #[Test]
    public function itChangesNothingButTheSeverityAndTheAcceptedLevel(): void
    {
        $original = FindingFactory::magnitude(SymbolPath::forMethod('App', 'Foo', 'bar'), 16);
        $recorded = FindingFactory::magnitude(SymbolPath::forMethod('App', 'Foo', 'bar'), 15);

        $stage = self::stageOver(self::baselineOf([self::magnitudeEntry($recorded, [15])]));
        $promoted = $stage->apply([$original])->findings[0];

        self::assertSame($original->location, $promoted->location);
        self::assertSame($original->symbolPath, $promoted->symbolPath);
        self::assertSame($original->ruleName, $promoted->ruleName);
        self::assertSame($original->code, $promoted->code);
        self::assertSame($original->message, $promoted->message);
        self::assertSame($original->metricValue, $promoted->metricValue);
        self::assertSame($original->threshold, $promoted->threshold);
        self::assertSame($original->relatedLocations, $promoted->relatedLocations);
        self::assertSame($original->recommendation, $promoted->recommendation);
        self::assertSame($original->dependencyTarget, $promoted->dependencyTarget);
        self::assertSame($original->dependencyType, $promoted->dependencyType);
        self::assertSame(Severity::Error, $promoted->severity);
    }

    /**
     * Three verdicts interleaved in one run: the survivors must come out in
     * the order they went in, or a report would reorder itself the moment a
     * baseline is supplied.
     */
    #[Test]
    public function itPreservesTheInputOrderAcrossMixedVerdicts(): void
    {
        $accepted = FindingFactory::magnitude(SymbolPath::forMethod('App', 'Foo', 'accepted'), 15);
        $breached = FindingFactory::magnitude(SymbolPath::forMethod('App', 'Foo', 'breached'), 20);
        $unbounded = FindingFactory::magnitude(SymbolPath::forMethod('App', 'Foo', 'fresh'), 30);

        $stage = self::stageOver(self::baselineOf([
            self::magnitudeEntry($accepted, [15]),
            self::magnitudeEntry(
                FindingFactory::magnitude(SymbolPath::forMethod('App', 'Foo', 'breached'), 19),
                [19],
            ),
        ]));

        $result = $stage->apply([$unbounded, $accepted, $breached]);

        self::assertSame(
            ['callable:App\Foo::fresh', 'callable:App\Foo::breached'],
            array_map(
                static fn(Finding $finding): string => $finding->symbolPath->toCanonical(),
                $result->findings,
            ),
        );
        self::assertSame([Severity::Warning, Severity::Error], self::severitiesOf($result->findings));
        self::assertSame([$accepted], $result->removed);
        self::assertSame(1, $result->removedCount());
    }

    /**
     * Zero tolerance is only sound if both sides pass through the
     * same normalisation. The stored side is rounded by
     * {@see BaselineEntry}'s constructor; this pins that the recomputed side
     * is rounded too.
     *
     * Without the normalising call the raw `15.0000004` is strictly worse
     * than the stored `15.0` and this group breaches at Error, on code that
     * did not change.
     */
    #[Test]
    public function itNormalizesTheRecomputedMagnitudeBeforeComparingIt(): void
    {
        $belowThePrecision = 15.0000004;
        self::assertSame(15.0, BaselineEntry::normalizeMagnitude($belowThePrecision));

        $finding = FindingFactory::magnitude(SymbolPath::forMethod('App', 'Foo', 'bar'), $belowThePrecision);
        $stage = self::stageOver(self::baselineOf([self::magnitudeEntry($finding, [$belowThePrecision])]));

        self::assertSame([], $stage->apply([$finding])->findings);
    }

    #[Test]
    public function itLeavesAnEntryOffTheStaleListWhenItsGroupWasMeasured(): void
    {
        $finding = FindingFactory::magnitude(SymbolPath::forMethod('App', 'Foo', 'bar'), 15);
        $stage = self::stageOver(self::baselineOf([self::magnitudeEntry($finding, [15])]));

        self::assertSame([], $stage->judgeAll([$finding])->staleEntries);
    }

    /**
     * Staleness is keyed on the identity, so a group of several findings
     * answers for its one entry exactly once. Counting findings instead
     * would leave a two-member group's entry looking half-measured.
     */
    #[Test]
    public function itLeavesAMultiMemberGroupsEntryOffTheStaleList(): void
    {
        $first = self::duplicationFinding(100);
        $second = self::duplicationFinding(40, line: 80);

        $stage = self::stageOver(self::baselineOf([self::magnitudeEntry($first, [100, 40])]));

        self::assertSame([], $stage->judgeAll([$first, $second])->staleEntries);
    }

    #[Test]
    public function itListsAnEntryWhoseIdentityDidNotAppearAtAll(): void
    {
        $finding = FindingFactory::magnitude(SymbolPath::forMethod('App', 'Foo', 'bar'), 15);
        $entry = self::magnitudeEntry($finding, [15]);

        $stage = self::stageOver(self::baselineOf([$entry]));

        self::assertSame([$entry], $stage->judgeAll([])->staleEntries);
    }

    private static function duplicationFinding(int|float $magnitude, int $line = 1): Finding
    {
        return self::findingOn(self::DUPLICATION, self::DUPLICATION, self::someFile(), $magnitude, $line);
    }

    private static function someFile(): SymbolPath
    {
        return SymbolPath::forFile(RelativePath::fromString('src/Legacy/dup.php'));
    }
}
