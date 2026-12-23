<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Registration;

use LogicException;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\PublicationClaim;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\ControlAccess;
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
            $root = RootDirectory::inspect($this->parent, $this->working);
            $files = ControlSet::lockCatalog($root, $this->access, $deadline);
            $this->journal = new RegistrationJournal($files, $this->access, $this->lifetime, $claim, $maximum);
            $transaction = $this->journal->register();
            $this->lifetime->retain();

            return $transaction;
        } catch (Throwable $failure) {
            $this->finish();
            throw RootFailure::translate($failure);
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
            $journal->abort();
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
        try {
            $this->journal?->abandon();
        } catch (Throwable $failure) {
            $this->lifetime->recordCleanup($failure);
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
