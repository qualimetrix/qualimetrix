<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Publication;

use Qualimetrix\Analysis\Snapshot\Contract\Retention\History\HistoryCategory;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\History\HistoryEntry;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\ProjectUsage;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\Proposal;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\Usage\Record;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\Usage\Reservation;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\InvalidLedger;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\LedgerInventory;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\Publication;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\Registration;

/** Project only quota facts. A sealed candidate replaces its own maximum charge exactly once. */
final readonly class PublicationCharges
{
    /** @param list<ProjectUsage> $projects */
    private function __construct(public array $projects, public Proposal $proposal) {}

    public static function preview(LedgerInventory $inventory, Registration $proposed, string $scope, int $length): self
    {
        if ($inventory->reservations !== [] || $inventory->work !== null || $proposed->phase !== 'reserved'
            || $proposed->transaction !== $inventory->header->transactions + 1) {
            throw new InvalidLedger();
        }
        $claim = $proposed->claim;
        $entry = new HistoryEntry($inventory->header->orders + 1, $scope, self::category($claim->category), time());

        return new self(self::projects($inventory, [], null), new Proposal($claim->project, new Record($entry, $length)));
    }

    public static function bound(LedgerInventory $inventory, int $transaction, Publication $candidate): self
    {
        $pending = [];
        $own = null;
        foreach ($inventory->reservations as $row) {
            if ($row->transaction === $transaction) {
                $own = $row;
                continue;
            }
            $pending[$row->claim->project][] = new Reservation(self::category($row->claim->category), $row->maximum);
        }
        if ($own === null || $candidate->order !== $inventory->header->orders + 1) {
            throw new InvalidLedger();
        }
        $own->verifyCandidate($candidate);

        return new self(
            self::projects($inventory, $pending, $candidate->payload->snapshot),
            new Proposal($candidate->claim->project, self::record($candidate)),
        );
    }

    /**
     * @param array<string, list<Reservation>> $pending
     *
     * @return list<ProjectUsage>
     */
    private static function projects(LedgerInventory $inventory, array $pending, ?string $snapshot): array
    {
        $projects = $records = [];
        foreach ($inventory->records as $record) {
            if ($record->payload->snapshot === $snapshot) {
                throw new InvalidLedger();
            }
            $records[$record->claim->project][] = self::record($record);
        }

        foreach ($inventory->projects as $project) {
            $key = $project->key;
            $projects[] = new ProjectUsage($key, $records[$key] ?? [], $pending[$key] ?? []);
        }

        return $projects;
    }

    private static function record(Publication $record): Record
    {
        $entry = new HistoryEntry(
            $record->order,
            $record->observation->scope,
            self::category($record->claim->category),
            $record->epoch,
        );

        return new Record($entry, $record->payload->length);
    }

    private static function category(string $category): HistoryCategory
    {
        return match ($category) {
            'automatic' => HistoryCategory::Automatic,
            'explicit' => HistoryCategory::Explicit,
            'pin' => HistoryCategory::Pin,
            default => throw new InvalidLedger(),
        };
    }
}
