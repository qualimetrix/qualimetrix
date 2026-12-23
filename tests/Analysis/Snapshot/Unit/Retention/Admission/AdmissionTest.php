<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Snapshot\Unit\Retention\Admission;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\Capacity\Budget;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\Capacity\Limits;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\History\HistoryCategory;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\History\HistoryEntry;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\ProjectUsage;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\Proposal;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\Refusal;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\Usage\Record;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\Usage\Reservation;
use Qualimetrix\Analysis\Snapshot\Retention\Admission\Admission;

#[CoversClass(Admission::class)]
final class AdmissionTest extends TestCase
{
    #[Test]
    public function itComparesOnlyExposedHeadsAcrossClockRollback(): void
    {
        $records = [self::record(1, 12), self::record(2, 10)];
        $b = new ProjectUsage('B', [self::record(1, 11)]);
        $budget = new Budget(4, 3, 0, 0);
        $limits = new Limits($budget, $budget, 3, 0, 3);
        $proposal = new Proposal('C', self::record(1, 0, 3));
        foreach ([$records, array_reverse($records)] as $orders) {
            $a = new ProjectUsage('A', $orders);
            foreach ([[$a, $b], [$b, $a]] as $projects) {
                self::check($projects, $proposal, $limits, [['B', 1], ['A', 1], ['A', 2]]);
            }
        }
    }

    #[Test]
    public function itBreaksTimeTiesBytewiseEvenForNumericKeys(): void
    {
        $projects = [];
        foreach (['2', '10', '0', '00'] as $index => $key) {
            $projects[] = new ProjectUsage($key, [self::record($index + 1)]);
        }
        $budget = new Budget(5, 4, 0, 0);
        $proposal = new Proposal('X', self::record(1, bytes: 4));
        $expected = [['0', 3], ['00', 4], ['10', 2], ['2', 1]];
        self::check($projects, $proposal, new Limits($budget, $budget, 5, 0, 4), $expected);
        self::check($projects, $proposal, new Limits($budget, $budget, 1, 0, 4), $expected, ['0', '00', '10', '2']);
    }

    #[Test]
    public function itCreditsTrimOnceBeforeProjectAndRootPressure(): void
    {
        $records = [self::record(1, 20, scope: 'X')];
        foreach (range(2, 6) as $order) {
            $records[] = self::record($order, 20, scope: 'Y');
        }
        $projects = [new ProjectUsage('A', array_reverse($records)), new ProjectUsage('B', [self::record(1)])];
        $proposal = new Proposal('A', self::record(7, bytes: 2, scope: 'Y'));
        $budget = new Budget(6, 6, 0, 0);
        self::check($projects, $proposal, new Limits($budget, new Budget(7, 7, 0, 0), 2, 0, 2), [['A', 2], ['A', 1]]);
        self::check($projects, $proposal, new Limits($budget, new Budget(7, 8, 0, 0), 2, 0, 2), [['A', 2], ['A', 1]]);
        self::check(
            [...$projects, new ProjectUsage('C', reservations: [new Reservation(HistoryCategory::Automatic, 1)])],
            $proposal,
            new Limits($budget, new Budget(7, 7, 0, 0), 3, 0, 2),
            [['A', 2], ['A', 1], ['B', 1]],
        );
    }

    #[Test]
    public function itTrimsOnlyThePublishingProjectOnAutomaticPublication(): void
    {
        $records = [];
        foreach (range(1, 5) as $round) {
            $records[] = self::record($round * 2, scope: '00');
            $records[] = self::record($round * 2 + 1, scope: '0');
        }
        $projects = [new ProjectUsage('A', $records), new ProjectUsage('B', $records)];
        $budget = new Budget(21, 21, 1, 1);
        $limits = new Limits($budget, $budget, 2, 1, 1);
        self::check($projects, new Proposal('A', self::record(15, scope: '0')), $limits, [['A', 3]]);
        self::check($projects, new Proposal('A', self::record(15, category: HistoryCategory::Explicit, scope: '0')), $limits);
    }

    #[Test]
    public function itSpendsCountDeficitsLocallyThenGloballyWithoutBytePressure(): void
    {
        $projects = [
            new ProjectUsage('A', [self::record(2, 20), self::record(5, 15)]),
            new ProjectUsage('B', [self::record(1)], [new Reservation(HistoryCategory::Automatic, 1)]),
        ];
        $limits = new Limits(new Budget(2, 10, 0, 0), new Budget(3, 10, 0, 0), 2, 0, 2);
        self::check($projects, new Proposal('A', self::record(6)), $limits, [['A', 2], ['B', 1]]);
    }

    #[Test]
    public function itKeepsTheEarliestAutomaticInAPinnedProjectUnderSlotPressureAlone(): void
    {
        $projects = [
            new ProjectUsage('A', [self::record(1), self::record(2, category: HistoryCategory::Pin)]),
            new ProjectUsage('B', [self::record(1, 3)]),
        ];
        $budget = new Budget(4, 4, 1, 1);
        self::check($projects, new Proposal('C', self::record(1)), new Limits($budget, $budget, 2, 1, 1), [['B', 1]], ['B']);
    }

    #[Test]
    public function itSelectsEntireDirectoriesByLastOrderAndCreditsThemBeforeRootPressure(): void
    {
        $projects = [
            new ProjectUsage('P', [self::record(1), self::record(2, category: HistoryCategory::Pin)]),
            new ProjectUsage('A', [self::record(9, 2), self::record(1, 20)]),
            new ProjectUsage('B', [self::record(1, 1), self::record(2, 3)]),
            new ProjectUsage('Z'),
            new ProjectUsage('E', reclaimable: false),
        ];
        $budget = new Budget(6, 6, 1, 1);
        $limits = new Limits($budget, $budget, 4, 1, 3);
        self::check($projects, new Proposal('C', self::record(1)), $limits, [['A', 1], ['A', 9]], ['Z', 'A']);
        self::check($projects, new Proposal('C', self::record(1, bytes: 3)), $limits, [['A', 1], ['A', 9], ['P', 1]], ['Z', 'A']);
    }

    #[Test]
    public function itKeepsCleanupExclusionSeparateFromAutomaticRecordEligibility(): void
    {
        $a = new ProjectUsage('A', [self::record(1, 1)], reclaimable: false);
        $b = new ProjectUsage('B', [self::record(1, 2)]);
        $budget = new Budget(3, 3, 0, 0);
        $one = new Limits($budget, $budget, 1, 0, 3);
        $two = new Limits($budget, $budget, 2, 0, 3);
        $proposal = new Proposal('C', self::record(1));
        foreach ([[], [new ProjectUsage('C')]] as $publisher) {
            self::check([$a, $b, ...$publisher], $proposal, $two, [['B', 1]], ['B']);
            self::check([$a, ...$publisher], $proposal, $one, refusal: Refusal::DirectoryPressure);
            self::check([new ProjectUsage('A', $a->records), ...$publisher], $proposal, $one, [['A', 1]], ['A']);
            self::check([$a, ...$publisher], new Proposal('C', self::record(1, bytes: 3)), $two, [['A', 1]]);
        }
    }

    #[Test]
    public function itChargesAPinExactlyOnceDuringCommitAndCleanup(): void
    {
        $budget = new Budget(2, 4, 1, 2);
        $limits = new Limits($budget, $budget, 2, 1, 2);
        $pending = new ProjectUsage('A', reservations: [new Reservation(HistoryCategory::Pin, 2)]);
        $committed = new ProjectUsage('A', [self::record(1, bytes: 2, category: HistoryCategory::Pin)], reclaimable: false);
        foreach ([$pending, $committed] as $project) {
            self::check([$project], new Proposal('B', self::record(1, bytes: 2)), $limits);
            self::check([$project], new Proposal('B', self::record(1, category: HistoryCategory::Explicit)), $limits, refusal: Refusal::ProtectedRoot);
        }
    }

    #[Test]
    public function itCountsProtectedProjectsOnceAndPreservesBothKindsOfProtection(): void
    {
        $records = [self::record(1, category: HistoryCategory::Pin), self::record(2, category: HistoryCategory::Explicit)];
        $a = new ProjectUsage('A', $records);
        $project = new Budget(3, 4, 2, 2);
        $root = new Budget(4, 5, 3, 3);
        $limits = new Limits($project, $root, 2, 1, 2);
        self::check([$a], new Proposal('A', self::record(3, category: HistoryCategory::Pin)), $limits, refusal: Refusal::ProtectedProject);
        self::check([$a], new Proposal('B', self::record(1, category: HistoryCategory::Explicit)), $limits, refusal: Refusal::ProtectedDirectories);
        self::check([$a], new Proposal('B', self::record(1, bytes: 2, category: HistoryCategory::Pin)), $limits, refusal: Refusal::ProtectedRoot);
        self::check([$a], new Proposal('A', self::record(3, bytes: 2)), $limits);
        $b = new ProjectUsage('B', [self::record(1, category: HistoryCategory::Explicit)]);
        $saturated = new Limits($project, $root, 3, 2, 2);
        self::check([$a, $b], new Proposal('A', self::record(3, bytes: 2)), $saturated);
        self::check([$a, $b], new Proposal('C', self::record(1, bytes: 2)), $saturated);
        self::check([$a, $b], new Proposal('A', self::record(3, bytes: 3, category: HistoryCategory::Pin)), $saturated, refusal: Refusal::RecordSize);
    }

    #[Test]
    public function itNeverSpendsReservationsOrLeaksPartialVictimsOnRefusal(): void
    {
        $future = new Reservation(HistoryCategory::Automatic, 2);
        $a = new ProjectUsage('A', [self::record(1)], [$future]);
        $b = new ProjectUsage('B', reservations: [$future]);
        $budget = new Budget(2, 3, 0, 0);
        $proposal = new Proposal('C', self::record(1, bytes: 2));
        self::check([$a], new Proposal('A', self::record(2, bytes: 2)), new Limits($budget, $budget, 1, 0, 2), refusal: Refusal::ProjectPressure);
        self::check([$a, $b, new ProjectUsage('D')], $proposal, new Limits($budget, $budget, 2, 0, 2), refusal: Refusal::DirectoryPressure);
        self::check([$a, new ProjectUsage('D', [self::record(1)])], $proposal, new Limits($budget, $budget, 2, 0, 2), refusal: Refusal::RootPressure);
    }

    #[Test]
    public function itSupportsExactLargeTotalsAndLargerHistoricalRecords(): void
    {
        $budget = new Budget(2, \PHP_INT_MAX - 1, 0, 0);
        $limits = new Limits($budget, $budget, 1, 0, 1);
        $proposal = new Proposal('0', self::record(\PHP_INT_MAX));
        self::check([new ProjectUsage('0', [self::record(1, bytes: \PHP_INT_MAX - 2)])], $proposal, $limits);
        self::check([new ProjectUsage('0', [self::record(1, bytes: \PHP_INT_MAX - 1)])], $proposal, $limits, [['0', 1]]);
    }

    private static function record(
        int $order,
        int $time = 0,
        int $bytes = 1,
        HistoryCategory $category = HistoryCategory::Automatic,
        string $scope = 's',
    ): Record {
        return new Record(new HistoryEntry($order, $scope, $category, $time), $bytes);
    }

    /**
     * @param list<ProjectUsage> $projects
     * @param list<array{string, int}> $removals
     * @param list<string> $directories
     */
    private static function check(
        array $projects,
        Proposal $proposal,
        Limits $limits,
        array $removals = [],
        array $directories = [],
        ?Refusal $refusal = null,
    ): void {
        $expected = [$refusal, $removals, $directories];
        $policy = new Admission();
        $before = serialize([$projects, $proposal, $limits]);
        for ($run = 0; $run < 2; ++$run) {
            $decision = $policy->decide($projects, $proposal, $limits);
            self::assertSame($expected, [$decision->refusal, $decision->removals, $decision->directories]);
            self::assertSame($before, serialize([$projects, $proposal, $limits]));
        }
    }
}
