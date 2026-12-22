<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Root;

use Closure;
use Qualimetrix\Core\FileTarget\Publication\HeldLock;
use Qualimetrix\Core\FileTarget\Publication\StagedReplacement;
use Qualimetrix\Core\FileTarget\Resolution\ResolvedTarget;
use Qualimetrix\Core\FileTarget\Resolution\TargetPath;
use Qualimetrix\Core\FileTarget\TargetKind;
use Throwable;

/** The only bridge from root control names to Core's judged targets. */
final class ControlAccess
{
    private ?HeldLock $writers = null;
    private ?HeldLock $catalog = null;
    private ?ResolvedTarget $barrier = null;

    public function __construct(private readonly RootLifetime $lifetime) {}

    /** @param Closure(): void $verifyStage */
    public function publish(RootDirectory $directory, string $name, string $bytes, Closure $verifyStage): void
    {
        $this->lifetime->claimControl($directory, $name);
        $path = $directory->path->value() . '/' . $name;
        $absent = self::literal($path, TargetKind::Absent);
        $this->lifetime->guard();
        $stage = StagedReplacement::create($directory->path);
        try {
            $stage->seal([$bytes]);
            $verifyStage();
            $stage->publishNew($absent, $this->lifetime->guard(...));
        } finally {
            try {
                $stage->discard();
            } catch (Throwable $failure) {
                $this->lifetime->recordCleanup($failure);
            }
        }
        $this->lifetime->checkCleanup();
    }

    public function acquire(ControlFile $writers, ControlFile $catalog, float $deadline, BarrierMode $mode): void
    {
        $this->lifetime->guard();
        $this->barrier = self::target($writers);
        $this->writers = HeldLock::pending();
        $this->lifetime->guard();
        if ($mode === BarrierMode::Exclusive) {
            $this->writers->acquireExclusiveExisting($this->barrier, self::remaining($deadline));
        } else {
            $this->writers->acquireSharedExisting($this->barrier, self::remaining($deadline));
        }
        $this->writers->assertHeld();
        $target = self::target($catalog);
        $this->catalog = HeldLock::pending();
        $this->lifetime->guard();
        $this->catalog->acquireExclusiveExisting($target, self::remaining($deadline));
        $this->verify($writers, $catalog);
    }

    public function verify(ControlFile $writers, ControlFile $catalog): void
    {
        $this->lifetime->guard();
        if ($this->catalog === null || $this->writers === null) {
            throw new RootFailure(RootRefusal::Unsafe);
        }
        $this->catalog->assertHeld();
        // assertHeld self-releases on failure. Keep the private barrier held until catalog closes.
        if ($this->barrier?->sameAs(self::target($writers)) !== true) {
            throw new RootFailure(RootRefusal::Unsafe);
        }
        $writers->verify();
        $catalog->verify();
        $this->lifetime->guard();
    }

    public function release(): void
    {
        foreach ([$this->catalog, $this->writers] as $lock) {
            try {
                $lock?->release();
            } catch (Throwable $failure) {
                $this->lifetime->recordCleanup($failure);
            }
        }
        if ($this->catalog?->cleanupFailed() === true || $this->writers?->cleanupFailed() === true) {
            $this->lifetime->recordCleanup(new RootFailure(RootRefusal::Unavailable));
        }
    }

    private static function literal(string $path, TargetKind $kind): ResolvedTarget
    {
        $target = TargetPath::resolve($path);
        if ($target->kind !== $kind || $target->path?->value() !== $path) {
            throw new RootFailure(RootRefusal::Unsafe);
        }

        return $target;
    }

    private static function target(ControlFile $file): ResolvedTarget
    {
        $target = self::literal($file->path, TargetKind::Regular);
        if ($target->identity?->sameAs($file->identity) !== true) {
            throw new RootFailure(RootRefusal::Unsafe);
        }

        return $target;
    }

    private static function remaining(float $deadline): float
    {
        return max(0.0, $deadline - hrtime(true) / 1e9);
    }
}
