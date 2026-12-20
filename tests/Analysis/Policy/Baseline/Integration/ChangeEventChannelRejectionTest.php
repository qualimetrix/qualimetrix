<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Baseline\Integration;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelDeclaration;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Location;
use Qualimetrix\Analysis\Finding\Contract\OccurrenceKey;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Analysis\Policy\Baseline\Capture\BaselineGenerator;
use Qualimetrix\Analysis\Policy\Baseline\Ceiling\BaselineCeilingStage;
use Qualimetrix\Analysis\Policy\Baseline\Ceiling\UncapturedReason;
use Qualimetrix\Analysis\Policy\Baseline\Contract\CurrentMeasurement;
use Qualimetrix\Analysis\Policy\Baseline\Contract\Entry\Baseline;
use Qualimetrix\Analysis\Policy\Baseline\Contract\Entry\BaselineEntry;
use Qualimetrix\Analysis\Policy\Baseline\Contract\Entry\BaselineEntryMode;
use Qualimetrix\Analysis\Policy\Baseline\Contract\Entry\BaselineIdentity;
use Qualimetrix\Analysis\Policy\Baseline\Contract\Entry\InertBaselineEntry;
use Qualimetrix\Analysis\Policy\Baseline\Contract\Entry\InertEntryReason;
use Qualimetrix\Analysis\Policy\Baseline\Contract\RecordedExclusions;
use Qualimetrix\Analysis\Policy\Baseline\DocumentReading\BaselineEntryParser;
use Qualimetrix\Analysis\Policy\Baseline\EntryMaintenance\BaselineCleaner;
use Qualimetrix\Analysis\Policy\Baseline\EntryMaintenance\BaselineCleanupReason;
use Qualimetrix\Analysis\Policy\Baseline\EntryMaintenance\BaselineUpdater;
use Qualimetrix\Analysis\Policy\Baseline\Explanation\CurrentBoundaryMeasurement;
use Qualimetrix\Analysis\Policy\Baseline\RunCoverage\RunCoverageGap;
use Qualimetrix\Analysis\Run\Contract\Configuration\GeneratedFilePolicy;
use Qualimetrix\Analysis\Run\Contract\Coverage\AnalysisCoverage;
use Qualimetrix\Analysis\Run\Contract\Coverage\AnalysisFailure;
use Qualimetrix\Analysis\Run\Contract\Coverage\AnalysisFailureKind;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\MetricSubject;
use Qualimetrix\Core\Symbol\SymbolLevel;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Tests\Analysis\Finding\Support\StubChannelDeclarationRegistry;
use Qualimetrix\Tests\Analysis\Policy\Baseline\Support\FixedClock;
use Qualimetrix\Tests\Analysis\Policy\Baseline\Support\StubRuleCoverage;

#[CoversClass(BaselineEntryParser::class)]
#[CoversClass(BaselineGenerator::class)]
#[CoversClass(BaselineCeilingStage::class)]
#[CoversClass(BaselineUpdater::class)]
#[CoversClass(BaselineCleaner::class)]
#[CoversClass(CurrentBoundaryMeasurement::class)]
final class ChangeEventChannelRejectionTest extends TestCase
{
    #[Test]
    public function itCapturesAndAcceptsOnlyTheOrdinaryGroupOnTheSameSubject(): void
    {
        $event = self::finding();
        $ordinary = self::finding('example.debt');
        $registry = self::registry();
        $capture = (new BaselineGenerator($registry, new FixedClock()))->generate(
            [$event, $ordinary],
            ['src'],
            self::baseline()->exclusions,
        );
        self::assertCount(1, $capture->uncaptured);
        self::assertSame(UncapturedReason::ChangeEventChannel, $capture->uncaptured[0]->reason);
        self::assertCount(1, $capture->baseline->entries);
        $stage = new BaselineCeilingStage($capture->baseline, $registry, StubRuleCoverage::completeFor($capture->baseline), []);
        $result = $stage->apply([$event, $ordinary]);
        self::assertSame([$event], $result->findings);
        self::assertSame([$ordinary], $result->removed);
    }

    #[Test]
    public function itCannotAcceptANewEventEvenIfTheCallerSelectsAPublishedClassChannel(): void
    {
        // Keep a real publication decision and change only the declaration seen by Baseline.
        $event = self::finding('architecture.layer-violation');
        $registry = new StubChannelDeclarationRegistry([$event->code => ChannelDeclaration::changeEvent()]);
        $baseline = self::baseline();
        $result = (new BaselineUpdater($registry, new FixedClock()))->acceptNew(
            $baseline,
            [$event],
            [$event->channel()],
            StubRuleCoverage::completeFor($baseline),
            StubRuleCoverage::everyRuleRan(),
        );

        self::assertFalse($result->changed);
        self::assertSame([], $result->baseline->entries);
        self::assertSame(UncapturedReason::ChangeEventChannel->value, $result->outcomes[0]->reasonCode);
    }

    #[Test]
    public function itRetainsBothModesWithTheirSelectorAndKeepsMalformedValueDiagnostics(): void
    {
        $parser = new BaselineEntryParser(self::registry());
        $identity = BaselineIdentity::forFinding(self::finding());
        foreach ([null, BaselineEntryMode::Suppress] as $mode) {
            $raw = (new BaselineEntry($identity, null, 2, $mode))->toArray();
            $entry = $parser->parse($identity->subjectKey, $raw);
            self::assertInstanceOf(InertBaselineEntry::class, $entry);
            self::assertSame(InertEntryReason::ChangeEventChannel, $entry->reason);
            self::assertSame($raw, $entry->raw);
            self::assertSame($identity->selector()->value, $entry->selector->value);
        }
        $invalid = $parser->parse($identity->subjectKey, ['channel' => 'example.event', 'count' => 0]);
        self::assertInstanceOf(InertBaselineEntry::class, $invalid);
        self::assertSame(InertEntryReason::Malformed, $invalid->reason);
    }

    #[Test]
    public function itNeverAppliesAnInjectedCeilingEvenBeforeCoverageFallback(): void
    {
        $event = self::finding();
        $identity = BaselineIdentity::forFinding($event);
        $incomplete = new AnalysisCoverage([], [], [
            new AnalysisFailure(RelativePath::fromString('src/Broken.php'), AnalysisFailureKind::Parse, 'broken fixture'),
        ]);
        foreach ([null, BaselineEntryMode::Suppress] as $mode) {
            $baseline = self::baseline(new BaselineEntry($identity, null, 1, $mode));
            foreach ([[null, []], [$incomplete, []], [null, [$identity->key() => RunCoverageGap::NotMeasured]]] as [$analysis, $gaps]) {
                $stage = new BaselineCeilingStage($baseline, self::registry(), StubRuleCoverage::completeFor($baseline, analysis: $analysis), $gaps);
                foreach ([[], [$event], [$event, $event]] as $group) {
                    $outcome = $stage->judgeAll($group);
                    self::assertSame($group, $outcome->result->findings);
                    self::assertSame([], $outcome->result->removed);
                    self::assertSame([], $outcome->staleEntries);
                    self::assertSame([], $outcome->unmeasuredEntries);
                    self::assertSame([], $outcome->notComparedEntries);
                    self::assertSame([], $outcome->outsideCoverageEntries);
                    self::assertCount(1, $outcome->inertEntries);
                    self::assertSame(InertEntryReason::ChangeEventChannel, $outcome->inertEntries[0]->reason);
                }
            }
        }
    }

    #[Test]
    public function itPreservesInjectedAndParsedEntriesUntilExplicitRemoval(): void
    {
        $event = self::finding();
        $identity = BaselineIdentity::forFinding($event);
        $entry = new BaselineEntry($identity, null, 5, BaselineEntryMode::Suppress);
        $registry = self::registry();
        $inert = (new BaselineEntryParser($registry))->parse($identity->subjectKey, $entry->toArray());
        self::assertInstanceOf(InertBaselineEntry::class, $inert);
        $updater = new BaselineUpdater($registry, new FixedClock());
        $cleaner = new BaselineCleaner(new FixedClock());
        $changed = new Baseline(new DateTimeImmutable(), ['src'], [], new RecordedExclusions(['exact:src/Foo.php'], GeneratedFilePolicy::Exclude));
        $measurement = new CurrentBoundaryMeasurement(StubRuleCoverage::everyRuleRan());
        foreach ([self::baseline($entry), new Baseline(new DateTimeImmutable(), ['src'], [], self::baseline()->exclusions, [$inert])] as $baseline) {
            $coverage = StubRuleCoverage::completeFor($baseline);
            self::assertFalse($updater->update($baseline, [$event], $coverage, [])->changed);
            $recorded = $updater->recordExclusions($baseline, [], StubRuleCoverage::completeFor($changed), []);
            self::assertTrue($recorded->changed);
            self::assertSame($baseline->entries, $recorded->baseline->entries);
            self::assertSame($baseline->inertEntries, $recorded->baseline->inertEntries);

            [[$now, $source]] = $measurement->measure($baseline, [$identity], [], [], $registry, $coverage);
            self::assertSame(CurrentMeasurement::NOT_MEASURED, $now->state);
            self::assertSame(InertEntryReason::ChangeEventChannel, $source?->inert?->reason);
            self::assertNull($source->accepted);
            $candidates = $cleaner->candidates($baseline, [], $registry, [], $coverage);
            self::assertCount(1, $candidates);
            self::assertSame(BaselineCleanupReason::Inert, $candidates[0]->reason);
            self::assertSame(InertEntryReason::ChangeEventChannel, $candidates[0]->inertReason);
            self::assertSame(0, $cleaner->remove($baseline, [$identity->selector()])->baseline->totalCount());
        }
    }

    private static function registry(): StubChannelDeclarationRegistry
    {
        return new StubChannelDeclarationRegistry([
            'example.event' => ChannelDeclaration::changeEvent(),
            'example.debt' => ChannelDeclaration::occurrence(SymbolLevel::Class_)->readingRunEvidence(),
        ]);
    }

    private static function finding(string $code = 'example.event'): Finding
    {
        $class = SymbolPath::forClass('App', 'Foo');

        return new Finding(
            location: Location::none(),
            subject: MetricSubject::declaration(DeclarationPath::of($class, RelativePath::fromString('src/Foo.php'), DeclarationOrdinal::fromRank(0))),
            symbolPath: $class,
            ruleName: $code,
            code: $code,
            message: 'Example finding',
            severity: Severity::Warning,
            occurrenceKey: OccurrenceKey::semantic('example', ['view' => 'default']),
        );
    }

    private static function baseline(BaselineEntry ...$entries): Baseline
    {
        return new Baseline(new DateTimeImmutable(), ['src'], array_values($entries), new RecordedExclusions([], GeneratedFilePolicy::Exclude));
    }
}
