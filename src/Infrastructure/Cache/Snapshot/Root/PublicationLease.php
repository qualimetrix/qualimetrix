<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Root;

use Closure;
use LogicException;
use Qualimetrix\Core\Path\AbsolutePath;
use Throwable;

/** Once admitted, keep the same writers lock until the owner stops all mutations and releases it. */
final class PublicationLease
{
    private readonly RootLifetime $lifetime;
    private readonly ControlAccess $access;
    private CatalogInterval $interval;
    private PublicationPhase $phase = PublicationPhase::Pending;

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

    public function enter(float $seconds): void
    {
        $this->requirePhase(PublicationPhase::Pending);
        $this->lifetime->begin();
        try {
            $deadline = $this->lifetime->deadline($seconds);
            $directory = RootDirectory::inspect($this->parent, $this->working);
            $files = ControlSet::acquire($directory, $this->access, $deadline, BarrierMode::Shared);
            $this->lifetime->guard();
            $this->lifetime->deferCancellation();
            $this->interval = new CatalogInterval($files, $this->access);
            $this->lifetime->checkCancellation();
            $this->phase = PublicationPhase::Pair;
            $this->lifetime->end();
        } catch (Throwable $failure) {
            $this->finish();
            throw RootFailure::translate($failure);
        }
    }

    public function assertActive(): void
    {
        $this->requirePhase(PublicationPhase::Pair);
        $this->transition($this->interval->verifyPair(...));
    }

    public function leaveCatalog(): void
    {
        $this->requirePhase(PublicationPhase::Pair);
        $this->transition(function (): void {
            $this->interval->verifyPair();
            if ($this->lifetime->cancelled()) {
                return;
            }
            $this->access->releaseCatalog();
            $this->lifetime->checkCleanup();
            $this->phase = PublicationPhase::Barrier;
        });
    }

    public function assertBarrier(): void
    {
        $this->requirePhase(PublicationPhase::Barrier);
        $this->transition($this->interval->verifyBarrier(...));
    }

    public function reenterCatalog(float $seconds): void
    {
        $this->requirePhase(PublicationPhase::Barrier);
        $this->transition(function () use ($seconds): void {
            $this->interval->join($this->lifetime->deadline($seconds));
            $this->phase = PublicationPhase::Pair;
        }, PublicationPhase::Pair);
    }

    public function enterCleanup(float $seconds): void
    {
        $this->requirePhase(PublicationPhase::Pair, PublicationPhase::Barrier, PublicationPhase::Expired);
        $this->transition(function () use ($seconds): void {
            $deadline = $this->lifetime->deadline($seconds);
            if ($this->phase === PublicationPhase::Pair) {
                $this->interval->verifyPair();
            } else {
                $this->interval->join($deadline);
            }
            $this->phase = PublicationPhase::Cleanup;
        }, PublicationPhase::Cleanup);
    }

    public function assertCleanup(): void
    {
        $this->requirePhase(PublicationPhase::Cleanup);
        $this->transition($this->interval->verifyPair(...), PublicationPhase::Cleanup);
    }

    /** @param Closure(): void $operation */
    private function transition(Closure $operation, ?PublicationPhase $intent = null): void
    {
        $this->lifetime->begin();
        try {
            if ($intent !== PublicationPhase::Cleanup) {
                $this->lifetime->checkCancellation();
            }
            try {
                $this->lifetime->guard();
                $operation();
                $this->lifetime->guard();
            } catch (Throwable $failure) {
                throw $this->failTransition($failure, $intent);
            }
            // Finish validating a newly held pair before reporting cancellation. Cleanup can reuse it.
            if ($intent !== PublicationPhase::Cleanup) {
                $this->lifetime->checkCancellation();
            }
        } finally {
            $this->lifetime->end();
        }
    }

    private function failTransition(Throwable $failure, ?PublicationPhase $intent): Throwable
    {
        $this->access->releaseCatalog();
        $retry = $intent === PublicationPhase::Pair && RootFailure::isLockContention($failure) && !$this->cleanupFailed();
        $this->phase = $retry ? PublicationPhase::Expired : PublicationPhase::Poisoned;

        return RootFailure::translate($failure);
    }

    private function requirePhase(PublicationPhase ...$allowed): void
    {
        if (!\in_array($this->phase, $allowed, true)) {
            throw new LogicException('Publication lease does not authorize this operation.');
        }
    }

    public function cancel(): void
    {
        $this->lifetime->cancel();
    }

    public function cleanupFailed(): bool
    {
        return $this->lifetime->cleanupFailed();
    }

    public function release(): void
    {
        if ($this->lifetime->requestRelease()) {
            $reported = $this->cleanupFailed();
            $this->finish();
            if (!$reported) {
                $this->lifetime->checkCleanup();
            }
        }
    }

    private function finish(): void
    {
        $this->phase = PublicationPhase::Closed;
        $this->lifetime->close();
        $this->access->release();
    }

    public function __destruct()
    {
        if ($this->lifetime->requestRelease()) {
            $this->finish();
        }
    }
}
