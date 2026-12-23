<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Registration;

use LogicException;
use Qualimetrix\Core\FileTarget\Publication\StagedReplacement;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\LedgerInventory;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\PublicationClaim;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\ReservationProgress;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\LedgerCodec;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\ControlAccess;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\ControlFile;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\ControlSet;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootLifetime;
use Throwable;

/** Never accept a caller-provided successor, stage address or destination. */
final class RegistrationJournal
{
    private ControlFile $ledger;
    private LedgerInventory $current;
    private readonly ReservedProject $project;
    private readonly LedgerInventory $reserved;
    private readonly RegistrationCatalog $catalog;
    private bool $started = false;

    public function __construct(
        ControlSet $files,
        private readonly ControlAccess $access,
        private readonly RootLifetime $lifetime,
        PublicationClaim $claim,
        int $maximum,
    ) {
        $this->catalog = new RegistrationCatalog($files, $access);
        $this->ledger = ControlFile::inspect($files->directory, 'ledger');
        $this->current = $this->catalog->initial($this->ledger);
        $this->reserved = ReservationProgress::reserve($this->current, $claim, $maximum);
        $this->project = new ReservedProject($files->directory, $lifetime, $this->reserved);
    }

    public function register(): int
    {
        if ($this->started) {
            throw new LogicException('Registration already attempted.');
        }
        $this->started = true;
        $transaction = $this->reserved->header->transactions;
        $this->replace($this->reserved);
        $directory = $this->project->createDirectory();
        if ($directory !== null) {
            $this->replace(ReservationProgress::bindDirectory($this->current, $transaction, $directory));
        }
        $inode = $this->project->createStage();
        $this->replace(ReservationProgress::bindStage($this->current, $transaction, $inode));

        return $transaction;
    }

    public function abort(): void
    {
        $this->catalog->verify($this->ledger, $this->current, $this->current);
        $bound = $this->current->reservations[0];
        $this->project->remove($bound);
        $this->replace(ReservationProgress::confirmAbort($this->current, $bound->transaction));
    }

    public function abandon(): void
    {
        $this->project->abandon();
    }

    private function replace(LedgerInventory $next): void
    {
        $root = $this->catalog->root;
        $target = $this->access->ledgerTarget($this->ledger);
        $this->catalog->verify($this->ledger, $this->current, $next);
        $stage = StagedReplacement::createReserved(
            $root->path,
            $root->requireIdentity(),
            ControlFile::LEDGER_STAGE,
        );
        try {
            $this->lifetime->guard();
            $stage->seal(LedgerCodec::encode($next));
            $sealed = $stage->identity();
            $scratch = ControlFile::inspect($root, ControlFile::LEDGER_STAGE, $sealed);
            $this->catalog->verify($this->ledger, $this->current, $next, $scratch);
            $stage->replaceExisting($target, $this->lifetime->guard(...));
        } finally {
            try {
                $stage->abandon();
            } catch (Throwable $failure) {
                $this->lifetime->recordCleanup($failure);
            }
        }
        $this->lifetime->checkCleanup();
        $published = ControlFile::inspect($root, 'ledger', $sealed);
        $this->catalog->verify($published, $next, $next);
        $this->ledger = $published;
        $this->current = $next;
    }
}
