<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory;

use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Bounds\LedgerFields;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Bounds\LedgerLimits;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\InvalidLedger;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\Descriptor\PayloadIdentity;

/** Immutable successors only. The caller must establish each physical binding and disposition. */
final class ReservationProgress
{
    public static function reserve(LedgerInventory $inventory, PublicationClaim $claim, int $maximum): LedgerInventory
    {
        return self::tryReserve($inventory, $claim, $maximum) ?? throw new InvalidLedger();
    }

    /** Only exhausted row or counter capacity returns null. */
    public static function tryReserve(LedgerInventory $inventory, PublicationClaim $claim, int $maximum): ?LedgerInventory
    {
        self::requireQuiet($inventory);
        LedgerFields::number($maximum, 1, PayloadIdentity::MAX_BYTES);
        $pending = \count($inventory->reservations);
        if ($pending >= LedgerLimits::RESERVATIONS || \count($inventory->records) >= LedgerLimits::RECORDS
            || $inventory->header->transactions >= LedgerFields::MAX_TRANSACTION) {
            return null;
        }
        $projects = $inventory->projects;
        $new = self::projectIndex($inventory, $claim->project) === null;
        if (($new && \count($projects) >= LedgerLimits::PROJECTS) || !self::hasRoom($inventory->header, $pending + 1, $new ? 2 : 1)) {
            return null;
        }
        if ($new) {
            $projects[] = new ProjectDirectory($claim->project, null);
        }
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
        if ($inventory->reservations[$index]->phase !== 'reserved'
            || !self::hasRoom($inventory->header, \count($inventory->reservations), $remainingBindings)) {
            throw new InvalidLedger();
        }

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

    private static function hasRoom(LedgerHeader $current, int $pending, int $bindings): bool
    {
        // This change, remaining bindings, one abort per claim, and four steps instead of one for a publisher.
        return $current->revision <= \PHP_INT_MAX - 1 - $pending - $bindings - 3;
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
