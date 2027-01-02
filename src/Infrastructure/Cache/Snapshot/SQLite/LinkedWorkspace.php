<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\SQLite;

use Closure;
use Qualimetrix\Core\FileTarget\FileIdentity;
use Qualimetrix\Core\FileTarget\NativeCall;
use RuntimeException;
use Throwable;

/** A read-only name for the selected inode. Never apply writable workspace permissions to it. */
final class LinkedWorkspace
{
    private ?Closure $unregister = null;
    private ?ImageDatabase $database = null;
    private bool $closed = false;
    private ?FileIdentity $linked = null;

    private function __construct(
        private readonly WorkspaceDirectory $directory,
        private readonly int $size,
        private readonly int $length,
        private readonly int $ceiling,
    ) {}

    /**
     * @param resource $handle
     * @param (Closure(Closure(): void): (Closure(): void))|null $register
     */
    public static function acquire(string $root, string $source, mixed $handle, int $size, int $length, int $ceiling, ?Closure $register): ?self
    {
        ImageBudget::check($ceiling);
        [$stat, $warning] = NativeCall::attempt(static fn() => fstat($handle));
        $identity = FileIdentity::ofRegularFile($stat);
        if ($warning !== null || $stat === false || $identity === null || $size !== $stat['size']) {
            throw new RuntimeException('Cannot identify the held snapshot.');
        }
        $workspace = null;
        try {
            WorkspaceCleanup::protect(static function () use (&$workspace, $root, $source, $identity, $size, $length, $ceiling, $register): void {
                $directory = WorkspaceDirectory::create($root);
                $workspace = new self($directory, $size, $length, $ceiling);
                if (!$workspace->link($source, $identity)) {
                    $workspace->close();
                    $workspace = null;

                    return;
                }
                $workspace->unregister = $register?->__invoke($workspace->release(...));
            });

            return $workspace;
        } catch (Throwable $failure) {
            $workspace?->release();
            throw $failure;
        }
    }

    private function link(string $source, FileIdentity $held): bool
    {
        $this->directory->check();
        clearstatcache(true, $source);
        [$stat] = NativeCall::attempt(static fn() => lstat($source));
        if (FileIdentity::ofRegularFile($stat)?->sameAs($held) !== true) {
            return false;
        }
        [$linked] = NativeCall::attempt(fn() => link($source, $this->name()));
        if (!$linked) {
            return false;
        }
        $this->linked = $held;
        $actual = FileIdentity::fromStat($this->inspect());
        if (!$held->sameAs($actual)) {
            // The history name may have changed between lstat and link.
            clearstatcache(true, $source);
            [$current] = NativeCall::attempt(static fn() => lstat($source));
            if ($current === false || !$actual->sameAs(FileIdentity::fromStat($current))) {
                throw new RuntimeException('Cannot identify the new snapshot link.');
            }
            $this->linked = $actual;

            return false;
        }
        return true;
    }

    private function name(): string
    {
        return $this->directory->path->value() . '/image';
    }

    /** @return array<int|string, int> */
    private function inspect(): array
    {
        $this->directory->check();
        $path = $this->name();
        clearstatcache(true, $path);
        [$stat, $warning] = NativeCall::attempt(static fn() => lstat($path));
        if ($warning !== null || $stat === false || $stat['ino'] === 0) {
            throw new RuntimeException('Cannot identify linked snapshot image.');
        }

        return $stat;
    }

    private function checkName(): int
    {
        $stat = $this->inspect();
        if ($this->linked?->sameAs(FileIdentity::fromStat($stat)) !== true) {
            throw new RuntimeException('Linked snapshot image changed.');
        }

        return $stat['size'];
    }

    public function path(): string
    {
        ImageBudget::check($this->ceiling);
        if ($this->closed || $this->checkName() !== $this->size) {
            throw new RuntimeException('Closed or changed snapshot workspace.');
        }
        if ($this->directory->otherEntries('image') !== []) {
            throw new RuntimeException('Unexpected snapshot workspace contents.');
        }

        return $this->name();
    }

    public function open(): ImageDatabase
    {
        $this->database = ImageDatabase::open($this->path(), $this->ceiling, $this->length);
        $this->path();

        return $this->database;
    }

    private function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        try {
            $this->database?->close();
        } finally {
            try {
                if ($this->linked !== null) {
                    $this->checkName();
                    [$removed] = NativeCall::attempt(fn() => unlink($this->name()));
                    if (!$removed) {
                        throw new RuntimeException('Cannot remove linked snapshot image.');
                    }
                }
                $this->directory->remove();
            } finally {
                $this->unregister?->__invoke();
                $this->unregister = null;
            }
        }
    }

    public function release(): void
    {
        try {
            WorkspaceCleanup::protect($this->close(...));
        } catch (Throwable) {
            // Exhaustion and failed opens must preserve the original error.
            return;
        }
    }
}
