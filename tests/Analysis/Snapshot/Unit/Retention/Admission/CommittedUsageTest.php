<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Snapshot\Unit\Retention\Admission;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\Capacity\Budget;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\Capacity\Limits;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\Decision;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\History\HistoryCategory;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\History\HistoryEntry;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\ProjectUsage;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\Proposal;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\Refusal;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\Usage\Record;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\Usage\Reservation;
use Qualimetrix\Analysis\Snapshot\Retention\Admission\Admission;

#[CoversClass(Admission::class)]
final class CommittedUsageTest extends TestCase
{
    /** @return iterable<string, array{Limits, bool, HistoryCategory, int}> */
    public static function excess(): iterable
    {
        $auto = HistoryCategory::Automatic;
        $pin = HistoryCategory::Pin;
        $large = new Budget(6, 12, 4, 8);
        $entries = new Budget(1, 8, 0, 0);
        $bytes = new Budget(4, 3, 0, 0);
        $protectedEntries = new Budget(4, 8, 1, 4);
        $protectedBytes = new Budget(4, 8, 2, 3);
        yield 'record' => [new Limits($large, $large, 3, 2, 2), false, $auto, 3];
        yield 'project entries' => [new Limits($entries, $large, 3, 2, 2), false, $auto, 2];
        yield 'project bytes' => [new Limits($bytes, $large, 3, 2, 2), false, $auto, 2];
        yield 'project protected entries' => [new Limits($protectedEntries, $large, 3, 2, 2), false, $pin, 2];
        yield 'project protected bytes' => [new Limits($protectedBytes, $large, 3, 2, 2), false, $pin, 2];
        yield 'root entries' => [new Limits($entries, $entries, 3, 2, 2), true, $auto, 2];
        yield 'root bytes' => [new Limits($bytes, $bytes, 3, 2, 2), true, $auto, 2];
        yield 'root protected entries' => [new Limits($protectedEntries, $protectedEntries, 3, 2, 2), true, $pin, 2];
        yield 'root protected bytes' => [new Limits($protectedBytes, $protectedBytes, 3, 2, 2), true, $pin, 2];
        yield 'occupied directories' => [new Limits($large, $large, 1, 0, 2), true, $auto, 2];
        yield 'protected directories' => [new Limits($large, $large, 3, 1, 2), true, $pin, 2];
    }

    #[Test]
    #[DataProvider('excess')]
    public function itSeparatesPriorExcessFromPendingPressure(Limits $limits, bool $split, HistoryCategory $category, int $bytes): void
    {
        $first = new Record(new HistoryEntry(1, 's', $category, 1), 2);
        $second = new Record(new HistoryEntry(2, 's', $category, 2), $bytes);
        $pending = new Reservation($category, $bytes);
        $proposal = new Proposal('C', new Record(new HistoryEntry(3, 's', HistoryCategory::Automatic, 3), 1));
        $committed = $split
            ? [new ProjectUsage('A', [$first]), new ProjectUsage('B', [$second])]
            : [new ProjectUsage('A', [$first, $second])];
        $reserved = $split
            ? [new ProjectUsage('A', [$first]), new ProjectUsage('B', reservations: [$pending])]
            : [new ProjectUsage('A', [$first], [$pending])];

        $policy = new Admission();
        self::assertEquals(Decision::refused(Refusal::Unreconciled), $policy->admit($committed, $proposal, $limits));
        self::assertEquals($policy->decide($reserved, $proposal, $limits), $policy->admit($reserved, $proposal, $limits));
    }

    #[Test]
    public function itCountsOneProtectedDirectoryAndChecksPriorExcessBeforeProposalSize(): void
    {
        $budget = new Budget(3, 6, 2, 4);
        $limits = new Limits($budget, $budget, 2, 1, 2);
        $pin = new Record(new HistoryEntry(1, 's', HistoryCategory::Pin, 1), 2);
        $explicit = new Record(new HistoryEntry(2, 's', HistoryCategory::Explicit, 2), 2);
        $projects = [new ProjectUsage('A', [$pin, $explicit]), new ProjectUsage('B'), new ProjectUsage('C')];
        $proposal = new Proposal('B', new Record(new HistoryEntry(1, 's', HistoryCategory::Automatic, 1), 3));
        $policy = new Admission();
        self::assertSame(Refusal::RecordSize, $policy->admit($projects, $proposal, $limits)->refusal);
        $projects[] = new ProjectUsage('D', [$pin]);
        self::assertEquals(Decision::refused(Refusal::Unreconciled), $policy->admit($projects, $proposal, $limits));
    }
}
