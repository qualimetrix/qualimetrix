<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory;

use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\InvalidLedger;

/** One pass over canonical lists, shared by construction and decoding. */
final class InventoryCheck
{
    /** @var array<string, bool> */
    private array $bound = [];
    /** @var array<string, true> */
    private array $occupied = [];
    /** @var array<int, true> */
    private array $inodes = [];
    /** @var array<string, true> */
    private array $pins = [];
    /** @var array<string, true> */
    private array $snapshots = [];
    private int $lastOrder = 0;
    private int $lastTransaction = 0;
    private bool $attempting = false;

    public function __construct(private readonly LedgerHeader $header) {}

    /**
     * @param list<ProjectDirectory> $projects
     * @param list<Publication> $records
     * @param list<Registration> $reservations
     */
    public function validate(array $projects, array $records, array $reservations): void
    {
        foreach ($projects as $project) {
            $this->project($project);
        }
        foreach ($records as $record) {
            $this->record($record);
        }
        foreach ($reservations as $reservation) {
            $this->register($reservation);
            if ($reservation->intent !== null) {
                $this->beginAttempt($reservation);
                $this->intent($reservation->intent);
            }
        }
        $this->checkCounts(\count($records), \count($reservations));
    }

    public function project(ProjectDirectory $project): void
    {
        if (isset($this->bound[$project->key])) {
            throw new InvalidLedger();
        }
        $this->bound[$project->key] = $project->inode !== null;
        $this->claimInode($project->inode);
    }

    public function record(Publication $record): void
    {
        $this->claim($record->claim, $record->inode);
        $this->publication($record);
    }

    private function claimInode(?int $inode): void
    {
        if ($inode === null) {
            return;
        }
        if (isset($this->inodes[$inode])) {
            throw new InvalidLedger();
        }
        $this->inodes[$inode] = true;
    }

    private function claim(PublicationClaim $claim, ?int $inode): void
    {
        $key = $claim->project;
        $bound = $this->bound[$key] ?? throw new InvalidLedger();
        if (!$bound && ($inode !== null || isset($this->occupied[$key]))) {
            throw new InvalidLedger();
        }
        $this->occupied[$key] = true;
        $this->claimInode($inode);
        if ($claim->pin !== null) {
            $pin = $key . ':' . $claim->pin;
            if (isset($this->pins[$pin])) {
                throw new InvalidLedger();
            }
            $this->pins[$pin] = true;
        }
    }

    private function publication(Publication $record): void
    {
        if ($record->order <= $this->lastOrder || $record->order > $this->header->orders
            || isset($this->snapshots[$record->payload->snapshot])) {
            throw new InvalidLedger();
        }
        $this->snapshots[$record->payload->snapshot] = true;
        $this->lastOrder = $record->order;
    }

    public function register(Registration $reservation): void
    {
        if ($reservation->transaction <= $this->lastTransaction || $reservation->transaction > $this->header->transactions) {
            throw new InvalidLedger();
        }
        $this->lastTransaction = $reservation->transaction;
        $this->claim($reservation->claim, $reservation->inode);
    }

    public function beginAttempt(Registration $reservation): void
    {
        if ($this->attempting || $reservation->inode === null || $this->lastOrder >= $this->header->orders) {
            throw new InvalidLedger();
        }
        $this->attempting = true;
    }

    public function intent(Publication $candidate): void
    {
        if ($candidate->order !== $this->header->orders) {
            throw new InvalidLedger();
        }
        $this->publication($candidate);
    }

    private function checkCounts(int $committed, int $reserved): void
    {
        foreach ($this->bound as $key => $bound) {
            if (!$bound && !isset($this->occupied[$key])) {
                throw new InvalidLedger();
            }
        }
        $empty = \count($this->bound) - \count($this->occupied);
        // A deleted order can explain an empty directory; a live unattempted registration cannot have an order.
        $minimum = max($committed + $reserved + $empty, $this->header->orders + $reserved - (int) $this->attempting);
        if ($this->header->transactions < $minimum) {
            throw new InvalidLedger();
        }
    }
}
