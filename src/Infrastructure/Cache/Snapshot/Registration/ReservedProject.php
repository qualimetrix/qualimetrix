<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Registration;

use Qualimetrix\Core\FileTarget\FileIdentity;
use Qualimetrix\Core\FileTarget\NativeCall;
use Qualimetrix\Core\FileTarget\Publication\StagedReplacement;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\LedgerInventory;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\Registration;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootDirectory;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootFailure;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootLifetime;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootRefusal;
use Throwable;

/** The only payload handle in the interval. No producer or publication rights. */
final class ReservedProject
{
    private readonly string $path;
    private readonly Registration $row;
    private ?StagedReplacement $stage = null;
    private ?int $inode;

    public function __construct(private readonly RootDirectory $root, private readonly RootLifetime $lifetime, LedgerInventory $reserved)
    {
        $this->row = $reserved->reservations[0];
        $this->path = $root->path->value() . '/' . $this->row->claim->project;
        if (\strlen($this->path . '/' . $this->row->leaf) >= \PHP_MAXPATHLEN) {
            throw new RootFailure(RootRefusal::Limit);
        }
        foreach ($reserved->projects as $project) {
            if ($project->key === $this->row->claim->project) {
                $this->inode = $project->inode;
                self::checkMask($this->inode === null ? 0700 : 0600);

                return;
            }
        }
        throw new RootFailure(RootRefusal::Invalid);
    }

    private static function checkMask(int $mode): void
    {
        if ((umask() & $mode) !== 0) {
            throw new RootFailure(RootRefusal::Unsafe);
        }
    }

    public function createDirectory(): ?int
    {
        if ($this->inode !== null) {
            return null;
        }
        self::checkMask(0700);
        $this->lifetime->guard();
        [$created, $warning] = NativeCall::attempt(fn() => mkdir($this->path, 0700));
        if (!$created || $warning !== null) {
            throw new RootFailure(RootRefusal::Unavailable);
        }
        return $this->inode = $this->createdInode();
    }

    private function createdInode(): int
    {
        clearstatcache(true);
        [$stat, $warning] = NativeCall::attempt(fn() => lstat($this->path));
        if ($warning !== null || $stat === false || $stat['ino'] === 0 || $stat['mode'] !== 0040700
            || $stat['uid'] !== posix_geteuid() || $stat['dev'] !== $this->root->requireIdentity()->device) {
            throw new RootFailure(RootRefusal::Unsafe);
        }

        return $stat['ino'];
    }

    public function createStage(): int
    {
        $parent = new FileIdentity(
            $this->root->requireIdentity()->device,
            $this->inode ?? throw new RootFailure(RootRefusal::Incomplete),
            0040000,
        );
        $this->lifetime->guard();
        $this->stage = StagedReplacement::createReserved(AbsolutePath::fromString($this->path), $parent, $this->row->leaf);

        return $this->stage->identity()->inode;
    }

    public function remove(Registration $bound): void
    {
        $stage = $this->stage ?? throw new RootFailure(RootRefusal::Incomplete);
        if ($bound->transaction !== $this->row->transaction || $stage->identity()->inode !== $bound->inode) {
            throw new RootFailure(RootRefusal::Unsafe);
        }
        $this->lifetime->guard();
        try {
            $stage->discard();
        } catch (Throwable $failure) {
            $this->lifetime->recordCleanup($failure);
            throw $failure;
        }
        $this->stage = null;
    }

    public function abandon(): void
    {
        $this->stage?->abandon();
    }
}
