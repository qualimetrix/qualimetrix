<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot;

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
        if (!is_dir($path) || !is_executable($path) || realpath($path) !== $path) {
            throw new RuntimeException('Missing, inaccessible or indirect snapshot directory: ' . $path);
        }
        $reason = CacheLocationJudgement::trustReason($directory);
        if ($reason !== null) {
            throw new CacheRootUntrusted($reason);
        }

        return true;
    }

    private static function missing(string $path): bool
    {
        [$stat, $warning] = NativeCall::attempt(static fn() => lstat($path));
        if ($stat !== false && $warning === null) {
            return false;
        }

        // Ask Core to prove the first missing component through a searchable parent.
        // A failed stat of the full path can also mean an inaccessible ancestor.
        $candidate = $path;
        $parent = \dirname($candidate);
        while ($parent !== '/' && !file_exists($parent) && !is_link($parent)) {
            $candidate = $parent;
            $parent = \dirname($candidate);
        }
        if (realpath($parent) !== $parent || TargetPath::resolve($candidate)->kind !== TargetKind::Absent) {
            throw new CacheRootUntrusted('Cannot verify snapshot directory absence: ' . $path);
        }

        return true;
    }

    public static function isProjectKey(string $key): bool
    {
        return preg_match('/\A[0-9a-f]{64}\z/', $key) === 1;
    }
}
