<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Ledger;

use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\InventoryCheck;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\LedgerFields;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\LedgerHeader;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\LedgerInventory;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\ObservationStamp;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\PayloadIdentity;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\ProjectDirectory;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\Publication;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\PublicationClaim;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\Registration;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Maintenance\WorkHeader;

/** Detached inventory only. The caller must bound physical reads and independently verify EOF. */
final class LedgerCodec
{
    private const string MAGIC = 'qmx-ledger-v2';

    /** @return iterable<string> */
    public static function encode(LedgerInventory $inventory): iterable
    {
        $digest = hash_init('sha256');
        foreach (self::rows($inventory) as $row) {
            $line = json_encode($row, \JSON_THROW_ON_ERROR) . "\n";
            hash_update($digest, $line);
            yield $line;
        }
        yield json_encode(['end', hash_final($digest)], \JSON_THROW_ON_ERROR) . "\n";
    }

    /** @return iterable<list<int|string|list<int|string>|null>> */
    private static function rows(LedgerInventory $inventory): iterable
    {
        $header = $inventory->header;
        $row = [
            self::MAGIC, $header->generation, $header->revision, $header->transactions, $header->orders,
            \count($inventory->projects), \count($inventory->records), \count($inventory->reservations),
        ];
        $work = $inventory->work;
        if ($work !== null) {
            $row[] = [$work->phase, $work->publisher, $work->order, \count($work->files), \count($work->directories)];
        }
        yield $row;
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
        if ($work !== null) {
            yield from WorkRows::rows($work);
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

    /** @param iterable<mixed> $lines */
    public static function decode(iterable $lines, string $expectedGeneration): LedgerInventory
    {
        $reader = new LedgerReader($lines);
        $row = $reader->read(self::MAGIC, 8, 9);
        $header = new LedgerHeader($row[1], $row[2], $row[3], $row[4]);
        if ($header->generation !== $expectedGeneration) {
            throw new InvalidLedger();
        }
        $p = LedgerFields::number($row[5], 0, LedgerLimits::PROJECTS);
        $c = LedgerFields::number($row[6], 0, LedgerLimits::RECORDS);
        $r = LedgerFields::number($row[7], 0, LedgerLimits::RESERVATIONS);
        $work = \count($row) === 9 ? WorkRows::header($row[8]) : null;
        self::verifyCounts($header, $p, $c, $r, $work);
        $check = new InventoryCheck($header, $work);
        $projects = self::projects($reader, $check, $p);
        $records = self::records($reader, $check, $c);
        $reservations = self::reservations($reader, $check, $r, $work);
        $victims = $check->finish($c, $r);
        $decision = $work !== null && $victims !== null ? WorkRows::read($reader, $work, $victims) : null;
        unset($check, $victims);
        $inventory = new LedgerInventory($header, $projects, $records, $reservations, $decision);
        $reader->finish();

        return $inventory;
    }

    private static function verifyCounts(LedgerHeader $header, int $p, int $c, int $r, ?WorkHeader $work): void
    {
        $work?->verify($header, $p, $c, $r);
        $unassigned = $r - (int) ($work?->phase === 'before');
        if ($p > $header->transactions || $c > $header->orders || $c + $r > $header->transactions
            || ($p === 0 && $c + $r > 0) || $header->orders + $unassigned > $header->transactions) {
            throw new InvalidLedger();
        }
    }

    /** @return list<ProjectDirectory> */
    private static function projects(LedgerReader $reader, InventoryCheck $check, int $count): array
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
    private static function records(LedgerReader $reader, InventoryCheck $check, int $count): array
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
    private static function reservations(LedgerReader $reader, InventoryCheck $check, int $count, ?WorkHeader $work): array
    {
        $reservations = [];
        for ($i = 0; $i < $count; ++$i) {
            $row = $reader->read('R', 8);
            $claim = new PublicationClaim($row[2], $row[3], $row[5]);
            $registration = new Registration($claim, $row[1], $row[4], $row[6]);
            $check->register($registration);
            if ($row[7] === 'attempting') {
                if ($work?->phase !== 'before' || $work->publisher !== $claim->project) {
                    throw new InvalidLedger();
                }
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
