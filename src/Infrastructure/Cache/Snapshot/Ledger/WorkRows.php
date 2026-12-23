<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Ledger;

use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Maintenance\PublicationWork;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Maintenance\VictimCheck;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Maintenance\WorkHeader;

/** Read the decision in policy order and reject a bad reference before advancing. */
final class WorkRows
{
    public static function header(mixed $row): WorkHeader
    {
        if (!\is_array($row) || !array_is_list($row) || \count($row) !== 5) {
            throw new InvalidLedger();
        }

        return new WorkHeader(...$row);
    }

    /** @return iterable<list<int|string>> */
    public static function rows(PublicationWork $work): iterable
    {
        foreach ($work->files as [$project, $order]) {
            yield ['F', $project, $order];
        }
        foreach ($work->directories as $project) {
            yield ['D', $project];
        }
    }

    public static function read(LedgerReader $reader, WorkHeader $work, VictimCheck $check): PublicationWork
    {
        $files = $directories = [];
        for ($i = 0; $i < $work->files; ++$i) {
            $row = $reader->read('F', 3);
            $files[] = $check->file($row[1], $row[2]);
        }
        for ($i = 0; $i < $work->directories; ++$i) {
            $directories[] = $check->directory($reader->read('D', 2)[1]);
        }

        return new PublicationWork($work->phase, $work->publisher, $work->order, $files, $directories);
    }
}
