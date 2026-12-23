<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Registration;

use LogicException;
use Qualimetrix\Core\FileTarget\NativeCall;
use Qualimetrix\Core\FileTarget\Publication\StagedReplacement;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Cache\Snapshot\Catalog\LockedCatalog;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\PublicationClaim;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\ControlAccess;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\ControlFile;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\ControlSet;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootDirectory;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootFailure;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootLifetime;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootRefusal;
use Throwable;

/** @internal One registration under continuous shared writers and exclusive catalog locks. */
final class RegistrationSession
{
    private readonly RootLifetime $lifetime;
    private readonly ControlAccess $access;
    private ?RegistrationJournal $journal = null;
    private ?StagedReplacement $payload = null;
    private RootDirectory $root;

    private function __construct(private readonly AbsolutePath $parent, private readonly AbsolutePath $working)
    {
        $this->lifetime = new RootLifetime();
        $this->access = new ControlAccess($this->lifetime);
    }

    private function __clone() {}

    public static function pending(AbsolutePath $parent, AbsolutePath $working): self
    {
        return new self($parent, $working);
    }

    public function begin(PublicationClaim $claim, int $maximum, float $timeoutSeconds): int
    {
        if ($this->journal !== null) {
            throw new LogicException('Registration already started.');
        }
        $this->lifetime->begin();
        try {
            $deadline = $this->lifetime->deadline($timeoutSeconds);
            $this->root = RootDirectory::inspect($this->parent, $this->working);
            $files = ControlSet::lockCatalog($this->root, $this->access, $deadline);
            $catalog = new LockedCatalog($files, $this->access);
            $this->journal = RegistrationJournal::open($catalog, $claim, $maximum) ?? throw new RootFailure(RootRefusal::Limit);
            $transaction = $this->register($this->journal);
            $this->lifetime->retain();

            return $transaction;
        } catch (Throwable $failure) {
            $this->finish();
            throw RootFailure::translate($failure);
        }
    }

    private function register(RegistrationJournal $journal): int
    {
        $project = $journal->project;
        $this->replace($journal);
        $inode = $project->inode;
        if ($inode === null) {
            $path = $project->directoryPath();
            $this->lifetime->guard();
            [$created, $warning] = NativeCall::attempt(static fn() => mkdir($path, 0700));
            if (!$created || $warning !== null) {
                throw new RootFailure(RootRefusal::Unavailable);
            }
            $inode = $project->createdInode();
            $journal->bindDirectory($inode);
            $this->replace($journal);
        }
        $this->lifetime->guard();
        $this->payload = StagedReplacement::createReserved($project->path, $project->parentIdentity($inode), $project->row->leaf);
        $journal->bindStage($this->payload->identity()->inode);
        $this->replace($journal);

        return $project->row->transaction;
    }

    private function replace(RegistrationJournal $journal): void
    {
        $target = $this->access->ledgerTarget($journal->ledger);
        $journal->verifyCurrent();
        $stage = StagedReplacement::createReserved($this->root->path, $this->root->requireIdentity(), ControlFile::LEDGER_STAGE);
        try {
            $this->lifetime->guard();
            $stage->seal($journal->chunks());
            $sealed = $stage->identity();
            $journal->verifySealed($sealed);
            $stage->replaceExisting($target, $this->lifetime->guard(...));
        } finally {
            $this->abandon($stage);
        }
        $this->lifetime->checkCleanup();
        $journal->accept($sealed);
    }

    private function abandon(StagedReplacement $stage): void
    {
        try {
            $stage->abandon();
        } catch (Throwable $failure) {
            $this->lifetime->recordCleanup($failure);
        }
    }

    public function abort(): void
    {
        $journal = $this->journal ?? throw new LogicException('No bound registration.');
        $this->lifetime->begin();
        $this->lifetime->deferCancellation();
        $pid = getmypid();
        try {
            $this->lifetime->guard();
            $this->discard($journal);
            $journal->confirmAbort();
            $this->replace($journal);
        } catch (Throwable $failure) {
            throw RootFailure::translate($failure);
        } finally {
            $this->finish();
        }
        if ($pid !== getmypid()) {
            throw new RootFailure(RootRefusal::Unsafe);
        }
        $this->lifetime->checkCleanup();
    }

    private function discard(RegistrationJournal $journal): void
    {
        $stage = $this->payload ?? throw new RootFailure(RootRefusal::Incomplete);
        $journal->verifyBound($stage->identity()->inode);
        $this->lifetime->guard();
        try {
            $stage->discard();
        } catch (Throwable $failure) {
            $this->lifetime->recordCleanup($failure);
            throw $failure;
        }
        $this->payload = null;
    }

    public function cancel(): void
    {
        $this->lifetime->cancel();
    }

    public function cleanupFailed(): bool
    {
        return $this->lifetime->cleanupFailed();
    }

    public function release(): void
    {
        if ($this->lifetime->requestRelease()) {
            $this->finish();
            $this->lifetime->checkCleanup();
        }
    }

    private function finish(): void
    {
        $this->lifetime->close();
        if ($this->payload !== null) {
            $this->abandon($this->payload);
            $this->payload = null;
        }
        $this->journal = null;
        $this->access->release();
    }

    public function __destruct()
    {
        if ($this->lifetime->requestRelease()) {
            $this->finish();
        }
    }
}
