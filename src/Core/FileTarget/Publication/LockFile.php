<?php

declare(strict_types=1);

namespace Qualimetrix\Core\FileTarget\Publication;

use Closure;
use LogicException;
use Qualimetrix\Core\FileTarget\FileIdentity;
use Qualimetrix\Core\FileTarget\FileTargetFailure;
use Qualimetrix\Core\FileTarget\FileTargetFailureKind;
use Qualimetrix\Core\FileTarget\NativeCall;
use Qualimetrix\Core\FileTarget\Resolution\ResolvedTarget;
use Qualimetrix\Core\FileTarget\Resolution\TargetPath;
use Qualimetrix\Core\FileTarget\TargetKind;
use Qualimetrix\Core\FileTarget\TemporarySibling;
use Qualimetrix\Core\Path\AbsolutePath;
use Throwable;

/** The judged lock name. HeldLock owns every descriptor across attempts. */
final readonly class LockFile
{
    public function __construct(public ResolvedTarget $target) {}

    private function resolve(): ResolvedTarget
    {
        return TargetPath::resolve($this->target->spelling, $this->target->membership());
    }

    public function verifyInitialTarget(): void
    {
        if (!$this->target->sameAs($this->resolve())) {
            throw new FileTargetFailure(FileTargetFailureKind::IdentityChanged, $this->target->spelling, 'lock target changed before acquisition');
        }
    }

    public function verifyPath(): void
    {
        $target = $this->target;
        try {
            $now = $this->resolve();
        } catch (FileTargetFailure $failure) {
            throw new FileTargetFailure(FileTargetFailureKind::IdentityChanged, $target->spelling, 'cannot verify lock path', $failure->getMessage());
        }
        if ($target->kind !== TargetKind::Regular || $target->path?->value() !== $target->spelling || !$target->sameAs($now)) {
            throw new FileTargetFailure(FileTargetFailureKind::IdentityChanged, $target->spelling, 'expected the original regular lock file at its literal path');
        }
    }

    /** @param resource|null $handle */
    public function verifyExisting(mixed $handle): void
    {
        $this->verifyPath();
        $path = $this->target->spelling;
        clearstatcache(true, $path);
        [$named] = NativeCall::attempt(static fn() => lstat($path));
        $opened = FileIdentity::ofRegularFile(\is_resource($handle) ? fstat($handle) : false);
        if ($opened === null || $this->target->identity?->sameAs($opened) !== true || FileIdentity::ofRegularFile($named)?->sameAs($opened) !== true) {
            throw new FileTargetFailure(FileTargetFailureKind::IdentityChanged, $path, 'lock no longer identifies the opened file');
        }
    }

    /** @param Closure(): void $assertActive */
    public function ordinaryPath(Closure $assertActive): string
    {
        $now = $this->resolve();
        $assertActive();
        if ($now->kind !== TargetKind::Regular && $now->kind !== TargetKind::Absent) {
            throw new FileTargetFailure(FileTargetFailureKind::Unopenable, $this->target->spelling, 'lock target is not a regular file');
        }
        $path = $now->path?->value() ?? throw new LogicException('Lock path is missing');
        if ($now->kind === TargetKind::Absent) {
            $this->createLockName($path, $assertActive);
        }

        return $path;
    }

    /** @param Closure(): void $assertActive */
    private function createLockName(string $path, Closure $assertActive): void
    {
        $temporary = TemporarySibling::create(AbsolutePath::fromString(\dirname($path)), 0666);
        $failure = null;
        try {
            $assertActive();
            $this->linkName($temporary, $path);
        } catch (Throwable $error) {
            $failure = $error;
        }
        try {
            $temporary->discard();
        } catch (Throwable $error) {
            $failure ??= $error;
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    private function linkName(TemporarySibling $temporary, string $path): void
    {
        [$linked, $linkWarning] = NativeCall::attempt(static fn() => link($temporary->path()->value(), $path));
        if (!$linked) {
            clearstatcache(true, $path);
            [$appeared] = NativeCall::attempt(static fn() => lstat($path));
            if ($appeared === false) {
                throw new FileTargetFailure(FileTargetFailureKind::NoHardLinks, $this->target->spelling, 'filesystem cannot create a lock hard link', $linkWarning ?? 'unknown error');
            }

            return;
        }

        clearstatcache(true, $path);
        [$named] = NativeCall::attempt(static fn() => lstat($path));
        $opened = fstat($temporary->handle());
        if ($named === false || $opened === false || !FileIdentity::fromStat($named)->sameAs(FileIdentity::fromStat($opened))) {
            $temporary->cleanupLinkedReferent($path);
            throw new FileTargetFailure(FileTargetFailureKind::IdentityChanged, $this->target->spelling, 'new lock identity changed after linking');
        }
    }

    /** @return resource */
    public function open(string $path): mixed
    {
        [$handle, $warning] = NativeCall::attempt(static fn() => fopen($path, 're'));
        if ($handle === false) {
            throw new FileTargetFailure(FileTargetFailureKind::Unopenable, $this->target->spelling, 'cannot open lock file', $warning ?? 'unknown error');
        }

        return $handle;
    }

    /** @param resource|null $handle */
    public function matchesName(mixed $handle, string $path): bool
    {
        clearstatcache(true, $path);
        [$named] = NativeCall::attempt(static fn() => lstat($path));
        $opened = \is_resource($handle) ? fstat($handle) : false;

        return $named !== false && $opened !== false && FileIdentity::fromStat($named)->sameAs(FileIdentity::fromStat($opened));
    }

    /**
     * @param resource $handle
     * @param int<1, 2> $mode
     */
    public function tryLock(mixed $handle, int $mode, FileTargetFailureKind $failure): bool
    {
        $blocked = 0;
        [$locked, $warning] = NativeCall::attempt(static function () use ($handle, $mode, &$blocked): bool {
            return flock($handle, $mode | \LOCK_NB, $blocked);
        });
        if (!$locked && $blocked !== 1) {
            throw new FileTargetFailure($failure, $this->target->spelling, 'cannot lock file', $warning ?? 'native lock operation failed');
        }

        return $locked;
    }
}
