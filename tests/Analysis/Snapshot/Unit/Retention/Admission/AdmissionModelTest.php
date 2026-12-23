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

/**
 * Small, valid inventories only. Recount surviving charges after every choice.
 *
 * @phpstan-type Charge array{key: string, bytes: int, protected: bool, victim: ?Record}
 */
#[CoversClass(Admission::class)]
final class AdmissionModelTest extends TestCase
{
    #[Test]
    public function itAgreesWithRecountingAcrossSmallPopulations(): void
    {
        $project = new Budget(3, 5, 1, 2);
        $root = new Budget(4, 6, 2, 3);
        foreach (HistoryCategory::cases() as $existing) {
            foreach ([[], [new Reservation(HistoryCategory::Automatic, 2)], [new Reservation(HistoryCategory::Pin, 1)]] as $pending) {
                $projects = [
                    new ProjectUsage('10', [self::record(7, 0, 2, $existing), self::record(2, 4)], $pending),
                    new ProjectUsage('2', [self::record(1, 4), self::record(5, 1, 2)]),
                ];
                foreach (['10', '2', 'X'] as $key) {
                    foreach (HistoryCategory::cases() as $category) {
                        foreach ([1, 3] as $bytes) {
                            $proposal = new Proposal($key, self::record(8, 0, $bytes, $category));
                            foreach ([2, 3] as $slots) {
                                self::compare($projects, $proposal, new Limits($project, $root, $slots, 1, 3));
                            }
                        }
                    }
                }
            }
        }
    }

    #[Test]
    public function itAgreesOnCleanupTransitionsAndBothPublisherPresentations(): void
    {
        $budget = new Budget(3, 4, 1, 2);
        $limits = new Limits($budget, $budget, 2, 1, 2);
        $proposal = new Proposal('C', self::record(1, 0, 2));
        $cleaning = new ProjectUsage('A', [self::record(1, 1)], reclaimable: false);
        $b = new ProjectUsage('B', [self::record(1, 2)]);
        foreach ([[], [new ProjectUsage('C')]] as $publisher) {
            self::compare([$cleaning, $b, ...$publisher], $proposal, $limits);
            self::compare([$cleaning, new ProjectUsage('B', reclaimable: false), ...$publisher], $proposal, $limits);
            self::compare([new ProjectUsage('A', reservations: [new Reservation(HistoryCategory::Pin, 2)]), ...$publisher], $proposal, $limits);
            $committed = new ProjectUsage('A', [self::record(1, 0, 2, HistoryCategory::Pin)], reclaimable: false);
            self::compare([$committed, ...$publisher], $proposal, $limits);
        }
    }

    #[Test]
    public function itAgreesWhenTrimPrecedesAnOlderPressureVictim(): void
    {
        $records = [self::record(1, 0, scope: 'X')];
        foreach (range(2, 6) as $order) {
            $records[] = self::record($order, 0);
        }
        $budget = new Budget(6, 6, 0, 0);
        self::compare([new ProjectUsage('A', $records)], new Proposal('A', self::record(7, 0, 2)), new Limits($budget, $budget, 1, 0, 2));
    }

    private static function record(
        int $order,
        int $time,
        int $bytes = 1,
        HistoryCategory $category = HistoryCategory::Automatic,
        string $scope = 'Y',
    ): Record {
        return new Record(new HistoryEntry($order, $scope, $category, $time), $bytes);
    }

    /** @param list<ProjectUsage> $projects */
    private static function compare(array $projects, Proposal $proposal, Limits $limits): void
    {
        $actual = (new Admission())->decide($projects, $proposal, $limits);
        // All committed populations in this model fit before pending charges.
        self::assertEquals($actual, (new Admission())->admit($projects, $proposal, $limits));
        self::assertSame(
            self::decide($projects, $proposal, $limits),
            [$actual->refusal, $actual->removals, $actual->directories],
            var_export([$projects, $proposal, $limits], true),
        );
    }

    /**
     * @param list<ProjectUsage> $projects
     *
     * @return array{?Refusal, list<array{string, int}>, list<string>}
     */
    private static function decide(array $projects, Proposal $proposal, Limits $limits): array
    {
        if ($proposal->record->bytes > $limits->maxRecordBytes) {
            return [Refusal::RecordSize, [], []];
        }
        $publisher = $proposal->project;
        $charges = [self::charge($publisher, $proposal->record, false)];
        $keys = [$publisher];
        $slots = [];
        foreach ($projects as $project) {
            $key = $project->key;
            $keys[] = $key;
            $canDrop = $key !== $publisher && $project->reclaimable && $project->reservations === [];
            $records = $project->records;
            usort($records, static fn(Record $a, Record $b): int => $a->entry->order <=> $b->entry->order);
            foreach ($records as $record) {
                $charges[] = self::charge($key, $record, true);
                $canDrop = $canDrop && $record->entry->category === HistoryCategory::Automatic;
            }
            foreach ($project->reservations as $pending) {
                $charges[] = [
                    'key' => $key,
                    'bytes' => $pending->bytes,
                    'protected' => $pending->category !== HistoryCategory::Automatic,
                    'victim' => null,
                ];
            }
            if ($canDrop) {
                $slots[] = [$records === [] ? -1 : $records[array_key_last($records)]->entry->publishedAt, $key];
            }
        }
        $protected = array_filter($charges, static fn(array $charge): bool => $charge['protected']);
        foreach (array_unique($keys) as $key) {
            if (self::exceeds($protected, $limits->project, $key, true)) {
                return [Refusal::ProtectedProject, [], []];
            }
        }
        if (self::exceeds($protected, $limits->root, null, true)) {
            return [Refusal::ProtectedRoot, [], []];
        }
        if (\count(array_unique(array_column($protected, 'key'))) > $limits->protectedDirectories) {
            return [Refusal::ProtectedDirectories, [], []];
        }

        $removed = [];
        $directories = [];
        if ($proposal->record->entry->category === HistoryCategory::Automatic) {
            $scopes = [$proposal->record->entry->scope];
            foreach (array_reverse($charges, true) as $index => $charge) {
                if ($charge['key'] !== $publisher || $charge['victim'] === null) {
                    continue;
                }
                $entry = $charge['victim']->entry;
                $scopes[] = $entry->scope;
                if (array_count_values($scopes)[$entry->scope] > 5) {
                    $removed[] = [$publisher, $entry->order];
                    unset($charges[$index]);
                }
            }
            $removed = array_reverse($removed);
        }
        while (self::exceeds($charges, $limits->project, $publisher)) {
            $first = self::first($charges, $publisher);
            if ($first === null) {
                return [Refusal::ProjectPressure, [], []];
            }
            [$index, $record] = $first;
            $removed[] = [$publisher, $record->entry->order];
            unset($charges[$index]);
        }
        usort($slots, static fn(array $a, array $b): int => $a[0] === $b[0] ? strcmp($a[1], $b[1]) : $a[0] <=> $b[0]);
        $needed = max(0, \count(array_unique($keys)) - $limits->directories);
        if ($needed > \count($slots)) {
            return [Refusal::DirectoryPressure, [], []];
        }
        foreach (\array_slice($slots, 0, $needed) as [, $key]) {
            $directories[] = $key;
            while (($first = self::first($charges, $key)) !== null) {
                [$index, $record] = $first;
                $removed[] = [$key, $record->entry->order];
                unset($charges[$index]);
            }
        }
        while (self::exceeds($charges, $limits->root, null)) {
            $heads = [];
            foreach (array_unique($keys) as $key) {
                $first = self::first($charges, $key);
                if ($first !== null) {
                    [$index, $record] = $first;
                    $heads[] = [$record->entry->publishedAt, $key, $index, $record->entry->order];
                }
            }
            if ($heads === []) {
                return [Refusal::RootPressure, [], []];
            }
            usort($heads, static fn(array $a, array $b): int => $a[0] === $b[0] ? strcmp($a[1], $b[1]) : $a[0] <=> $b[0]);
            [, $key, $index, $order] = $heads[0];
            $removed[] = [$key, $order];
            unset($charges[$index]);
        }

        return [null, $removed, $directories];
    }

    /** @return Charge */
    private static function charge(string $key, Record $record, bool $existing): array
    {
        $protected = $record->entry->category !== HistoryCategory::Automatic;

        return [
            'key' => $key,
            'bytes' => $record->bytes,
            'protected' => $protected,
            'victim' => $existing && !$protected ? $record : null,
        ];
    }

    /**
     * @param array<int, Charge> $charges
     *
     * @return array{int, Record}|null
     */
    private static function first(array $charges, string $key): ?array
    {
        foreach ($charges as $index => $charge) {
            if ($charge['key'] === $key && $charge['victim'] !== null) {
                return [$index, $charge['victim']];
            }
        }

        return null;
    }

    /** @param array<int, Charge> $charges */
    private static function exceeds(array $charges, Budget $budget, ?string $key, bool $protected = false): bool
    {
        if ($key !== null) {
            $charges = array_filter($charges, static fn(array $charge): bool => $charge['key'] === $key);
        }

        return \count($charges) > ($protected ? $budget->protectedEntries : $budget->entries)
            || array_sum(array_column($charges, 'bytes')) > ($protected ? $budget->protectedBytes : $budget->bytes);
    }
}
