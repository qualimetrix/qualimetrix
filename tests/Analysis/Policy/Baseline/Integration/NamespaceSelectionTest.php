<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Baseline\Integration;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Finding\Contract\ResolvedRuleOptions;
use Qualimetrix\Analysis\Finding\Contract\Rule\NamespaceLimitOptionsInterface;
use Qualimetrix\Analysis\Finding\Contract\RuleConfigurationInterface;
use Qualimetrix\Analysis\Finding\FindingPublication;
use Qualimetrix\Analysis\Finding\RuleMaterialization;
use Qualimetrix\Analysis\Policy\Baseline\Ceiling\BaselineCeilingStage;
use Qualimetrix\Analysis\Policy\Baseline\Contract\CurrentMeasurement;
use Qualimetrix\Analysis\Policy\Baseline\Contract\Entry\Baseline;
use Qualimetrix\Analysis\Policy\Baseline\Contract\Entry\BaselineEntry;
use Qualimetrix\Analysis\Policy\Baseline\Contract\Entry\BaselineIdentity;
use Qualimetrix\Analysis\Policy\Baseline\Contract\RecordedExclusions;
use Qualimetrix\Analysis\Policy\Baseline\EntryBinding\UnusedEntryAudit;
use Qualimetrix\Analysis\Policy\Baseline\EntryMaintenance\BaselineCleaner;
use Qualimetrix\Analysis\Policy\Baseline\EntryMaintenance\BaselineUpdater;
use Qualimetrix\Analysis\Policy\Baseline\EntryMaintenance\BaselineUpdateRefusalReason;
use Qualimetrix\Analysis\Policy\Baseline\Explanation\CurrentBoundaryMeasurement;
use Qualimetrix\Analysis\Policy\Baseline\RunCoverage\RunRuleCoverage;
use Qualimetrix\Analysis\Run\Contract\Configuration\GeneratedFilePolicy;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Tests\Analysis\Policy\Baseline\Support\FindingFactory;
use Qualimetrix\Tests\Analysis\Policy\Baseline\Support\FixedClock;
use Qualimetrix\Tests\Analysis\Policy\Baseline\Support\StubRuleCoverage;

final class NamespaceSelectionTest extends TestCase
{
    #[Test]
    public function itRetainsHistoricalNamespacesUntilSelectionIncludesThemAgain(): void
    {
        $channels = StubRuleCoverage::universe();
        $subjects = array_map(SymbolPath::forNamespace(...), ['App\Old', 'A', 'B', 'C', 'D', 'E', 'F', 'App\Live']);
        $subjects[] = SymbolPath::forClass('App\Old', 'Service');
        $identities = array_map(static fn(SymbolPath $path): BaselineIdentity => BaselineIdentity::forFinding(
            FindingFactory::magnitude($path, 12, 'coupling.cbo', 'coupling.cbo'),
        ), $subjects);
        $entries = array_map(static fn(BaselineIdentity $id): BaselineEntry => new BaselineEntry($id, [12], 1), $identities);
        $baseline = new Baseline(new DateTimeImmutable(), ['src'], $entries, new RecordedExclusions([], GeneratedFilePolicy::Exclude));
        $coverage = StubRuleCoverage::completeFor($baseline);
        $measured = [
            FindingFactory::magnitude($subjects[7], 8, 'coupling.cbo', 'coupling.cbo'),
            FindingFactory::magnitude($subjects[8], 9, 'coupling.cbo', 'coupling.cbo'),
        ];
        $publication = $this->publication(false);
        $rules = new RunRuleCoverage($publication, $channels);
        $gaps = $rules->classify($identities);
        $outcome = (new BaselineCeilingStage($baseline, $channels, $coverage, $gaps))->judgeAll($measured);
        self::assertSame(['outside-selection' => 7], $outcome->entryCounts()['reasons']);
        self::assertSame([], $outcome->staleEntries);
        self::assertSame([], (new UnusedEntryAudit($publication))->auditResult($outcome, 'baseline.json', $publication->publication())['findings']);
        $cleaner = new BaselineCleaner(new FixedClock());
        self::assertSame([], $cleaner->candidates($baseline, $measured, $channels, $gaps, $coverage));
        foreach ([$baseline, null] as $source) {
            [[$now]] = (new CurrentBoundaryMeasurement($rules))->measure($source, [$identities[0]], [], $measured, $channels, $coverage);
            self::assertSame(CurrentMeasurement::NOT_MEASURED, $now->state);
            self::assertSame('outside-selection', $now->reason);
        }

        $updater = new BaselineUpdater($channels, new FixedClock());
        $result = $updater->updateRemovingStale($baseline, $measured, $coverage, $gaps);
        self::assertSame(\array_slice($entries, 0, 7), \array_slice($result->baseline->entries, 0, 7));
        self::assertSame('outside-selection', $result->outcomes[0]->reasonCode);
        self::assertSame([8.0], $result->baseline->entries[7]->magnitudes);
        self::assertSame([9.0], $result->baseline->entries[8]->magnitudes);

        $previous = new Baseline($baseline->generated, ['src'], [$entries[0]], new RecordedExclusions([], GeneratedFilePolicy::Include));
        $record = $updater->recordExclusions($previous, [], $coverage, $gaps);
        self::assertSame(BaselineUpdateRefusalReason::ComparisonMetadataUnknown, $record->writeRefusal);
        self::assertSame('outside-selection', $record->outcomes[0]->reasonCode);
        self::assertSame($previous, $record->baseline);

        $visible = FindingFactory::magnitude($subjects[0], 5, 'coupling.cbo', 'coupling.cbo');
        $present = $updater->update($baseline, [$visible], $coverage, $gaps);
        self::assertSame('outside-selection', $present->outcomes[0]->reasonCode);
        self::assertSame($entries[0], $present->baseline->entries[0]);

        $all = $this->publication(true);
        $restored = (new RunRuleCoverage($all, $channels))->classify($identities);
        self::assertSame([], $restored);
        $outcome = (new BaselineCeilingStage($result->baseline, $channels, $coverage, $restored))->judgeAll($measured);
        self::assertCount(7, (new UnusedEntryAudit($all))->auditResult($outcome, 'baseline.json', $all->publication())['findings']);
        self::assertCount(7, $cleaner->candidates($result->baseline, $measured, $channels, $restored, $coverage));
        self::assertCount(2, $updater->updateRemovingStale($result->baseline, $measured, $coverage, $restored)->baseline->entries);
    }

    private function publication(bool $all): FindingPublication
    {
        $options = self::createStub(NamespaceLimitOptionsInterface::class);
        $options->method('selectsNamespace')->willReturnCallback(static fn(string $name): bool => $all || $name === 'App\Live');
        $configuration = self::createStub(RuleConfigurationInterface::class);
        $configuration->method('enablement')->willReturn(StubRuleCoverage::enablement());
        $configuration->method('channelUniverse')->willReturn(StubRuleCoverage::universe());
        $configuration->method('resolvedOptions')->willReturn(new ResolvedRuleOptions(['coupling.cbo' => $options], []));
        return new FindingPublication($configuration, new RuleMaterialization([], [], []));
    }
}
