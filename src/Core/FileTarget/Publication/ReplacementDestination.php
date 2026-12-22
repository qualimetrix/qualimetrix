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
use Qualimetrix\Core\FileTarget\SiblingCreation;
use Qualimetrix\Core\FileTarget\TargetKind;
use Qualimetrix\Core\FileTarget\TemporarySibling;
use Qualimetrix\Core\Path\AbsolutePath;

/** @internal The original judgement remains authoritative across callbacks and mode changes. */
final readonly class ReplacementDestination
{
    public function __construct(private ResolvedTarget $target) {}

    public static function reservation(AbsolutePath $directory, FileIdentity $expectedParent, string $leaf): SiblingCreation
    {
        if (!TemporarySibling::ownsName($leaf)) {
            throw new FileTargetFailure(FileTargetFailureKind::Unopenable, $directory->value(), 'invalid reserved file name');
        }
        // Resolution without native ownership can create a diagnostic sibling.
        if (!\extension_loaded('posix') || !\function_exists('posix_geteuid')) {
            throw new FileTargetFailure(FileTargetFailureKind::OwnerUnknown, $directory->value(), 'reserved files require a native effective uid');
        }
        $path = AbsolutePath::fromString(rtrim($directory->value(), '/') . '/' . $leaf);
        $creation = new SiblingCreation($path, $expectedParent, posix_geteuid());
        $target = TargetPath::resolve($path->value());
        if ($target->kind !== TargetKind::Absent || $target->path?->value() !== $path->value()) {
            throw new FileTargetFailure(FileTargetFailureKind::IdentityChanged, $path->value(), 'reservation requires a literal absent name');
        }

        return $creation;
    }

    public static function assertPhysicalDirectory(AbsolutePath $directory): void
    {
        clearstatcache(true);
        if (realpath($directory->value()) !== $directory->value()) {
            throw new FileTargetFailure(FileTargetFailureKind::IdentityChanged, $directory->value(), 'staging requires a physical directory');
        }
    }

    public function assertPrepared(): void
    {
        $pid = getmypid();
        $now = $this->resolve();
        if ($pid === false || $pid !== getmypid() || !$this->unchanged($now)) {
            throw new FileTargetFailure(FileTargetFailureKind::IdentityChanged, $this->target->spelling, 'target changed before preparation');
        }
    }

    public function validate(TemporarySibling $temporary): string
    {
        $temporary->assertOwner($this->target->spelling);
        $source = $temporary->path()->value();
        $path = $this->target->path?->value() ?? throw new LogicException('Replacement path is missing');
        $now = $this->resolve();
        $temporary->assertOwner($this->target->spelling);
        if (!$this->unchanged($now) || $source === $path || \dirname($path) !== \dirname($source)
            || !\in_array($this->target->kind, [TargetKind::Regular, TargetKind::Absent], true)) {
            throw new FileTargetFailure(FileTargetFailureKind::IdentityChanged, $this->target->spelling, 'target changed before replacement');
        }

        return $path;
    }

    public function validateSealed(TemporarySibling $temporary, TargetKind $required): string
    {
        $path = $this->target->spelling;
        if ($this->target->kind !== $required || $path !== $this->target->path?->value()) {
            throw new FileTargetFailure(FileTargetFailureKind::IdentityChanged, $path, 'staged publication requires the expected literal name');
        }
        if ($required === TargetKind::Regular) {
            if ($temporary->reservation === null || TemporarySibling::ownsName(strtolower(basename($path)))) {
                throw new FileTargetFailure(FileTargetFailureKind::IdentityChanged, $path, 'replacement requires a reserved source and a permanent destination');
            }
        }

        return $this->validate($temporary);
    }

    public function defaultMode(string $path): int
    {
        if ($this->target->kind === TargetKind::Absent) {
            return 0666 & ~umask();
        }
        clearstatcache(true, $path);
        [$old] = NativeCall::attempt(static fn() => lstat($path));
        if ($old === false || $this->target->identity?->sameAs(FileIdentity::fromStat($old)) !== true) {
            throw new FileTargetFailure(FileTargetFailureKind::IdentityChanged, $this->target->spelling, 'target disappeared before replacement');
        }

        return $old['mode'] & 07777;
    }

    private function resolve(): ResolvedTarget
    {
        return TargetPath::resolve($this->target->spelling, $this->target->membership());
    }

    private function unchanged(ResolvedTarget $now): bool
    {
        return $this->target->sameAs($now)
            && array_column($this->target->exposure, 'directory') === array_column($now->exposure, 'directory')
            && array_column($this->target->exposure, 'changedBy') === array_column($now->exposure, 'changedBy');
    }
}
