<?php

declare(strict_types=1);

namespace Qualimetrix\Core\FileTarget\Publication;

use InvalidArgumentException;
use LogicException;
use Qualimetrix\Core\FileTarget\FileTargetFailure;
use Qualimetrix\Core\FileTarget\FileTargetFailureKind;
use Qualimetrix\Core\FileTarget\Resolution\ResolvedTarget;
use Throwable;

final class HeldLock
{
    /** @var resource|null */
    private mixed $handle = null;
    private bool $pending = true;
    private bool $released = false;
    private bool $attempted = false;
    private bool $cleanupFailed = false;
    private ?LockFile $held = null;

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
        $this->acquireOnce($target, $timeoutSeconds, null);
    }

    public function acquireSharedExisting(ResolvedTarget $target, float $timeoutSeconds): void
    {
        $this->acquireOnce($target, $timeoutSeconds, \LOCK_SH);
    }

    public function acquireExclusiveExisting(ResolvedTarget $target, float $timeoutSeconds): void
    {
        $this->acquireOnce($target, $timeoutSeconds, \LOCK_EX);
    }

    /** @param int<1, 2>|null $existingMode */
    private function acquireOnce(ResolvedTarget $target, float $timeoutSeconds, ?int $existingMode): void
    {
        $this->assertActive($target);
        if (!$this->pending) {
            throw new LogicException('Lock acquisition has already been attempted');
        }
        $this->pending = false;
        try {
            $file = new LockFile($target);
            if ($existingMode === null) {
                $this->waitForLock($file, $timeoutSeconds);
            } else {
                $this->waitForExisting($file, $timeoutSeconds, $existingMode);
                $this->held = $file;
            }
        } catch (Throwable $error) {
            $this->finish();
            throw $error;
        }
    }

    public function assertHeld(): void
    {
        $file = $this->held ?? throw new FileTargetFailure(FileTargetFailureKind::IdentityChanged, 'lock', 'no existing lock is held');
        try {
            $this->verifyExisting($file);
        } catch (Throwable $error) {
            $this->finish();
            throw $error;
        }
    }

    /** @param int<1, 2> $mode */
    private function waitForExisting(LockFile $file, float $seconds, int $mode): void
    {
        if (!is_finite($seconds) || $seconds < 0) {
            throw new InvalidArgumentException('Lock timeout must be finite and nonnegative.');
        }
        $deadline = hrtime(true) / 1e9 + $seconds;
        $file->verifyPath();
        $this->assertActive($file->target);
        $handle = $this->handle = $file->open($file->target->spelling);
        $this->verifyExisting($file);
        do {
            $this->assertActive($file->target);
            $this->attempted = true;
            $locked = $file->tryLock($handle, $mode, FileTargetFailureKind::LockFailed);
            // Even the last contended attempt may refer to an unlinked file.
            $this->verifyExisting($file);
            if ($locked) {
                return;
            }
            $remaining = $deadline - hrtime(true) / 1e9;
            if ($remaining <= 0) {
                break;
            }
            usleep((int) min(10_000, $remaining * 1e6));
            $this->verifyExisting($file);
        } while (hrtime(true) / 1e9 < $deadline);

        $this->assertActive($file->target);
        throw new FileTargetFailure(FileTargetFailureKind::LockBusy, $file->target->spelling, 'lock is still held by another owner');
    }

    private function verifyExisting(LockFile $file): void
    {
        $this->assertActive($file->target);
        $file->verifyExisting($this->handle);
        $this->assertActive($file->target);
    }

    private function assertActive(ResolvedTarget $target): void
    {
        if ($this->released || $this->ownerPid !== getmypid()) {
            throw new FileTargetFailure(FileTargetFailureKind::IdentityChanged, $target->spelling, 'lock is no longer owned by this process');
        }
    }

    private function waitForLock(LockFile $file, float $timeoutSeconds): void
    {
        $file->verifyInitialTarget();
        $deadline = hrtime(true) / 1e9 + $timeoutSeconds;
        do {
            $path = $file->ordinaryPath(fn() => $this->assertActive($file->target));
            $this->assertActive($file->target);
            $this->handle = $file->open($path);
            $this->assertActive($file->target);
            $this->attempted = true;
            $locked = $file->tryLock($this->handle, \LOCK_EX, FileTargetFailureKind::Unopenable);
            $this->assertActive($file->target);
            $matches = $locked && $file->matchesName($this->handle, $path);
            $this->assertActive($file->target);
            if ($matches) {
                return;
            }
            $failure = $this->closeHandle();
            if ($failure !== null) {
                throw $failure;
            }
            usleep(10_000);
        } while (hrtime(true) / 1e9 < $deadline);

        $this->assertActive($file->target);
        throw new FileTargetFailure(FileTargetFailureKind::Unopenable, $file->target->spelling, \sprintf('could not acquire the exclusive lock within %g seconds; another process may hold it', $timeoutSeconds));
    }

    public function release(): void
    {
        $failure = $this->finish();
        if ($failure !== null) {
            throw $failure;
        }
    }

    public function cleanupFailed(): bool
    {
        return $this->cleanupFailed;
    }

    private function finish(): ?Throwable
    {
        $this->released = true;
        $this->held = null;

        return $this->closeHandle();
    }

    private function closeHandle(): ?Throwable
    {
        $handle = $this->handle;
        if ($handle === null) {
            return null;
        }
        // A signal handler can re-enter release while unlocking.
        $this->handle = null;
        $attempted = $this->attempted;
        $this->attempted = false;
        $failure = null;
        try {
            if ($attempted && $this->ownerPid === getmypid() && !flock($handle, \LOCK_UN)) {
                $this->cleanupFailed = true;
            }
        } catch (Throwable $error) {
            $this->cleanupFailed = true;
            $failure = $error;
        }
        try {
            if (!fclose($handle)) {
                $this->cleanupFailed = true;
            }
        } catch (Throwable $error) {
            $this->cleanupFailed = true;
            $failure ??= $error;
        }

        return $failure;
    }

    public function __destruct()
    {
        $this->finish();
    }
}
