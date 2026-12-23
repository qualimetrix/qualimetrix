<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Root;

use LogicException;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Cache\Snapshot\Catalog\CatalogObservation;
use Throwable;

/** One non-transferable initialization or writer lease. Call release in finally. */
final class SnapshotRoot
{
    private readonly RootLifetime $lifetime;
    private readonly ControlAccess $access;
    private ?CatalogInterval $controls = null;
    private ?RootState $state = null;
    private bool $observed = false;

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
            $deadline = $this->lifetime->deadline($timeoutSeconds);
            $bootstrap = new RootBootstrap($this->lifetime, $this->access);
            $this->state = $this->initializeOnce($bootstrap, $deadline);
            $this->lifetime->guard();
        } catch (Throwable $failure) {
            throw RootFailure::translate($failure);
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

    /** A point-in-time metadata observation, never a lease or permission to write. */
    public function observeCatalog(float $timeoutSeconds): CatalogObservation
    {
        $this->start();
        try {
            $pid = getmypid();
            $deadline = $this->lifetime->deadline($timeoutSeconds);
            $observation = ControlSet::observe($this->inspect(), $this->access, $deadline);
            $this->lifetime->guard();
        } catch (Throwable $failure) {
            throw RootFailure::translate($failure);
        } finally {
            $this->finish();
        }
        // A fork can resume in the child during descriptor cleanup.
        if ($pid === false || $pid !== getmypid()) {
            throw new RootFailure(RootRefusal::Unsafe);
        }
        $this->lifetime->checkOutcome();
        $this->observed = true;

        return $observation;
    }

    public function enterExclusive(float $timeoutSeconds): void
    {
        $this->enter($timeoutSeconds, BarrierMode::Exclusive);
    }

    private function enter(float $seconds, BarrierMode $mode): void
    {
        $this->start();
        try {
            $deadline = $this->lifetime->deadline($seconds);
            $files = ControlSet::acquire($this->inspect(), $this->access, $deadline, $mode);
            $this->controls = new CatalogInterval($files, $this->access);
            $this->state = $this->controls->initial;
            $this->lifetime->retain();
        } catch (Throwable $failure) {
            $this->finish();
            throw RootFailure::translate($failure);
        }
    }

    public function assertActive(): void
    {
        $files = $this->controls ?? throw new LogicException('No snapshot lease is held.');
        $this->lifetime->begin();
        try {
            $files->verifyPair();
            $this->lifetime->retain();
        } catch (Throwable $failure) {
            $this->finish();
            throw RootFailure::translate($failure);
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
        return $this->state !== null || $this->observed;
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
}
