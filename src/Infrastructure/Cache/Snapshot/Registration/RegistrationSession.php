<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Registration;

use LogicException;
use Qualimetrix\Core\FileTarget\NativeCall;
use Qualimetrix\Core\FileTarget\Publication\StagedReplacement;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Cache\Snapshot\Catalog\LockedCatalog;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\Descriptor\ObservationStamp;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\Publication;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\PublicationClaim;
use Qualimetrix\Infrastructure\Cache\Snapshot\Publication\PayloadDigest;
use Qualimetrix\Infrastructure\Cache\Snapshot\Publication\PublicationAdmission;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\CatalogInterval;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\ControlAccess;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\ControlFile;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\ControlSet;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootDirectory;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootFailure;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootLifetime;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootRefusal;
use Throwable;

/** @internal One registration under a continuous writer barrier. Only sealed transfer leaves the catalog. */
final class RegistrationSession
{
    private readonly RootLifetime $lifetime;
    private readonly ControlAccess $access;
    private ?RegistrationJournal $journal = null;
    private ?StagedReplacement $payload = null;
    private RootDirectory $root;
    private ?Publication $candidate = null;
    private string $state = 'pending';

    private function __construct(
        private readonly AbsolutePath $parent,
        private readonly AbsolutePath $working,
        private readonly ?PublicationAdmission $admission,
        private string $bytes,
        private readonly ?ObservationStamp $stamp,
    ) {
        $this->lifetime = new RootLifetime();
        $this->access = new ControlAccess($this->lifetime);
    }

    private function __clone() {}

    public static function pending(AbsolutePath $parent, AbsolutePath $working): self
    {
        return new self($parent, $working, null, '', null);
    }

    /** Trusted fixture composition only; the policy must not call user code. */
    public static function forPublication(
        AbsolutePath $parent,
        AbsolutePath $working,
        PublicationAdmission $admission,
        string $bytes,
        ObservationStamp $stamp,
    ): self {
        return new self($parent, $working, $admission, $bytes, $stamp);
    }

    public function candidate(): ?Publication
    {
        return $this->candidate;
    }

    public function publicationState(): string
    {
        return $this->payload?->publicationState() ?? $this->state;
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
            $journal = RegistrationJournal::open($catalog, $claim, $maximum, $this->stamp) ?? throw new RootFailure(RootRefusal::Limit);
            if ($this->stamp !== null) {
                $admission = $this->admission ?? throw new LogicException('Missing publication policy.');
                $admission->preflight($journal->current, $journal->project->row, $this->stamp->scope, \strlen($this->bytes));
            }
            $this->journal = $journal;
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
            $this->lifetime->retain();

            return $project->row->transaction;
        } catch (Throwable $failure) {
            $this->finish();
            throw RootFailure::translate($failure);
        }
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

    public function publish(float $timeoutSeconds): Publication
    {
        $admission = $this->admission ?? throw new LogicException('Publication requires prior policy composition.');
        $journal = $this->journal ?? throw new LogicException('No bound registration.');
        RootLifetime::validateTimeout($timeoutSeconds);
        $this->lifetime->begin();
        try {
            $pid = getmypid();
            $this->lifetime->guard();
            $this->transfer($journal, $this->bytes, $timeoutSeconds);
            $candidate = $journal->candidate();
            $next = $admission->withoutRemovals($journal->current, $journal->project->row->transaction, $candidate)
                ?? throw new RootFailure(RootRefusal::Unsafe);
            $journal->prepareIntent($next, $candidate);
            $this->candidate = $candidate;
            $this->link($journal, $candidate);
        } catch (Throwable $failure) {
            throw RootFailure::translate($failure);
        } finally {
            $this->finish();
        }
        if ($pid === false || $pid !== getmypid()) {
            throw new RootFailure(RootRefusal::Unsafe);
        }
        $this->lifetime->checkOutcome();

        return $this->candidate;
    }

    private function transfer(RegistrationJournal $journal, string $bytes, float $timeout): void
    {
        $stage = $this->payload ?? throw new RootFailure(RootRefusal::Incomplete);
        $files = $journal->catalog->files;
        $journal->verifyBound($stage->identity()->inode);
        $this->access->releaseCatalog();
        $this->lifetime->checkCleanup();
        $this->lifetime->guard();
        CatalogInterval::checkBarrier($files, $this->access);
        $digest = hash('sha256', $bytes);
        $this->lifetime->guard();
        $stage->seal([$bytes]);
        $this->lifetime->guard();
        PayloadDigest::readBack($journal->sealed(\strlen($bytes), $digest), $this->lifetime);
        CatalogInterval::reacquire($files, $this->access, $this->lifetime->deadline($timeout));
    }

    private function link(RegistrationJournal $journal, Publication $candidate): void
    {
        $stage = $this->payload ?? throw new RootFailure(RootRefusal::Incomplete);
        $path = $journal->project->path->value() . '/' . $candidate->payload->snapshot;
        $target = $this->access->vacantPayload($path);
        $this->replace($journal);
        try {
            $stage->publishNew($target, $this->lifetime->guard(...));
        } finally {
            $this->state = $stage->publicationState();
        }
        $pair = $journal->linked();
        if ($pair->links !== 2) {
            throw new RootFailure(RootRefusal::Unsafe);
        }
        PayloadDigest::readBack($pair, $this->lifetime);
        $journal->verifyCurrent();
        $this->removeStage($stage);
        if ($journal->linked()->links !== 1) {
            throw new RootFailure(RootRefusal::Unsafe);
        }
        $journal->confirmPublication();
        $this->replace($journal);
    }

    public function abort(): void
    {
        $journal = $this->journal ?? throw new LogicException('No bound registration.');
        $this->lifetime->begin();
        try {
            $this->lifetime->deferCancellation();
            $pid = getmypid();
            $this->lifetime->guard();
            $stage = $this->payload ?? throw new RootFailure(RootRefusal::Incomplete);
            $journal->verifyBound($stage->identity()->inode);
            $this->removeStage($stage);
            $journal->confirmAbort();
            $this->replace($journal);
        } catch (Throwable $failure) {
            throw RootFailure::translate($failure);
        } finally {
            $this->finish();
        }
        if ($pid === false || $pid !== getmypid()) {
            throw new RootFailure(RootRefusal::Unsafe);
        }
        $this->lifetime->checkCleanup();
    }

    private function removeStage(StagedReplacement $stage): void
    {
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
        $this->bytes = '';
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
