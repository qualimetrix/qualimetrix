<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Snapshot\Unit\Retention\Admission;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\Capacity\Budget;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\Capacity\Limits;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\History\HistoryCategory;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\History\HistoryEntry;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\ProjectUsage;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\Proposal;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\Usage\Record;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\Usage\Reservation;
use Qualimetrix\Analysis\Snapshot\Retention\Admission\Admission;
use ReflectionClass;
use ReflectionMethod;

#[CoversClass(Admission::class)]
#[CoversClass(Budget::class)]
#[CoversClass(Limits::class)]
#[CoversClass(ProjectUsage::class)]
#[CoversClass(Proposal::class)]
#[CoversClass(Record::class)]
#[CoversClass(Reservation::class)]
final class AdmissionInputTest extends TestCase
{
    #[Test]
    public function itDetachesValidatedChargesFromCallerReferences(): void
    {
        $record = new Record(new HistoryEntry(1, 'x', HistoryCategory::Automatic, 1), 2);
        $reservation = new Reservation(HistoryCategory::Pin, 3);
        $original = [$record, $reservation];
        $usage = new ProjectUsage('A', [&$record], [&$reservation]);
        $record = null;
        $reservation = null;

        self::assertSame($original, [$usage->records[0], $usage->reservations[0]]);
    }

    /** @return iterable<string, array{callable(): mixed}> */
    public static function invalidLimits(): iterable
    {
        $budget = new Budget(3, 5, 1, 2);
        yield 'zero entries' => [static fn() => new Budget(0, 5, 0, 0)];
        yield 'zero bytes' => [static fn() => new Budget(1, 0, 0, 0)];
        yield 'negative protected entries' => [static fn() => new Budget(3, 5, -1, 0)];
        yield 'negative protected bytes' => [static fn() => new Budget(3, 5, 0, -1)];
        yield 'no automatic slot' => [static fn() => new Budget(3, 5, 3, 0)];
        yield 'no automatic bytes' => [static fn() => new Budget(3, 5, 0, 5)];
        yield 'negative protected directories' => [static fn() => new Limits($budget, $budget, 1, -1, 1)];
        yield 'zero directories' => [static fn() => new Limits($budget, $budget, 0, 0, 1)];
        yield 'no automatic directory' => [static fn() => new Limits($budget, $budget, 2, 2, 1)];
        yield 'zero record size' => [static fn() => new Limits($budget, $budget, 2, 1, 0)];
        yield 'project automatic margin' => [static fn() => new Limits($budget, new Budget(3, 6, 1, 2), 2, 1, 4)];
        yield 'root automatic margin' => [static fn() => new Limits($budget, new Budget(3, 5, 1, 3), 2, 1, 3)];
        yield 'entry hierarchy' => [static fn() => new Limits(new Budget(4, 5, 1, 2), $budget, 2, 1, 1)];
        yield 'byte hierarchy' => [static fn() => new Limits(new Budget(3, 6, 1, 2), $budget, 2, 1, 1)];
        yield 'protected entry hierarchy' => [static fn() => new Limits(new Budget(3, 5, 2, 2), $budget, 2, 1, 1)];
        yield 'protected byte hierarchy' => [static fn() => new Limits(new Budget(3, 5, 1, 3), $budget, 2, 1, 1)];
    }

    /** @return iterable<string, array{callable(): mixed}> */
    public static function invalidCharges(): iterable
    {
        $entry = new HistoryEntry(1, 's', HistoryCategory::Automatic, 1);
        $record = new Record($entry, 1);
        $pending = new Reservation(HistoryCategory::Pin, 1);
        yield 'empty publisher' => [static fn() => new Proposal('', $record)];
        yield 'empty project' => [static fn() => new ProjectUsage('')];
        yield 'empty record' => [static fn() => new Record($entry, 0)];
        yield 'negative record' => [static fn() => new Record($entry, -1)];
        yield 'empty reservation' => [static fn() => new Reservation(HistoryCategory::Explicit, 0)];
        yield 'negative reservation' => [static fn() => new Reservation(HistoryCategory::Automatic, -1)];

        // Exercise the runtime guards outside the declared list types.
        $usage = new ReflectionClass(ProjectUsage::class);
        yield 'sparse records' => [static fn() => $usage->newInstance('A', [1 => $record])];
        yield 'sparse reservations' => [static fn() => $usage->newInstance('A', [], [1 => $pending])];
        yield 'invalid record tail' => [static fn() => $usage->newInstance('A', [$record, $pending])];
        yield 'invalid reservation tail' => [static fn() => $usage->newInstance('A', [], [$pending, $record])];
    }

    /** @param callable(): mixed $create */
    #[Test]
    #[DataProvider('invalidLimits')]
    #[DataProvider('invalidCharges')]
    public function itRejectsMalformedValues(callable $create): void
    {
        $this->expectException(InvalidArgumentException::class);
        $create();
    }

    /** @return iterable<string, array{array<mixed>, Proposal}> */
    public static function invalidInventories(): iterable
    {
        $entry = new HistoryEntry(3, 's', HistoryCategory::Pin, 0);
        $record = new Record($entry, 1);
        $a = new ProjectUsage('A', [$record]);
        $proposal = new Proposal('B', $record);
        yield 'sparse projects' => [[1 => $a], $proposal];
        yield 'invalid project tail' => [[$a, null], $proposal];
        yield 'duplicate project' => [[$a, new ProjectUsage('A')], $proposal];
        $other = new Record(new HistoryEntry(3, 'other', HistoryCategory::Automatic, 2), 1);
        yield 'duplicate order in another project' => [[new ProjectUsage('A', [$record, $other])], $proposal];
        yield 'equal proposal order' => [[$a], new Proposal('A', $other)];
        yield 'older proposal order' => [[$a], new Proposal('A', new Record(new HistoryEntry(2, 's', HistoryCategory::Automatic, 1), 1))];
        $oversized = new ProjectUsage('A', [new Record($entry, 2)]);
        yield 'invalid tail after excess' => [[$oversized, null], $proposal];
        yield 'duplicate key after excess' => [[$oversized, $a], $proposal];
        yield 'duplicate order after excess' => [[$oversized, new ProjectUsage('C', [$other, $record])], $proposal];
        yield 'stale proposal after excess' => [[$oversized], new Proposal('A', $other)];
        $full = new ProjectUsage('A', [new Record($entry, \PHP_INT_MAX)]);
        yield 'root overflow on proposal' => [[$full], $proposal];
        $pending = new Reservation(HistoryCategory::Automatic, \PHP_INT_MAX);
        yield 'project overflow on proposal' => [[new ProjectUsage('B', reservations: [$pending])], $proposal];
        yield 'root overflow across projects' => [[$a, new ProjectUsage('C', reservations: [$pending])], $proposal];
    }

    /** @param array<mixed> $projects */
    #[Test]
    #[DataProvider('invalidInventories')]
    public function itRejectsAmbiguousOrUnrepresentableUsage(array $projects, Proposal $proposal): void
    {
        $budget = new Budget(4, \PHP_INT_MAX, 3, \PHP_INT_MAX - 1);
        $limits = new Limits($budget, $budget, 4, 3, 1);
        $this->expectException(InvalidArgumentException::class);
        $method = new ReflectionMethod(Admission::class, 'decide');
        $method->invoke(new Admission(), $projects, $proposal, $limits);
    }

    /** @param array<mixed> $projects */
    #[Test]
    #[DataProvider('invalidInventories')]
    public function itValidatesAllUsageBeforeCheckingCommittedLimits(array $projects, Proposal $proposal): void
    {
        $budget = new Budget(4, \PHP_INT_MAX, 3, \PHP_INT_MAX - 1);
        $limits = new Limits($budget, $budget, 4, 3, 1);
        $this->expectException(InvalidArgumentException::class);
        $method = new ReflectionMethod(Admission::class, 'admit');
        $method->invoke(new Admission(), $projects, $proposal, $limits);
    }
}
