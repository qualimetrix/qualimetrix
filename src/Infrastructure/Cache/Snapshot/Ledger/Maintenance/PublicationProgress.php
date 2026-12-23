<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Maintenance;

use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\InvalidLedger;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\LedgerFields;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\LedgerHeader;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\LedgerInventory;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\ProjectDirectory;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\Publication;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\Registration;

/** Pure successors. The caller must independently verify each physical outcome under lock. */
final class PublicationProgress
{
    public static function prepare(LedgerInventory $inventory, int $transaction, Publication $candidate, PublicationWork $work): LedgerInventory
    {
        if ($inventory->work !== null || $work->phase !== 'before' || $inventory->header->orders >= LedgerFields::MAX_TRANSACTION) {
            throw new InvalidLedger();
        }
        $pending = $inventory->reservations;
        foreach ($pending as $index => $reservation) {
            if ($reservation->transaction === $transaction && $reservation->phase === 'bound') {
                $pending[$index] = new Registration($reservation->claim, $transaction, $reservation->maximum, $reservation->inode, $candidate);

                return new LedgerInventory(
                    self::advance($inventory->header, $inventory->header->orders + 1),
                    $inventory->projects,
                    $inventory->records,
                    $pending,
                    $work,
                );
            }
        }

        throw new InvalidLedger();
    }

    public static function confirmPublication(LedgerInventory $inventory): LedgerInventory
    {
        $work = self::requirePhase($inventory, 'before');
        $pending = $inventory->reservations;
        foreach ($pending as $index => $reservation) {
            if ($reservation->intent !== null) {
                unset($pending[$index]);
                $next = $work->files === [] && $work->directories === [] ? null
                    : new PublicationWork('files', $work->publisher, $work->order, $work->files, $work->directories);

                return new LedgerInventory(
                    self::advance($inventory->header),
                    $inventory->projects,
                    [...$inventory->records, $reservation->intent],
                    array_values($pending),
                    $next,
                );
            }
        }

        throw new InvalidLedger();
    }

    public static function confirmFiles(LedgerInventory $inventory): LedgerInventory
    {
        $work = self::requirePhase($inventory, 'files');
        $removed = array_fill_keys(array_column($work->files, 1), true);
        $records = array_filter($inventory->records, static fn(Publication $record): bool => !isset($removed[$record->order]));
        $next = $work->directories === [] ? null : new PublicationWork('directories', $work->publisher, $work->order, [], $work->directories);

        return new LedgerInventory(self::advance($inventory->header), $inventory->projects, array_values($records), $inventory->reservations, $next);
    }

    public static function confirmDirectories(LedgerInventory $inventory): LedgerInventory
    {
        $work = self::requirePhase($inventory, 'directories');
        $removed = array_fill_keys($work->directories, true);
        $projects = array_filter($inventory->projects, static fn(ProjectDirectory $project): bool => !isset($removed[$project->key]));

        return new LedgerInventory(self::advance($inventory->header), array_values($projects), $inventory->records, $inventory->reservations);
    }

    private static function requirePhase(LedgerInventory $inventory, string $phase): PublicationWork
    {
        if ($inventory->work?->phase !== $phase) {
            throw new InvalidLedger();
        }

        return $inventory->work;
    }

    private static function advance(LedgerHeader $header, ?int $order = null): LedgerHeader
    {
        if ($header->revision === \PHP_INT_MAX) {
            throw new InvalidLedger();
        }

        return new LedgerHeader($header->generation, $header->revision + 1, $header->transactions, $order ?? $header->orders);
    }
}
