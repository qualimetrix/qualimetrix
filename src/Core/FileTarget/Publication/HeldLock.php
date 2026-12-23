<?php

declare(strict_types=1);

namespace Qualimetrix\Core\FileTarget\Publication;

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

/**
 * @qmx-threshold coupling.instability 0.818182 -- Snapshot coordination reuses the checked file lock and its small set of consumers.
 */
final class HeldLock
{
    /** @var resource|null */
    private mixed $handle = null;
    private bool $pending = true;
    private bool $released = false;

    private function __construct(private readonly int $ownerPid) {}

    private function __clone() {}

    public static function pending(): self
    {
        $pid = getmypid();
        if ($pid === false) {
            throw new FileTargetFailure(FileTargetFailureKind::Unopenable, 'lock', 'cannot determine the lock owner process');
        }

        return new self($pid);
    }

    public static function acquire(ResolvedTarget $lockFile, float $timeoutSeconds): self
    {
        $lock = self::pending();
        $lock->acquireFor($lockFile, $timeoutSeconds);

        return $lock;
    }

    public function acquireFor(ResolvedTarget $target, float $timeoutSeconds): void
    {
        $this->assertActive($target);
        if (!$this->pending) {
            throw new LogicException('Lock acquisition has already been attempted');
        }
        $this->pending = false;
        try {
            $this->waitForLock($target, $timeoutSeconds);
        } catch (Throwable $error) {
            $this->release();
            throw $error;
        }
    }

    private function assertActive(ResolvedTarget $target): void
    {
        if ($this->released || $this->ownerPid !== getmypid()) {
            throw new FileTargetFailure(FileTargetFailureKind::IdentityChanged, $target->spelling, 'lock is no longer owned by this process');
        }
    }

    private function waitForLock(ResolvedTarget $lockFile, float $timeoutSeconds): void
    {
        if (!$lockFile->sameAs(TargetPath::resolve($lockFile->spelling, $lockFile->membership()))) {
            throw new FileTargetFailure(FileTargetFailureKind::IdentityChanged, $lockFile->spelling, 'lock target changed before acquisition');
        }

        $deadline = hrtime(true) / 1e9 + $timeoutSeconds;
        do {
            $now = TargetPath::resolve($lockFile->spelling, $lockFile->membership());
            $this->assertActive($lockFile);
            $path = self::lockPath($lockFile, $now);
            if ($now->kind === TargetKind::Absent) {
                self::createLockName($lockFile, $path);
            }

            $this->handle = self::openLock($lockFile, $path);
            if ($this->lockMatchesName($this->handle, $path)) {
                $this->assertActive($lockFile);

                return;
            }
            $this->closeHandle();
            usleep(10_000);
        } while (hrtime(true) / 1e9 < $deadline);

        throw new FileTargetFailure(FileTargetFailureKind::Unopenable, $lockFile->spelling, \sprintf('could not acquire the exclusive lock within %g seconds; another process may hold it', $timeoutSeconds));
    }

    private static function lockPath(ResolvedTarget $judged, ResolvedTarget $now): string
    {
        if ($now->kind !== TargetKind::Regular && $now->kind !== TargetKind::Absent) {
            throw new FileTargetFailure(FileTargetFailureKind::Unopenable, $judged->spelling, 'lock target is not a regular file');
        }

        return $now->path?->value() ?? throw new LogicException('Lock path is missing');
    }

    private static function createLockName(ResolvedTarget $lockFile, string $path): void
    {
        $temporary = TemporarySibling::create(AbsolutePath::fromString(\dirname($path)), 0666);
        try {
            [$linked, $linkWarning] = NativeCall::attempt(static fn() => link($temporary->path()->value(), $path));
            if (!$linked) {
                clearstatcache(true, $path);
                [$appeared] = NativeCall::attempt(static fn() => lstat($path));
                if ($appeared === false) {
                    throw new FileTargetFailure(FileTargetFailureKind::NoHardLinks, $lockFile->spelling, 'filesystem cannot create a lock hard link', $linkWarning ?? 'unknown error');
                }

                return;
            }

            clearstatcache(true, $path);
            [$named] = NativeCall::attempt(static fn() => lstat($path));
            $opened = fstat($temporary->handle());
            if ($named === false || $opened === false || !FileIdentity::fromStat($named)->sameAs(FileIdentity::fromStat($opened))) {
                $temporary->cleanupLinkedReferent($path);
                throw new FileTargetFailure(FileTargetFailureKind::IdentityChanged, $lockFile->spelling, 'new lock identity changed after linking');
            }
        } finally {
            $temporary->discard();
        }
    }

    /** @return resource */
    private static function openLock(ResolvedTarget $lockFile, string $path): mixed
    {
        [$handle, $warning] = NativeCall::attempt(static fn() => fopen($path, 're'));
        if ($handle === false) {
            throw new FileTargetFailure(FileTargetFailureKind::Unopenable, $lockFile->spelling, 'cannot open lock file', $warning ?? 'unknown error');
        }

        return $handle;
    }

    /** @param resource $handle */
    private function lockMatchesName(mixed $handle, string $path): bool
    {
        [$locked, $warning] = NativeCall::attempt(static fn() => flock($handle, \LOCK_EX | \LOCK_NB));
        if (!$locked) {
            $this->handle = null;
            fclose($handle);
            if ($warning !== null
                && stripos($warning, 'would block') === false
                && stripos($warning, 'temporarily unavailable') === false) {
                throw new FileTargetFailure(FileTargetFailureKind::Unopenable, $path, 'cannot lock file', $warning);
            }

            return false;
        }

        clearstatcache(true, $path);
        [$named] = NativeCall::attempt(static fn() => lstat($path));
        $opened = fstat($handle);

        return $named !== false && $opened !== false && FileIdentity::fromStat($named)->sameAs(FileIdentity::fromStat($opened));
    }

    public function release(): void
    {
        $this->released = true;
        $this->closeHandle();
    }

    private function closeHandle(): void
    {
        $handle = $this->handle;
        if ($handle === null) {
            return;
        }
        try {
            if ($this->ownerPid === getmypid()) {
                flock($handle, \LOCK_UN);
            }
        } finally {
            $this->handle = null;
            fclose($handle);
        }
    }

    public function __destruct()
    {
        $this->release();
    }
}
