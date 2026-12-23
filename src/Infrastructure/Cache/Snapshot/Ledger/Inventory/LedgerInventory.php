<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory;

use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Bounds\LedgerLimits;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Maintenance\PublicationWork;

/**
 * Expected names and charges only. Physical storage still needs independent verification.
 *
 * @qmx-threshold coupling.cbo 21 -- Physical observations and pure transitions share the same validated rows and counters, including unresolved publication work.
 */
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
    public function __construct(public LedgerHeader $header, array $projects, array $records, array $reservations, public ?PublicationWork $work = null)
    {
        $directories = LedgerLimits::copy($projects, ProjectDirectory::class, LedgerLimits::PROJECTS);
        $history = LedgerLimits::copy($records, Publication::class, LedgerLimits::RECORDS);
        $pending = LedgerLimits::copy($reservations, Registration::class, LedgerLimits::RESERVATIONS);
        usort($directories, static fn(ProjectDirectory $a, ProjectDirectory $b): int => strcmp($a->key, $b->key));
        usort($history, static fn(Publication $a, Publication $b): int => $a->order <=> $b->order);
        usort($pending, static fn(Registration $a, Registration $b): int => $a->transaction <=> $b->transaction);
        $this->projects = $directories;
        $this->records = $history;
        $this->reservations = $pending;
        $this->verify();
    }

    private function verify(): void
    {
        $work = $this->work;
        $work?->header->verify($this->header, \count($this->projects), \count($this->records), \count($this->reservations));
        $check = new InventoryCheck($this->header, $work?->header);
        $victims = $check->validate($this->projects, $this->records, $this->reservations);
        if ($work !== null) {
            $victims?->verify($work);
        }
    }
}
