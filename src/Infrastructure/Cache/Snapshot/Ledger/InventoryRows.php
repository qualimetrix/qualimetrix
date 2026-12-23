<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Ledger;

use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Bounds\LedgerFields;

use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Bounds\LedgerLimits;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\Descriptor\ObservationStamp;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\Descriptor\PayloadIdentity;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\InventoryCheck;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\LedgerHeader;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\LedgerInventory;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\ProjectDirectory;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\Publication;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\PublicationClaim;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\Registration;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Maintenance\WorkHeader;

/** Wire order and field positions shared by committed and pending publications. */
final class InventoryRows
{
    /** @return iterable<list<int|string|null>> */
    public static function rows(LedgerInventory $inventory): iterable
    {
        foreach ($inventory->projects as $project) {
            yield ['P', $project->key, $project->inode];
        }
        foreach ($inventory->records as $record) {
            yield self::publicationRow('C', $record);
        }
        foreach ($inventory->reservations as $reservation) {
            $claim = $reservation->claim;
            yield [
                'R', $reservation->transaction, $claim->project, $claim->category,
                $reservation->maximum, $claim->pin, $reservation->inode, $reservation->phase,
            ];
            if ($reservation->intent !== null) {
                yield self::publicationRow('I', $reservation->intent);
            }
        }
    }

    /** @return list<int|string|null> */
    private static function publicationRow(string $tag, Publication $record): array
    {
        $claim = $record->claim;
        $stamp = $record->observation;

        return [
            $tag, $claim->project, $record->order, $record->inode, $claim->category, $record->payload->length,
            $record->epoch, $stamp->scope, $stamp->compatibility, $record->payload->digest, $record->payload->snapshot,
            $stamp->roster, $stamp->configuration, $stamp->start, $stamp->end, $stamp->schema, $claim->pin,
        ];
    }

    /** @return array{int, int, int} */
    public static function counts(LedgerHeader $header, mixed $projects, mixed $records, mixed $reservations, ?WorkHeader $work): array
    {
        $p = LedgerFields::number($projects, 0, LedgerLimits::PROJECTS);
        $c = LedgerFields::number($records, 0, LedgerLimits::RECORDS);
        $r = LedgerFields::number($reservations, 0, LedgerLimits::RESERVATIONS);
        $work?->verify($header, $p, $c, $r);
        $unassigned = $r - (int) ($work?->attemptProject() !== null);
        if ($p > $header->transactions || $c > $header->orders || $c + $r > $header->transactions
            || ($p === 0 && $c + $r > 0) || $header->orders + $unassigned > $header->transactions) {
            throw new InvalidLedger();
        }

        return [$p, $c, $r];
    }

    /** @return list<ProjectDirectory> */
    public static function projects(LedgerReader $reader, InventoryCheck $check, int $count): array
    {
        $projects = [];
        $last = '';
        for ($i = 0; $i < $count; ++$i) {
            $row = $reader->read('P', 3);
            $project = new ProjectDirectory($row[1], $row[2]);
            if (strcmp($last, $project->key) >= 0) {
                throw new InvalidLedger();
            }
            $check->project($project);
            $projects[] = $project;
            $last = $project->key;
        }

        return $projects;
    }

    /** @return list<Publication> */
    public static function records(LedgerReader $reader, InventoryCheck $check, int $count): array
    {
        $records = [];
        for ($i = 0; $i < $count; ++$i) {
            $record = self::publication($reader, 'C');
            $check->record($record);
            $records[] = $record;
        }

        return $records;
    }

    /** @return list<Registration> */
    public static function reservations(LedgerReader $reader, InventoryCheck $check, int $count): array
    {
        $reservations = [];
        for ($i = 0; $i < $count; ++$i) {
            $row = $reader->read('R', 8);
            $claim = new PublicationClaim($row[2], $row[3], $row[5]);
            $registration = new Registration($claim, $row[1], $row[4], $row[6]);
            $check->register($registration);
            if ($row[7] === 'attempting') {
                $check->beginAttempt($registration);
                $candidate = self::publication($reader, 'I');
                $check->intent($candidate);
                $registration = new Registration($claim, $row[1], $row[4], $row[6], $candidate);
            }
            if ($registration->phase !== $row[7]) {
                throw new InvalidLedger();
            }
            $reservations[] = $registration;
        }

        return $reservations;
    }

    private static function publication(LedgerReader $reader, string $tag): Publication
    {
        $row = $reader->read($tag, 17);

        return new Publication(
            new PublicationClaim($row[1], $row[4], $row[16]),
            new ObservationStamp($row[7], $row[8], $row[11], $row[12], $row[13], $row[14], $row[15]),
            new PayloadIdentity($row[5], $row[9], $row[10]),
            $row[2],
            $row[3],
            $row[6],
        );
    }
}
