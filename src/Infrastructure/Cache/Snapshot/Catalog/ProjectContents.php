<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Catalog;

use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\LedgerInventory;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootFailure;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootRefusal;

/** Expected names come only from the validated ledger, never from a directory entry. */
final class ProjectContents
{
    /** @var array<string, array{int, int, int}> inode, minimum and maximum length */
    private array $files = [];

    private function __construct(public readonly string $key, public readonly int $inode) {}

    /**
     * Only for a single uninterrupted registration. Unbound names must
     * still be created exclusively; never use this to adopt a residue.
     *
     * @param list<int> $controls
     *
     * @return array<string, self>
     */
    public static function registering(LedgerInventory $inventory, array $controls): array
    {
        if ($inventory->records !== [] || $inventory->work !== null || \count($inventory->reservations) > 1) {
            throw new RootFailure(RootRefusal::Incomplete);
        }
        $projects = [];
        foreach ($inventory->projects as $project) {
            if ($project->inode !== null) {
                $projects[$project->key] = new self($project->key, self::bound($project->inode, $controls));
            }
        }
        foreach ($inventory->reservations as $row) {
            if ($row->inode !== null) {
                $projects[$row->claim->project]->files[$row->leaf] = [self::bound($row->inode, $controls), 0, 0];
            }
        }

        return $projects;
    }

    /**
     * @param list<int> $controls
     *
     * @return array<string, self>
     */
    public static function group(LedgerInventory $inventory, array $controls): array
    {
        if ($inventory->work !== null) {
            throw new RootFailure(RootRefusal::Incomplete);
        }
        $projects = [];
        foreach ($inventory->projects as $project) {
            $projects[$project->key] = new self($project->key, self::bound($project->inode, $controls));
        }
        foreach ($inventory->records as $record) {
            $payload = $record->payload;
            $projects[$record->claim->project]->files[$payload->snapshot] = [
                self::bound($record->inode, $controls), $payload->length, $payload->length,
            ];
        }
        foreach ($inventory->reservations as $reservation) {
            $projects[$reservation->claim->project]->files[$reservation->leaf] = [
                self::bound($reservation->inode, $controls), 0, $reservation->maximum,
            ];
        }
        foreach ($projects as $project) {
            ksort($project->files, \SORT_STRING);
        }

        return $projects;
    }

    /** @param list<int> $controls */
    private static function bound(?int $inode, array $controls): int
    {
        if ($inode === null) {
            throw new RootFailure(RootRefusal::Incomplete);
        }
        if (\in_array($inode, $controls, true)) {
            throw new RootFailure(RootRefusal::Unsafe);
        }

        return $inode;
    }

    /** @return array<string, array{int, int, int}> */
    public function files(): array
    {
        return $this->files;
    }
}
