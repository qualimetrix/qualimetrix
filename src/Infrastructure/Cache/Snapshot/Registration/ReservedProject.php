<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Registration;

use Qualimetrix\Core\FileTarget\FileIdentity;
use Qualimetrix\Core\FileTarget\NativeCall;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\LedgerInventory;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\Registration;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootDirectory;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootFailure;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootRefusal;

/** Expected names and physical facts. A proposed reservation alone grants no write rights. */
final readonly class ReservedProject
{
    public AbsolutePath $path;
    public Registration $row;
    public ?int $inode;

    public function __construct(private RootDirectory $root, LedgerInventory $reserved)
    {
        $this->row = $reserved->reservations[0];
        $this->path = AbsolutePath::fromString($root->path->value() . '/' . $this->row->claim->project);
        self::checkLength($this->path->value());
        foreach ($reserved->projects as $project) {
            if ($project->key === $this->row->claim->project) {
                $this->inode = $project->inode;
                self::checkMask($this->inode === null ? 0700 : 0600);

                return;
            }
        }
        throw new RootFailure(RootRefusal::Invalid);
    }

    public static function checkLength(string $projectPath): void
    {
        if (\strlen($projectPath) + 1 + 64 >= \PHP_MAXPATHLEN) {
            throw new RootFailure(RootRefusal::Limit);
        }
    }

    private static function checkMask(int $mode): void
    {
        if ((umask() & $mode) !== 0) {
            throw new RootFailure(RootRefusal::Unsafe);
        }
    }

    public function directoryPath(): string
    {
        if ($this->inode !== null) {
            throw new RootFailure(RootRefusal::Unsafe);
        }
        self::checkMask(0700);

        return $this->path->value();
    }

    public function createdInode(): int
    {
        clearstatcache(true);
        [$stat, $warning] = NativeCall::attempt(fn() => lstat($this->path->value()));
        if ($warning !== null || $stat === false || $stat['ino'] === 0 || $stat['mode'] !== 0040700
            || $stat['uid'] !== posix_geteuid() || $stat['dev'] !== $this->root->requireIdentity()->device) {
            throw new RootFailure(RootRefusal::Unsafe);
        }

        return $stat['ino'];
    }

    public function parentIdentity(int $inode): FileIdentity
    {
        return new FileIdentity($this->root->requireIdentity()->device, $inode, 0040000);
    }

    public function verifyBound(Registration $bound, int $inode): void
    {
        if ($bound->transaction !== $this->row->transaction || $inode !== $bound->inode) {
            throw new RootFailure(RootRefusal::Unsafe);
        }
    }
}
