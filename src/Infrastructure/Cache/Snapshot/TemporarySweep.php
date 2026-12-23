<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot;

use Qualimetrix\Core\FileTarget\FileIdentity;
use Qualimetrix\Core\FileTarget\NativeCall;
use Qualimetrix\Core\FileTarget\TemporarySibling;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Cache\SweepPolicy;

final class TemporarySweep
{
    /** Avoid creating a lock in an otherwise unrelated directory. */
    public static function hasCandidates(AbsolutePath $directory): bool
    {
        foreach (Catalog::names($directory) as $name) {
            if (TemporarySibling::ownsName($name)) {
                return true;
            }
        }

        return false;
    }

    /** @return array{removed:int, skipped:int} */
    public static function run(AbsolutePath $directory, int $now): array
    {
        $cutoff = $now - SweepPolicy::default()->maxAgeSeconds;
        $parent = ProjectDirectory::identity($directory->value());
        $removed = $skipped = 0;
        foreach (Catalog::names($directory) as $name) {
            if (!TemporarySibling::ownsName($name)) {
                continue;
            }
            $path = $directory->value() . '/' . $name;
            [$selected, $mtime] = self::inspect($path);
            if ($mtime >= $cutoff) {
                continue;
            }
            if ($selected !== null && self::remove($path, $selected, $parent, $cutoff)) {
                ++$removed;
            } else {
                ++$skipped;
            }
        }

        return compact('removed', 'skipped');
    }

    private static function remove(string $path, FileIdentity $selected, FileIdentity $parent, int $cutoff): bool
    {
        if (!$parent->sameAs(ProjectDirectory::identity(\dirname($path)))) {
            return false;
        }
        [$current, $mtime] = self::inspect($path);
        if ($mtime >= $cutoff || $current?->sameAs($selected) !== true) {
            return false;
        }
        [$removed] = NativeCall::attempt(static fn() => unlink($path));

        return $removed;
    }

    /** @return array{?FileIdentity, int} */
    private static function inspect(string $path): array
    {
        clearstatcache(true, $path);
        [$stat, $warning] = NativeCall::attempt(static fn() => lstat($path));

        return [$warning === null ? FileIdentity::ofRegularFile($stat) : null, $stat['mtime'] ?? 0];
    }
}
