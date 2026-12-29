<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Root;

use Qualimetrix\Core\FileTarget\FileTargetFailure;
use Qualimetrix\Core\FileTarget\FileTargetFailureKind;
use Qualimetrix\Core\FileTarget\Resolution\TargetPath;
use Qualimetrix\Core\FileTarget\TargetKind;
use Qualimetrix\Core\Path\AbsolutePath;

final class CacheDirectoryEligibility
{
    public static function unusableMessage(AbsolutePath $directory): ?string
    {
        $reason = self::unusableReason($directory);
        if ($reason === null) {
            return null;
        }

        return \sprintf(
            'Cache directory "%s" is not writable or cannot be created: %s Point cache.dir (or --cache-dir)'
            . ' at a writable path, or disable the cache with --no-cache.',
            $directory->value(),
            $reason,
        );
    }

    private static function unusableReason(AbsolutePath $directory): ?string
    {
        $nearest = self::nearestExistingComponent($directory->value());
        if ($nearest === null) {
            return 'No existing parent directory can be inspected.';
        }
        if (!is_dir($nearest)) {
            return \sprintf('The existing path component "%s" is not a directory.', $nearest);
        }

        return self::targetReason($nearest) ?? self::accessReason($nearest);
    }

    private static function nearestExistingComponent(string $path): ?string
    {
        while (!file_exists($path) && !is_link($path)) {
            $parent = \dirname($path);
            if ($parent === $path) {
                return null;
            }
            $path = $parent;
        }

        return $path;
    }

    private static function targetReason(string $path): ?string
    {
        try {
            self::targetKind($path);
        } catch (FileTargetFailure $failure) {
            return $failure->getMessage();
        }

        return null;
    }

    /** A directory may have appeared since the caller observed a missing component. */
    public static function isAbsent(string $path): bool
    {
        return match (self::targetKind($path)) {
            TargetKind::Absent => true,
            null => false,
            default => throw new CacheRootUntrusted('Expected a directory or an absent cache path: ' . $path),
        };
    }

    /** Core reports a directory as a refusal because it cannot be a file target. */
    private static function targetKind(string $path): ?TargetKind
    {
        try {
            return TargetPath::resolve($path)->kind;
        } catch (FileTargetFailure $failure) {
            if ($failure->kind !== FileTargetFailureKind::Directory) {
                throw $failure;
            }

            return null;
        }
    }

    private static function accessReason(string $path): ?string
    {
        if (!is_writable($path)) {
            return \sprintf('The nearest existing directory "%s" is not writable.', $path);
        }
        if (!is_executable($path)) {
            return \sprintf('The nearest existing directory "%s" is not searchable.', $path);
        }

        return null;
    }
}
