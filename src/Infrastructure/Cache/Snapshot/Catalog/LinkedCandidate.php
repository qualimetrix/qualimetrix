<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Catalog;

use Qualimetrix\Core\FileTarget\NativeCall;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\Registration;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootFailure;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootRefusal;

/** Pin the positive candidate identity and link count before reading any bytes. */
final readonly class LinkedCandidate
{
    public int $links;
    public int $length;
    public string $digest;
    public string $path;
    private string $source;
    private int $inode;

    public function __construct(private ProjectCheck $project, Registration $row, int $maximumBytes)
    {
        $intent = $row->intent ?? throw new RootFailure(RootRefusal::Incomplete);
        $this->inode = $intent->inode;
        $this->length = $intent->payload->length;
        $this->digest = $intent->payload->digest;
        $this->source = $project->path . '/' . $row->leaf;
        $this->path = $project->path . '/' . $intent->payload->snapshot;
        if ($this->length > $maximumBytes || \strlen($this->path) >= \PHP_MAXPATHLEN) {
            throw new RootFailure(RootRefusal::Limit);
        }
        $project->verifyDirectory();
        $stat = self::lookup($this->path);
        if ($stat === false) {
            throw new RootFailure(RootRefusal::Incomplete);
        }
        if (!\in_array($stat['nlink'], [1, 2], true)) {
            throw new RootFailure(RootRefusal::Unsafe);
        }
        $this->links = $stat['nlink'];
        $this->compare($stat);
        $this->verifyNames();
    }

    public function verifyNames(): void
    {
        $this->project->verifyDirectory();
        $source = self::lookup($this->source);
        if ($this->links === 2) {
            $this->compare($source);
        } elseif ($source !== false) {
            throw new RootFailure(RootRefusal::Unsafe);
        }
        $this->compare(self::lookup($this->path));
    }

    /** @param resource $handle */
    public function verifyHandle(mixed $handle): void
    {
        [$stat, $warning] = NativeCall::attempt(static fn() => fstat($handle));
        if ($warning !== null) {
            throw new RootFailure(RootRefusal::Unavailable);
        }
        $this->compare($stat);
    }

    /** @return array<int|string, int>|false */
    private static function lookup(string $path): array|false
    {
        clearstatcache(true, $path);
        [$stat, $warning] = NativeCall::attempt(static fn() => lstat($path));
        if ($stat !== false && $warning !== null) {
            throw new RootFailure(RootRefusal::Unavailable);
        }

        return $stat;
    }

    /** @param array<int|string, int>|false $stat */
    private function compare(array|false $stat): void
    {
        if ($stat === false || [$stat['dev'], $stat['ino'], $stat['mode'], $stat['uid'], $stat['size'], $stat['nlink']]
            !== [$this->project->device, $this->inode, 0100600, posix_geteuid(), $this->length, $this->links]) {
            throw new RootFailure(RootRefusal::Unsafe);
        }
    }
}
