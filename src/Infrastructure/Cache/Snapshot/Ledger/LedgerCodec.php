<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Ledger;

use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\InventoryCheck;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\LedgerHeader;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\LedgerInventory;

/** Detached inventory only. The caller must bound physical reads and independently verify EOF. */
final class LedgerCodec
{
    private const string MAGIC = 'qmx-ledger-v2';

    public static function initial(string $generation): string
    {
        $empty = new LedgerInventory(new LedgerHeader($generation, 0, 0, 0), [], [], []);

        return implode('', iterator_to_array(self::encode($empty), false));
    }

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
        yield from InventoryRows::rows($inventory);
        if ($work !== null) {
            yield from WorkRows::rows($work);
        }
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
        $work = \count($row) === 9 ? WorkRows::header($row[8]) : null;
        [$p, $c, $r] = InventoryRows::counts($header, $row[5], $row[6], $row[7], $work);
        $check = new InventoryCheck($header, $work);
        $projects = InventoryRows::projects($reader, $check, $p);
        $check->finishProjects();
        $records = InventoryRows::records($reader, $check, $c);
        $check->finishRecords();
        $reservations = InventoryRows::reservations($reader, $check, $r);
        $victims = $check->finish($c, $r);
        $decision = $work !== null && $victims !== null ? WorkRows::read($reader, $work, $victims) : null;
        unset($check, $victims);
        $inventory = new LedgerInventory($header, $projects, $records, $reservations, $decision);
        $reader->finish();

        return $inventory;
    }
}
