<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Contract;

use Closure;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\ProjectFilesInterface;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\SnapshotHistory;
use Qualimetrix\Core\FileTarget\FileIdentity;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\PathFactory;
use Qualimetrix\Infrastructure\Cache\CacheClearOutcome;
use Qualimetrix\Infrastructure\Cache\Root\CacheRootUntrusted;
use Qualimetrix\Infrastructure\Cache\Root\DefaultCacheDirectory;
use Qualimetrix\Infrastructure\Cache\Snapshot\Catalog;
use Qualimetrix\Infrastructure\Cache\Snapshot\ProjectFiles;
use Qualimetrix\Infrastructure\Cache\Snapshot\SnapshotRoot;
use Qualimetrix\Infrastructure\Cache\Snapshot\SQLite\DatabaseSchema;
use RuntimeException;

/** Snapshot storage must be resolvable even with the project configuration removed. */
final readonly class SnapshotLocation
{
    /** @param list<string> $keys */
    private function __construct(private AbsolutePath $project, public AbsolutePath $cache, private array $keys) {}

    public static function requireSQLite(): void
    {
        DatabaseSchema::requireSQLite();
    }

    /** Without an override or a user default this run has no history to inspect or protect. */
    public static function isDefined(?string $directory): bool
    {
        return $directory !== null || DefaultCacheDirectory::for(getenv(), \PHP_OS_FAMILY) !== null;
    }

    /** Resolve the reserved subtree without opening or enumerating any history. */
    public static function storageDirectory(?string $directory): AbsolutePath
    {
        [$project, $cache] = self::resolve($directory);

        return (new SnapshotRoot($project, $cache))->snapshots;
    }

    /**
     * @param Closure(FileIdentity): void $protect
     * @param (Closure(Closure(): void): (Closure(): void))|null $registerExhaustion
     */
    public static function open(?string $directory, Closure $protect, ?Closure $registerExhaustion = null): ProjectFilesInterface
    {
        [$root, $cache] = self::resolve($directory);
        $files = new ProjectFiles($root, $cache, registerExhaustion: $registerExhaustion);
        $files->protect($protect);

        return $files;
    }

    /**
     * @param Closure(FileIdentity): void $protect
     * @param (Closure(Closure(): void): (Closure(): void))|null $registerExhaustion
     */
    public static function openForClear(?string $directory, Closure $protect, ?Closure $registerExhaustion = null): ProjectFilesInterface
    {
        $location = self::prepareClear($directory);
        $files = new ProjectFiles($location->project, $location->cache, registerExhaustion: $registerExhaustion);
        $files->protect($protect);
        foreach ($location->keys as $key) {
            if ($key !== $files->projectKey()) {
                (new ProjectFiles($location->project, $location->cache, $key))->protect($protect);
            }
        }

        return $files;
    }

    /** Inspect the root before either part of an explicit cache clear can mutate it. */
    public static function prepareClear(?string $directory): self
    {
        [$project, $cache] = self::resolve($directory);
        $keys = Catalog::projectKeys(new SnapshotRoot($project, $cache));

        return new self($project, $cache, $keys);
    }

    public function clear(int $now): CacheClearOutcome
    {
        $skipped = 0;
        $failure = null;
        foreach ($this->keys as $key) {
            $files = new ProjectFiles($this->project, $this->cache, $key);
            try {
                $skipped += (new SnapshotHistory($files))->clear($now)['skipped'];
            } catch (RuntimeException $error) {
                $failure ??= $error->getMessage();
            }
        }
        if ($skipped > 0) {
            $failure ??= \sprintf('Skipped %d snapshot entries that could not be verified or removed.', $skipped);
        }

        return new CacheClearOutcome($failure === null, $skipped, $this->cache->value(), $failure);
    }

    /** @return array{AbsolutePath, AbsolutePath} */
    private static function resolve(?string $directory): array
    {
        $cwd = getcwd();
        $canonical = $cwd === false ? false : realpath($cwd);
        if ($canonical === false) {
            throw new CacheRootUntrusted('Cannot resolve the project root.');
        }
        $root = AbsolutePath::fromString($canonical);
        $cache = $directory === null ? DefaultCacheDirectory::for(getenv(), \PHP_OS_FAMILY) : PathFactory::fromCliArgument($directory, $root);

        return [$root, $cache ?? throw new CacheRootUntrusted('No snapshot cache directory. Set XDG_CACHE_HOME or use --cache-dir.')];
    }
}
