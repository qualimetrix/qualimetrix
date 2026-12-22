<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Root;

use InvalidArgumentException;
use LogicException;
use Qualimetrix\Core\FileTarget\FileTargetFailure;
use Qualimetrix\Core\FileTarget\FileTargetFailureKind;
use Qualimetrix\Core\Path\AbsolutePath;
use Throwable;

/** One non-transferable initialization or writer lease. Call release in finally. */
final class SnapshotRoot
{
    private readonly RootLifetime $lifetime;
    private readonly ControlAccess $access;
    private ?ControlSet $controls = null;
    private ?RootState $state = null;

    private function __construct(private readonly AbsolutePath $parent, private readonly AbsolutePath $working)
    {
        $this->lifetime = new RootLifetime();
        $this->access = new ControlAccess($this->lifetime);
    }

    private function __clone() {}

    public static function pending(AbsolutePath $parent, AbsolutePath $working): self
    {
        return new self($parent, $working);
    }

    public function initialize(float $timeoutSeconds): RootState
    {
        $this->start();
        try {
            $deadline = $this->deadline($timeoutSeconds);
            $bootstrap = new RootBootstrap($this->lifetime, $this->access);
            $this->state = $this->initializeOnce($bootstrap, $deadline);
            $this->lifetime->guard();
        } catch (FileTargetFailure $failure) {
            throw self::refusal($failure);
        } finally {
            $this->finish();
        }
        $this->lifetime->checkOutcome();

        return $this->state;
    }

    private function initializeOnce(RootBootstrap $bootstrap, float $deadline): RootState
    {
        $directory = $this->inspect();
        try {
            return $bootstrap->initialize($directory, $deadline);
        } catch (RootFailure $failure) {
            if ($failure->reason !== RootRefusal::Busy || $directory->identity !== null || $this->lifetime->isCreator()) {
                throw $failure;
            }
            // A rival won mkdir. Never make another creation attempt on this operation.
            $existing = $this->inspect();
            if ($existing->identity === null) {
                throw $failure;
            }

            return $bootstrap->initialize($existing, $deadline);
        }
    }

    public function enterWriter(float $timeoutSeconds): void
    {
        $this->enter($timeoutSeconds, BarrierMode::Shared);
    }

    public function enterExclusive(float $timeoutSeconds): void
    {
        $this->enter($timeoutSeconds, BarrierMode::Exclusive);
    }

    private function enter(float $seconds, BarrierMode $mode): void
    {
        $this->start();
        try {
            $deadline = $this->deadline($seconds);
            $directory = $this->inspect();
            if ($directory->identity === null) {
                throw new RootFailure(RootRefusal::Absent);
            }
            $files = ControlSet::complete($directory);
            $this->access->acquire($files->writers, $files->catalog, $deadline, $mode);
            $this->state = $files->activeState($this->access);
            $this->controls = $files;
            $this->lifetime->retain();
        } catch (Throwable $failure) {
            $this->finish();
            throw $failure instanceof FileTargetFailure ? self::refusal($failure) : $failure;
        }
    }

    public function assertActive(): void
    {
        $files = $this->controls ?? throw new LogicException('No snapshot lease is held.');
        $this->lifetime->begin();
        try {
            if ($files->activeState($this->access)->generation !== $this->state?->generation) {
                throw new RootFailure(RootRefusal::Unsafe);
            }
            $this->lifetime->retain();
        } catch (Throwable $failure) {
            $this->finish();
            throw $failure instanceof FileTargetFailure ? self::refusal($failure) : $failure;
        }
    }

    public function cancel(): void
    {
        $this->lifetime->cancel();
    }

    public function release(): void
    {
        if ($this->lifetime->requestRelease()) {
            $this->finish();
            $this->lifetime->checkCleanup();
        }
    }

    public function completed(): bool
    {
        return $this->state !== null;
    }

    public function cleanupFailed(): bool
    {
        return $this->lifetime->cleanupFailed();
    }

    public function __destruct()
    {
        if ($this->lifetime->requestRelease()) {
            $this->finish();
        }
    }

    private function start(): void
    {
        if ($this->controls !== null) {
            throw new LogicException('Snapshot lease already held.');
        }
        $this->lifetime->begin();
    }

    private function deadline(float $seconds): float
    {
        if (!is_finite($seconds) || $seconds < 0) {
            throw new InvalidArgumentException('Snapshot lock timeout must be finite and nonnegative.');
        }
        $this->lifetime->guard();

        return hrtime(true) / 1e9 + $seconds;
    }

    private function inspect(): RootDirectory
    {
        return RootDirectory::inspect($this->parent, $this->working);
    }

    private function finish(): void
    {
        $this->lifetime->close();
        $this->controls = null;
        $this->access->release();
    }

    private static function refusal(FileTargetFailure $failure): RootFailure
    {
        return new RootFailure(match ($failure->kind) {
            FileTargetFailureKind::LockBusy => RootRefusal::Busy,
            FileTargetFailureKind::IdentityChanged, FileTargetFailureKind::Appeared => RootRefusal::Unsafe,
            default => RootRefusal::Unavailable,
        }, $failure);
    }
}
