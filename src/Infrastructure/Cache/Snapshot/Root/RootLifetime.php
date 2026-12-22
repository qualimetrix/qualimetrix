<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Root;

use LogicException;
use Throwable;

/** Reentrant cancellation must never release the barrier from inside catalog cleanup. */
final class RootLifetime
{
    private bool $working = false;
    private bool $closed = false;
    private bool $cancelled = false;
    private bool $elected = false;
    private ?RootDirectory $created = null;
    private int $nextControl = 0;
    private ?Throwable $cleanup = null;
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
        $this->working = false;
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
        if ($this->created !== $directory || (['writers', 'catalog', 'state'][$this->nextControl] ?? null) !== $name) {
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
        if (!$this->elected && $this->cancelled) {
            throw new RootFailure(RootRefusal::Cancelled);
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

    public function recordCleanup(Throwable $failure): void
    {
        $this->cleanup ??= $failure;
    }

    public function cleanupFailed(): bool
    {
        return $this->cleanup !== null;
    }

    public function checkCleanup(): void
    {
        if ($this->cleanup !== null) {
            $this->checkOutcome();
        }
    }

    public function checkOutcome(): void
    {
        if ($this->cancelled) {
            throw new RootFailure(RootRefusal::Cancelled);
        }
        if ($this->cleanup !== null) {
            throw new RootFailure(RootRefusal::Unavailable, $this->cleanup);
        }
    }
}
