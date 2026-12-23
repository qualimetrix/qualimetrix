<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory;

use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Bounds\LedgerLimits;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\InvalidLedger;

/** Immutable successors only. The caller must establish each physical binding and disposition. */
final class ReservationProgress
{
    public static function reserve(LedgerInventory $inventory, PublicationClaim $claim, int $maximum): LedgerInventory
    {
        self::requireQuiet($inventory);
        if (\count($inventory->reservations) >= LedgerLimits::RESERVATIONS || \count($inventory->records) >= LedgerLimits::RECORDS) {
            throw new InvalidLedger();
        }
        $projects = $inventory->projects;
        $new = self::projectIndex($inventory, $claim->project) === null;
        if ($new) {
            if (\count($projects) >= LedgerLimits::PROJECTS) {
                throw new InvalidLedger();
            }
            $projects[] = new ProjectDirectory($claim->project, null);
        }
        self::requireRoom($inventory->header, \count($inventory->reservations) + 1, $new ? 2 : 1);
        $header = $inventory->header->nextTransaction();
        $registration = new Registration($claim, $header->transactions, $maximum, null);

        return new LedgerInventory($header, $projects, $inventory->records, [...$inventory->reservations, $registration]);
    }

    public static function bindDirectory(LedgerInventory $inventory, int $transaction, int $inode): LedgerInventory
    {
        $index = self::bindingIndex($inventory, $transaction, 1);
        $key = $inventory->reservations[$index]->claim->project;
        $projects = $inventory->projects;
        $position = self::projectIndex($inventory, $key) ?? throw new InvalidLedger();
        if ($projects[$position]->inode !== null) {
            throw new InvalidLedger();
        }
        $projects[$position] = new ProjectDirectory($key, $inode);

        return new LedgerInventory($inventory->header->advance(), $projects, $inventory->records, $inventory->reservations);
    }

    public static function bindStage(LedgerInventory $inventory, int $transaction, int $inode): LedgerInventory
    {
        $index = self::bindingIndex($inventory, $transaction, 0);
        $pending = $inventory->reservations;
        $row = $pending[$index];
        $pending[$index] = new Registration($row->claim, $transaction, $row->maximum, $inode);

        // InventoryCheck requires a bound project for every bound stage.
        return new LedgerInventory($inventory->header->advance(), $inventory->projects, $inventory->records, $pending);
    }

    /** Requires independently proven nonpublication and complete cleanup of this transaction. */
    public static function confirmAbort(LedgerInventory $inventory, int $transaction): LedgerInventory
    {
        $pending = $inventory->reservations;
        $index = self::reservationIndex($inventory, $transaction);
        $row = $pending[$index];
        if ($inventory->work !== null && $row->intent === null) {
            throw new InvalidLedger();
        }
        unset($pending[$index]);
        $projects = $inventory->projects;
        $position = self::projectIndex($inventory, $row->claim->project) ?? throw new InvalidLedger();
        if ($projects[$position]->inode === null) {
            unset($projects[$position]);
        }

        return new LedgerInventory($inventory->header->advance(), array_values($projects), $inventory->records, array_values($pending));
    }

    private static function bindingIndex(LedgerInventory $inventory, int $transaction, int $remainingBindings): int
    {
        self::requireQuiet($inventory, $transaction);
        $index = self::reservationIndex($inventory, $transaction);
        if ($inventory->reservations[$index]->phase !== 'reserved') {
            throw new InvalidLedger();
        }
        self::requireRoom($inventory->header, \count($inventory->reservations), $remainingBindings);

        return $index;
    }

    private static function requireQuiet(LedgerInventory $inventory, ?int $target = null): void
    {
        if ($inventory->work !== null) {
            throw new InvalidLedger();
        }
        foreach ($inventory->reservations as $row) {
            if ($row->transaction !== $target && $row->phase !== 'bound') {
                throw new InvalidLedger();
            }
        }
    }

    private static function requireRoom(LedgerHeader $current, int $pending, int $bindings): void
    {
        // This change, remaining bindings, one abort per claim, and four steps instead of one for a publisher.
        if ($current->revision > \PHP_INT_MAX - 1 - $pending - $bindings - 3) {
            throw new InvalidLedger();
        }
    }

    private static function projectIndex(LedgerInventory $inventory, string $key): ?int
    {
        foreach ($inventory->projects as $index => $project) {
            if ($project->key === $key) {
                return $index;
            }
        }

        return null;
    }

    private static function reservationIndex(LedgerInventory $inventory, int $transaction): int
    {
        foreach ($inventory->reservations as $index => $reservation) {
            if ($reservation->transaction === $transaction) {
                return $index;
            }
        }

        throw new InvalidLedger();
    }
}
