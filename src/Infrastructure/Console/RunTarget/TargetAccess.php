<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\RunTarget;

use LogicException;
use Qualimetrix\Core\FileTarget\FileIdentity;
use Qualimetrix\Core\FileTarget\FileTargetFailure;
use Qualimetrix\Core\FileTarget\FileTargetFailureKind;

use Qualimetrix\Core\FileTarget\NativeCall;
use Qualimetrix\Core\FileTarget\Resolution\ResolvedTarget;
use Qualimetrix\Core\FileTarget\Resolution\TargetPath;
use Qualimetrix\Core\FileTarget\TargetKind;
use Qualimetrix\Infrastructure\Console\Refusal\EnvironmentRefusal;

/** The access verdict available before a console run opens its target. */
final class TargetAccess
{
    /** @return list<string> */
    public static function exposureWarnings(ResolvedTarget $target, ?string $option): array
    {
        $label = $option === null
            ? 'Baseline destination ' . $target->spelling
            : \sprintf('File target %s (%s)', $target->spelling, $option);
        $warnings = [];
        foreach ($target->exposure as $exposure) {
            $warnings[] = \sprintf(
                '%s passes through %s, which can be changed by %s.',
                $label,
                $exposure->directory,
                $exposure->changedBy,
            );
        }

        return $warnings;
    }

    /** @param array<string, ResolvedTarget> $judged */
    public static function assertOutsideSnapshotStorage(array $judged, string $directory): void
    {
        [$stat] = NativeCall::attempt(static fn() => stat($directory));
        $root = $stat === false ? null : FileIdentity::fromStat($stat);
        foreach ($judged as $target) {
            $path = $target->path?->value();
            if (TargetCollisions::within($path, $directory) || ($root !== null && self::hasAncestor($target, $root))) {
                throw EnvironmentRefusal::aboutFile($target->spelling, 'use', 'snapshot storage is reserved');
            }
        }
    }

    private static function hasAncestor(ResolvedTarget $target, FileIdentity $root): bool
    {
        // The walk also records directories left through ".." or an absolute symlink.
        foreach ($target->directories as $directory) {
            if ($root->sameAs($directory['identity']) && TargetCollisions::within($target->path?->value(), $directory['path'])) {
                return true;
            }
        }

        return false;
    }

    public static function observe(mixed $spelling): ?TargetIdentity
    {
        if (\is_int($spelling)) {
            $spelling = (string) $spelling;
        }
        if (!\is_string($spelling) || $spelling === '' || str_contains($spelling, "\0")) {
            return null;
        }
        try {
            return self::input($spelling);
        } catch (FileTargetFailure) {
            // Normal target judgement retains its place in the refusal order.
            return null;
        }
    }

    public static function input(string $spelling): TargetIdentity
    {
        return self::identity(TargetPath::resolve($spelling));
    }

    /**
     * @param array<string, ResolvedTarget> $judged
     *
     * @return array<string, TargetIdentity>
     */
    public static function identities(array $judged): array
    {
        return array_map(self::identity(...), $judged);
    }

    public static function identity(ResolvedTarget $target): TargetIdentity
    {
        return new TargetIdentity(
            $target->spelling,
            $target->path,
            $target->descriptor,
            $target->descriptor === null ? $target->identity : null,
        );
    }

    public static function inspect(string $spelling): ResolvedTarget
    {
        if (str_ends_with($spelling, '/')) {
            throw new FileTargetFailure(FileTargetFailureKind::Directory, $spelling, 'target is a directory');
        }

        $target = TargetPath::resolve($spelling);
        if ($target->kind === TargetKind::Descriptor) {
            self::assertDescriptorAccessible($target);
        } else {
            self::assertPathAccessible($target);
        }

        return $target;
    }

    private static function assertDescriptorAccessible(ResolvedTarget $target): void
    {
        $identity = self::identity($target);
        if ($identity->physical() === null) {
            throw new FileTargetFailure(FileTargetFailureKind::ForeignDescriptor, $target->spelling, 'descriptor is not open in this process');
        }
        if ($identity->descriptorWritable() === false) {
            throw new FileTargetFailure(FileTargetFailureKind::Unopenable, $target->spelling, 'descriptor is open only for reading');
        }
    }

    private static function assertPathAccessible(ResolvedTarget $target): void
    {
        $path = $target->path?->value() ?? throw new LogicException('Path target has no path');
        if ($target->kind === TargetKind::Absent) {
            self::assertParentCanCreate($target->spelling, $path);

            return;
        }

        if (!is_writable($path)) {
            throw new FileTargetFailure(FileTargetFailureKind::Unopenable, $target->spelling, 'target is not writable');
        }
    }

    private static function assertParentCanCreate(string $spelling, string $path): void
    {
        $parent = \dirname($path);
        if (!is_writable($parent) || !is_executable($parent)) {
            throw new FileTargetFailure(FileTargetFailureKind::Unopenable, $spelling, 'parent directory cannot create the target', $parent);
        }
    }
}
