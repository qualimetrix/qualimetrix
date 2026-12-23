<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Root;

use InvalidArgumentException;
use LogicException;
use Throwable;

/** Reentrant cancellation must never release the barrier from inside catalog cleanup. */
final class RootLifetime
{
    private bool $working = false;
    private bool $closed = false;
    public private(set) bool $cancelled = false;
    private bool $deferred = false;
    private bool $elected = false;
    private ?RootDirectory $created = null;
    private int $nextControl = 0;
    private ?Throwable $cleanup = null;
    private bool $cleanupFailed = false;
    private readonly int $pid;

    public function __construct()
    {
        $pid = getmypid();
        if ($pid === false) {
            throw new RootFailure(RootRefusal::Unavailable);
        }
        $this->pid = $pid;
    }

    private function __clone() {}

    public function begin(): void
    {
        if ($this->working || $this->closed) {
            throw new LogicException('Snapshot operation is already in progress or closed.');
        }
        $this->working = true;
    }

    public function retain(): void
    {
        $this->guard();
        $this->end();
    }

    public function end(): void
    {
        $this->working = false;
    }

    public function deadline(float $seconds): float
    {
        self::validateTimeout($seconds);
        $this->guard();

        return hrtime(true) / 1e9 + $seconds;
    }

    public static function validateTimeout(float $seconds): void
    {
        if (!is_finite($seconds) || $seconds < 0) {
            throw new InvalidArgumentException('Snapshot lock timeout must be finite and nonnegative.');
        }
    }

    /** A publication checks cancellation at transition boundaries, after physical verification. */
    public function deferCancellation(): void
    {
        $this->deferred = true;
    }

    public function checkCancellation(): void
    {
        if ($this->cancelled) {
            throw new RootFailure(RootRefusal::Cancelled);
        }
    }

    public function create(RootDirectory $directory): RootDirectory
    {
        if ($this->elected) {
            throw new RootFailure(RootRefusal::Unsafe);
        }

        return $this->created = $directory->create($this->guard(...), function (): void {
            // A failed post-election inspection must never take the rival's path.
            $this->elected = true;
        });
    }

    public function claimControl(RootDirectory $directory, string $name): void
    {
        $this->guard();
        if ($this->created !== $directory || (['writers', 'catalog', 'ledger', 'state'][$this->nextControl] ?? null) !== $name) {
            throw new RootFailure(RootRefusal::Unsafe);
        }
        ++$this->nextControl;
    }

    public function isCreator(): bool
    {
        return $this->elected;
    }

    public function guard(): void
    {
        if ($this->pid !== getmypid() || $this->closed || !$this->working) {
            throw new RootFailure(RootRefusal::Unsafe);
        }
        if (!$this->elected && !$this->deferred) {
            $this->checkCancellation();
        }
    }

    public function cancel(): void
    {
        if (!$this->closed) {
            $this->cancelled = true;
        }
    }

    public function requestRelease(): bool
    {
        if ($this->working) {
            $this->cancel();

            return false;
        }

        return !$this->closed;
    }

    public function close(): void
    {
        $this->closed = true;
        $this->working = false;
    }

    public function recordCleanup(?Throwable $failure): void
    {
        $this->cleanupFailed = true;
        $this->cleanup ??= $failure;
    }

    public function cleanupFailed(): bool
    {
        return $this->cleanupFailed;
    }

    public function checkCleanup(): void
    {
        if ($this->cleanupFailed) {
            $this->checkOutcome();
        }
    }

    public function checkOutcome(): void
    {
        // A publication must distinguish lost authority from cancellation eligible for cleanup.
        if (!$this->deferred) {
            $this->checkCancellation();
        }
        if ($this->cleanupFailed) {
            throw new RootFailure(RootRefusal::Unavailable, $this->cleanup);
        }
    }
}
