<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Publication;

use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Cache\Snapshot\Catalog\LockedCatalog;
use Qualimetrix\Infrastructure\Cache\Snapshot\Catalog\PayloadBinding;
use Qualimetrix\Infrastructure\Cache\Snapshot\Catalog\ProjectCheck;
use Qualimetrix\Infrastructure\Cache\Snapshot\Catalog\ProjectContents;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\BarrierMode;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\ControlAccess;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\ControlFile;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\ControlSet;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootDirectory;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootFailure;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootLifetime;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootRefusal;
use Throwable;

/** Inspect one interrupted attempt under quiescence. Never infer nonpublication from a refusal. */
final class LinkInspection
{
    private readonly RootLifetime $lifetime;
    private readonly ControlAccess $access;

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

    public function inspect(string $generation, int $transaction, int $maximumBytes, float $timeoutSeconds): LinkEvidence
    {
        $this->lifetime->begin();
        try {
            $pid = getmypid();
            $deadline = $this->lifetime->deadline($timeoutSeconds);
            $root = RootDirectory::inspect($this->parent, $this->working);
            $files = ControlSet::lockCatalog($root, $this->access, $deadline, BarrierMode::Exclusive);
            $catalog = new LockedCatalog($files, $this->access);
            if ($catalog->generation !== $generation) {
                throw new RootFailure(RootRefusal::Invalid);
            }
            $ledger = ControlFile::inspect($root, 'ledger');
            $inventory = $ledger->readCatalog($generation);
            [$project, $row] = ProjectContents::reservation($inventory, $transaction);
            $candidate = PayloadBinding::linked(new ProjectCheck($root, $project), $row, $maximumBytes);
            $catalog->verifyLink($ledger, $inventory, $candidate);
            PayloadDigest::readBack($candidate, $this->lifetime);
            $catalog->verifyLink($ledger, $inventory, $candidate);
        } catch (Throwable $failure) {
            throw RootFailure::translate($failure);
        } finally {
            $this->finish();
        }
        if ($pid === false || $pid !== getmypid()) {
            throw new RootFailure(RootRefusal::Unsafe);
        }
        $this->lifetime->checkOutcome();

        return new LinkEvidence($inventory, $candidate->links === 2);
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
        $this->access->release();
    }

    public function __destruct()
    {
        if ($this->lifetime->requestRelease()) {
            $this->finish();
        }
    }
}
