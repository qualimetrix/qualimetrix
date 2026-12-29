<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot;

use Qualimetrix\Core\FileTarget\FileTargetFailure;
use Qualimetrix\Core\FileTarget\FileTargetFailureKind;
use Qualimetrix\Core\FileTarget\NativeCall;
use Qualimetrix\Core\FileTarget\Resolution\TargetPath;
use Qualimetrix\Core\FileTarget\TargetKind;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Cache\CacheLayout;
use Qualimetrix\Infrastructure\Cache\Root\CacheLocationJudgement;
use Qualimetrix\Infrastructure\Cache\Root\CacheRootUntrusted;
use RuntimeException;

/** The shared cache root and its reserved snapshot directory. */
final readonly class SnapshotRoot
{
    public AbsolutePath $snapshots;
    private AbsolutePath $cache;

    /** The requested spelling keeps its links so that their trust is still judged. */
    public function __construct(private AbsolutePath $project, private AbsolutePath $requested)
    {
        clearstatcache(true);
        $this->cache = CacheLocationJudgement::physical($requested);
        $this->snapshots = AbsolutePath::fromString($this->cache->value() . '/snapshots');
    }

    public function inspect(bool $canCreateDirectories): bool
    {
        clearstatcache(true);
        $reason = CacheLocationJudgement::reason($this->requested, $this->project);
        if ($reason !== null) {
            throw new CacheRootUntrusted($reason);
        }

        return self::directory($this->cache, $canCreateDirectories)
            && self::directory($this->snapshots, $canCreateDirectories);
    }

    public static function directory(AbsolutePath $directory, bool $canCreate): bool
    {
        $path = $directory->value();
        if (self::missing($path)) {
            if (!$canCreate) {
                return false;
            }
            CacheLayout::ensureDirectory($path);
        }
        self::checkDirectory($directory);

        return true;
    }

    private static function checkDirectory(AbsolutePath $directory): void
    {
        $path = $directory->value();
        if (!is_dir($path) || !is_executable($path) || realpath($path) !== $path) {
            throw new RuntimeException('Missing, inaccessible or indirect snapshot directory: ' . $path);
        }
        $reason = CacheLocationJudgement::trustReason($directory);
        if ($reason !== null) {
            throw new CacheRootUntrusted($reason);
        }
    }

    private static function missing(string $path): bool
    {
        [$stat, $warning] = NativeCall::attempt(static fn() => lstat($path));
        if ($stat !== false && $warning === null) {
            return false;
        }

        // A concurrent mkdir can invalidate the absence proof. Advance only
        // through verified directories, never retry a persistent stat failure.
        $previous = '';
        do {
            $candidate = self::firstMissing($path);
            if (\strlen($candidate) <= \strlen($previous)) {
                throw new CacheRootUntrusted('Cannot verify snapshot directory absence: ' . $path);
            }
            if (self::absent($candidate)) {
                return true;
            }
            $previous = $candidate;
        } while ($candidate !== $path);

        return false;
    }

    private static function firstMissing(string $path): string
    {
        $candidate = $path;
        $parent = \dirname($candidate);
        while ($parent !== '/' && !file_exists($parent) && !is_link($parent)) {
            $candidate = $parent;
            $parent = \dirname($candidate);
        }
        if (realpath($parent) !== $parent) {
            throw new CacheRootUntrusted('Cannot verify snapshot directory absence: ' . $path);
        }

        return $candidate;
    }

    private static function absent(string $candidate): bool
    {
        try {
            if (TargetPath::resolve($candidate)->kind !== TargetKind::Absent) {
                throw new CacheRootUntrusted('Cannot verify snapshot directory absence: ' . $candidate);
            }

            return true;
        } catch (FileTargetFailure $failure) {
            if ($failure->kind !== FileTargetFailureKind::Directory) {
                throw $failure;
            }
        }
        clearstatcache(true, $candidate);
        [$stat, $warning] = NativeCall::attempt(static fn() => lstat($candidate));
        if ($stat === false || $warning !== null || ($stat['mode'] & 0170000) !== 0040000) {
            throw new CacheRootUntrusted('Cannot verify concurrent snapshot directory: ' . $candidate);
        }
        self::checkDirectory(AbsolutePath::fromString($candidate));

        return false;
    }

    public static function isProjectKey(string $key): bool
    {
        return preg_match('/\A[0-9a-f]{64}\z/', $key) === 1;
    }
}
