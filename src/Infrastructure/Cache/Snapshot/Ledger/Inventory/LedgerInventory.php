<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory;

use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\InvalidLedger;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\LedgerLimits;

/** Expected names and charges only. Physical storage still needs independent verification. */
final readonly class LedgerInventory
{
    /** @var list<ProjectDirectory> */
    public array $projects;
    /** @var list<Publication> */
    public array $records;
    /** @var list<Registration> */
    public array $reservations;

    /**
     * @param array<mixed> $projects
     * @param array<mixed> $records
     * @param array<mixed> $reservations
     */
    public function __construct(public LedgerHeader $header, array $projects, array $records, array $reservations)
    {
        $check = new InventoryCheck($header);
        $directories = self::copy($projects, ProjectDirectory::class, LedgerLimits::PROJECTS);
        $history = self::copy($records, Publication::class, LedgerLimits::RECORDS);
        $pending = self::copy($reservations, Registration::class, LedgerLimits::RESERVATIONS);
        usort($directories, static fn(ProjectDirectory $a, ProjectDirectory $b): int => strcmp($a->key, $b->key));
        usort($history, static fn(Publication $a, Publication $b): int => $a->order <=> $b->order);
        usort($pending, static fn(Registration $a, Registration $b): int => $a->transaction <=> $b->transaction);
        $check->validate($directories, $history, $pending);
        $this->projects = $directories;
        $this->records = $history;
        $this->reservations = $pending;
    }

    /**
     * @template T of object
     *
     * @param array<mixed> $items
     * @param class-string<T> $type
     *
     * @return list<T>
     */
    private static function copy(array $items, string $type, int $limit): array
    {
        if (\count($items) > $limit || !array_is_list($items)) {
            throw new InvalidLedger();
        }
        $copy = [];
        foreach ($items as $item) {
            if (!$item instanceof $type) {
                throw new InvalidLedger();
            }
            $copy[] = $item;
        }

        return $copy;
    }
}
