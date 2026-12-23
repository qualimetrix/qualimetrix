<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Catalog;

use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\LedgerInventory;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\Registration;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootFailure;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootRefusal;

/** Expected names come only from the validated ledger, never from a directory entry. */
final class ProjectContents
{
    /** @var array<string, array{int, int, int, int}> inode, minimum and maximum length, links */
    private array $files = [];

    private function __construct(public readonly string $key, public readonly int $inode) {}

    /** @return array{self, Registration} */
    public static function reservation(LedgerInventory $inventory, int $transaction): array
    {
        foreach ($inventory->reservations as $row) {
            if ($row->transaction !== $transaction || $row->inode === null) {
                continue;
            }
            foreach ($inventory->projects as $project) {
                if ($project->key === $row->claim->project && $project->inode !== null) {
                    return [new self($project->key, $project->inode), $row];
                }
            }
        }

        throw new RootFailure(RootRefusal::Incomplete);
    }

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
        if ($inventory->work !== null) {
            throw new RootFailure(RootRefusal::Incomplete);
        }

        return self::staging($inventory, $controls, 0);
    }

    /**
     * @param list<int> $controls
     *
     * @return array<string, self>
     */
    public static function staging(LedgerInventory $inventory, array $controls, int $length): array
    {
        if (\count($inventory->reservations) > 1) {
            throw new RootFailure(RootRefusal::Incomplete);
        }
        $projects = [];
        foreach ($inventory->projects as $project) {
            if ($project->inode !== null) {
                $projects[$project->key] = new self($project->key, self::bound($project->inode, $controls));
            }
        }
        self::addRecords($projects, $inventory, $controls);
        foreach ($inventory->reservations as $row) {
            if ($row->inode !== null) {
                $project = $projects[$row->claim->project];
                $project->files[$row->leaf] = [self::bound($row->inode, $controls), $length, $length, 1];
            }
        }

        return self::sorted($projects);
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

        return self::collect($inventory, $controls, null);
    }

    /**
     * @param list<int> $controls
     *
     * @return array<string, self>
     */
    public static function linked(LedgerInventory $inventory, array $controls, int $links): array
    {
        if ($inventory->work?->phase !== 'before' || !\in_array($links, [1, 2], true)) {
            throw new RootFailure(RootRefusal::Unsafe);
        }

        return self::collect($inventory, $controls, $links);
    }

    /**
     * @param list<int> $controls
     *
     * @return array<string, self>
     */
    private static function collect(LedgerInventory $inventory, array $controls, ?int $links): array
    {
        $projects = [];
        foreach ($inventory->projects as $project) {
            $projects[$project->key] = new self($project->key, self::bound($project->inode, $controls));
        }
        self::addRecords($projects, $inventory, $controls);
        foreach ($inventory->reservations as $reservation) {
            $project = $projects[$reservation->claim->project];
            $inode = self::bound($reservation->inode, $controls);
            if ($reservation->intent === null || $links === null) {
                $project->files[$reservation->leaf] = [$inode, 0, $reservation->maximum, 1];
                continue;
            }
            $payload = $reservation->intent->payload;
            $facts = [$inode, $payload->length, $payload->length, $links];
            $project->files[$payload->snapshot] = $facts;
            if ($links === 2) {
                $project->files[$reservation->leaf] = $facts;
            }
        }
        return self::sorted($projects);
    }

    /**
     * @param array<string, self> $projects
     * @param list<int> $controls
     */
    private static function addRecords(array $projects, LedgerInventory $inventory, array $controls): void
    {
        foreach ($inventory->records as $record) {
            $payload = $record->payload;
            $projects[$record->claim->project]->files[$payload->snapshot] = [
                self::bound($record->inode, $controls), $payload->length, $payload->length, 1,
            ];
        }
    }

    /**
     * @param array<string, self> $projects
     *
     * @return array<string, self>
     */
    private static function sorted(array $projects): array
    {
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

    /** @return array<string, array{int, int, int, int}> */
    public function files(): array
    {
        return $this->files;
    }
}
