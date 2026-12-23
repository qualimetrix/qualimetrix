<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Catalog;

use Qualimetrix\Core\FileTarget\NativeCall;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\DirectoryInventory;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootDirectory;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootFailure;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootRefusal;

/** Recheck the project itself even if every child retained its original inode. */
final readonly class ProjectCheck
{
    public string $path;
    public int $device;

    public function __construct(private RootDirectory $root, private ProjectContents $contents)
    {
        $this->path = $root->path->value() . '/' . $contents->key;
        $this->device = $root->requireIdentity()->device;
    }

    public function verify(): void
    {
        $files = $this->contents->files();
        $expected = array_keys($files);
        $this->verifyNames($expected);
        foreach ($files as $leaf => [$inode, $min, $max, $links]) {
            $stat = $this->inspect($this->path . '/' . $leaf, $inode, 0100600);
            if ($stat['nlink'] !== $links || $stat['size'] < $min || $stat['size'] > $max) {
                throw new RootFailure(RootRefusal::Unsafe);
            }
        }
        $this->verifyNames($expected);
    }

    /** @param list<string> $expected */
    private function verifyNames(array $expected): void
    {
        $this->verifyDirectory();
        if ($expected !== DirectoryInventory::entries($this->path, \count($expected) + 1, $this->verifyDirectory(...))) {
            throw new RootFailure(RootRefusal::Unsafe);
        }
    }

    public function verifyDirectory(): void
    {
        $this->root->checkIdentity();
        $this->inspect($this->path, $this->contents->inode, 0040700);
        if (realpath($this->path) !== $this->path) {
            throw new RootFailure(RootRefusal::Unsafe);
        }
    }

    /** @return array<string|int, int> */
    private function inspect(string $path, int $inode, int $mode): array
    {
        if (\strlen($path) >= \PHP_MAXPATHLEN) {
            throw new RootFailure(RootRefusal::Limit);
        }
        clearstatcache(true, $path);
        [$stat, $warning] = NativeCall::attempt(static fn() => lstat($path));
        if ($warning !== null || $stat === false) {
            throw new RootFailure(RootRefusal::Unavailable);
        }
        if ($stat['dev'] !== $this->device || $stat['ino'] !== $inode || $stat['mode'] !== $mode || $stat['uid'] !== posix_geteuid()) {
            throw new RootFailure(RootRefusal::Unsafe);
        }

        return $stat;
    }
}
