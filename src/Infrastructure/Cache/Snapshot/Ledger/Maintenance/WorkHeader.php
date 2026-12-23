<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Maintenance;

use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Bounds\LedgerFields;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Bounds\LedgerLimits;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\InvalidLedger;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\LedgerHeader;

/** Counts and remaining revision budget are known before reading any victims. */
final readonly class WorkHeader
{
    public string $phase;
    public string $publisher;
    public int $order;
    public int $files;
    public int $directories;

    public function __construct(mixed $phase, mixed $publisher, mixed $order, mixed $files, mixed $directories)
    {
        if (!\in_array($phase, ['before', 'files', 'directories'], true)) {
            throw new InvalidLedger();
        }
        $this->phase = $phase;
        $this->publisher = LedgerFields::hex($publisher);
        $this->order = LedgerFields::number($order, 1, LedgerFields::MAX_TRANSACTION);
        $this->files = LedgerFields::number($files, 0, LedgerLimits::RECORDS - 1);
        $this->directories = LedgerFields::number($directories, 0, LedgerLimits::PROJECTS - 1);
        if ($phase !== 'before' && $this->files + $this->directories === 0) {
            throw new InvalidLedger();
        }
        if ($phase === 'directories' && $this->files !== 0) {
            throw new InvalidLedger();
        }
    }

    public function attemptProject(): ?string
    {
        return $this->phase === 'before' ? $this->publisher : null;
    }

    public function verify(LedgerHeader $header, int $projects, int $records, int $reservations): void
    {
        if ($this->order !== $header->orders || $this->directories >= $projects || $this->files > $records) {
            throw new InvalidLedger();
        }
        if ($this->phase === 'before') {
            $this->verifyPending($records, $reservations);
        } elseif ($this->files >= $records || $reservations >= LedgerLimits::RESERVATIONS) {
            throw new InvalidLedger();
        }
        $this->verifyRevision($header);
    }

    private function verifyPending(int $records, int $reservations): void
    {
        if ($records >= LedgerLimits::RECORDS || $records >= $this->order || $reservations === 0) {
            throw new InvalidLedger();
        }
    }

    /** Confirmations still needed after the image containing this header is published. */
    public function remainingRevisions(): int
    {
        $fileSteps = 1 + (int) ($this->directories > 0);

        return match ($this->phase) {
            'before' => $this->files + $this->directories === 0 ? 1 : 1 + $fileSteps,
            'files' => $fileSteps,
            'directories' => 1,
        };
    }

    private function verifyRevision(LedgerHeader $header): void
    {
        $completed = match ($this->phase) {
            'before' => 0,
            'files' => 1,
            'directories' => 2,
        };
        if ($header->revision < $header->transactions + $header->orders + $completed
            || $header->revision > \PHP_INT_MAX - $this->remainingRevisions()) {
            throw new InvalidLedger();
        }
    }
}
