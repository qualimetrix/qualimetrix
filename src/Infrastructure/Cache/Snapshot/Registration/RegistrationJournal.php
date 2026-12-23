<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Registration;

use InvalidArgumentException;
use Qualimetrix\Core\FileTarget\FileIdentity;
use Qualimetrix\Infrastructure\Cache\Snapshot\Catalog\LockedCatalog;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\Descriptor\PayloadIdentity;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\LedgerInventory;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\PublicationClaim;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\ReservationProgress;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\LedgerCodec;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\ControlFile;

/** Derive and verify each proposed image. Only the session owns the physical stages. */
final class RegistrationJournal
{
    public readonly ReservedProject $project;

    private function __construct(
        private readonly LockedCatalog $catalog,
        public private(set) ControlFile $ledger,
        private LedgerInventory $current,
        private LedgerInventory $next,
    ) {
        $this->project = new ReservedProject($catalog->files->directory, $next);
    }

    /** A valid starting image can still lack room for the proposed registration. */
    public static function open(LockedCatalog $catalog, PublicationClaim $claim, int $maximum): ?self
    {
        $ledger = ControlFile::inspect($catalog->files->directory, 'ledger');
        $current = $catalog->initialRegistration($ledger);
        if ($maximum < 1 || $maximum > PayloadIdentity::MAX_BYTES) {
            throw new InvalidArgumentException('Invalid maximum snapshot size.');
        }
        $next = ReservationProgress::tryReserve($current, $claim, $maximum);

        return $next === null ? null : new self($catalog, $ledger, $current, $next);
    }

    public function bindDirectory(int $inode): void
    {
        $this->next = ReservationProgress::bindDirectory($this->current, $this->project->row->transaction, $inode);
    }

    public function bindStage(int $inode): void
    {
        $this->next = ReservationProgress::bindStage($this->current, $this->project->row->transaction, $inode);
    }

    public function verifyBound(int $inode): void
    {
        $this->catalog->verifyRegistration($this->ledger, $this->current, $this->current);
        $this->project->verifyBound($this->current->reservations[0], $inode);
    }

    public function confirmAbort(): void
    {
        $this->next = ReservationProgress::confirmAbort($this->current, $this->project->row->transaction);
    }

    public function verifyCurrent(): void
    {
        $this->catalog->verifyRegistration($this->ledger, $this->current, $this->next);
    }

    /** @return iterable<string> */
    public function chunks(): iterable
    {
        return LedgerCodec::encode($this->next);
    }

    public function verifySealed(FileIdentity $sealed): void
    {
        $scratch = ControlFile::inspect($this->catalog->files->directory, ControlFile::LEDGER_STAGE, $sealed);
        $this->catalog->verifyRegistration($this->ledger, $this->current, $this->next, $scratch);
    }

    public function accept(FileIdentity $sealed): void
    {
        $published = ControlFile::inspect($this->catalog->files->directory, 'ledger', $sealed);
        $this->catalog->verifyRegistration($published, $this->next, $this->next);
        $this->ledger = $published;
        $this->current = $this->next;
    }
}
