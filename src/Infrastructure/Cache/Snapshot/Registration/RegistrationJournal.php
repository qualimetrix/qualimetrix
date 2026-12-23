<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Registration;

use InvalidArgumentException;
use LogicException;
use Qualimetrix\Core\FileTarget\FileIdentity;
use Qualimetrix\Infrastructure\Cache\Snapshot\Catalog\LockedCatalog;
use Qualimetrix\Infrastructure\Cache\Snapshot\Catalog\PayloadBinding;
use Qualimetrix\Infrastructure\Cache\Snapshot\Catalog\ProjectCheck;
use Qualimetrix\Infrastructure\Cache\Snapshot\Catalog\ProjectContents;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\Descriptor\ObservationStamp;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\Descriptor\PayloadIdentity;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\LedgerInventory;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\Publication;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\PublicationClaim;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\ReservationProgress;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\LedgerCodec;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Maintenance\PublicationProgress;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\ControlFile;

/** Derive and verify each proposed image. Only the session owns the physical stages. */
final class RegistrationJournal
{
    public readonly ReservedProject $project;
    private ?PayloadBinding $binding = null;

    private function __construct(
        public readonly LockedCatalog $catalog,
        public private(set) ControlFile $ledger,
        public private(set) LedgerInventory $current,
        private LedgerInventory $next,
        private readonly ?ObservationStamp $stamp,
    ) {
        $this->project = new ReservedProject($catalog->files->directory, $next);
    }

    /** A valid starting image can still lack room for the proposed registration. */
    public static function open(LockedCatalog $catalog, PublicationClaim $claim, int $maximum, ?ObservationStamp $stamp): ?self
    {
        $ledger = ControlFile::inspect($catalog->files->directory, 'ledger');
        $current = $stamp === null
            ? $catalog->initialRegistration($ledger)
            : $catalog->initialPublication($ledger, $claim->pinKey());
        if ($maximum < 1 || $maximum > PayloadIdentity::MAX_BYTES) {
            throw new InvalidArgumentException('Invalid maximum snapshot size.');
        }
        $next = ReservationProgress::tryReserve($current, $claim, $maximum);

        return $next === null ? null : new self($catalog, $ledger, $current, $next, $stamp);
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

    public function sealed(int $length, string $digest): PayloadBinding
    {
        [$project, $row] = ProjectContents::reservation($this->current, $this->project->row->transaction);

        return $this->binding = PayloadBinding::staged(
            new ProjectCheck($this->catalog->files->directory, $project),
            $row,
            $length,
            $digest,
        );
    }

    public function candidate(): Publication
    {
        $this->verifyCurrent();
        $stage = $this->binding ?? throw new LogicException('No sealed stage.');
        $row = $this->current->reservations[0];

        return Publication::candidate(
            $this->current->header,
            $row->claim,
            $row->inode ?? throw new LogicException('Unbound stage.'),
            $this->stamp ?? throw new LogicException('No publication stamp.'),
            $stage->length,
            $stage->digest,
            time(),
        );
    }

    public function prepareIntent(LedgerInventory $next, Publication $candidate): void
    {
        if ($next->reservations[0]->intent !== $candidate || $next->reservations[0]->transaction !== $this->project->row->transaction) {
            throw new LogicException('Admission returned a different publication.');
        }
        $this->next = $next;
    }

    public function linked(): PayloadBinding
    {
        [$project, $row] = ProjectContents::reservation($this->current, $this->project->row->transaction);
        $this->binding = PayloadBinding::linked(new ProjectCheck($this->catalog->files->directory, $project), $row, $row->maximum);
        $this->verifyCurrent();

        return $this->binding;
    }

    public function confirmPublication(): void
    {
        $this->next = PublicationProgress::confirmPublication($this->current);
    }

    public function verifyCurrent(): void
    {
        $this->verify($this->ledger, $this->current);
    }

    /** @return iterable<string> */
    public function chunks(): iterable
    {
        return LedgerCodec::encode($this->next);
    }

    public function verifySealed(FileIdentity $sealed): void
    {
        $scratch = ControlFile::inspect($this->catalog->files->directory, ControlFile::LEDGER_STAGE, $sealed);
        $this->verify($this->ledger, $this->current, $scratch);
    }

    public function accept(FileIdentity $sealed): void
    {
        $published = ControlFile::inspect($this->catalog->files->directory, 'ledger', $sealed);
        $this->verify($published, $this->next);
        $this->ledger = $published;
        $this->current = $this->next;
    }

    private function verify(ControlFile $ledger, LedgerInventory $current, ?ControlFile $scratch = null): void
    {
        if ($this->binding === null) {
            $this->catalog->verifyRegistration($ledger, $current, $this->next, $scratch);
        } else {
            $this->catalog->verifyPublication($ledger, $current, $this->next, $this->binding, $scratch);
        }
    }
}
