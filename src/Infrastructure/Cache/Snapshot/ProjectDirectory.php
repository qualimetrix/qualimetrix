<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot;

use Closure;
use Qualimetrix\Core\FileTarget\FileIdentity;
use Qualimetrix\Core\FileTarget\NativeCall;
use Qualimetrix\Core\FileTarget\Publication\HeldLock;
use Qualimetrix\Core\FileTarget\Resolution\ResolvedTarget;
use Qualimetrix\Core\FileTarget\Resolution\TargetPath;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Cache\Root\CacheRootUntrusted;
use RuntimeException;

final readonly class ProjectDirectory
{
    public string $key;
    public AbsolutePath $path;
    private SnapshotRoot $root;

    public function __construct(AbsolutePath $project, ?AbsolutePath $root, ?string $existingKey = null)
    {
        if ($root === null) {
            throw new CacheRootUntrusted('No snapshot cache directory. Set XDG_CACHE_HOME or use --cache-dir.');
        }
        if ($existingKey !== null && !SnapshotRoot::isProjectKey($existingKey)) {
            throw new RuntimeException('Invalid snapshot project key.');
        }
        $this->root = new SnapshotRoot($project, $root);
        $this->key = $existingKey ?? hash('sha256', $project->value());
        $this->path = AbsolutePath::fromString($this->root->snapshots->value() . '/' . $this->key);
    }

    public function exists(): bool
    {
        return $this->inspect(false);
    }

    /** Bind a batch of literal catalog names to the directory judged under the project lock. */
    public static function identity(string $directory): FileIdentity
    {
        clearstatcache(true, $directory);
        [$stat, $warning] = NativeCall::attempt(static fn() => lstat($directory));
        if ($stat === false || $warning !== null || $stat['ino'] === 0 || ($stat['mode'] & 0170000) !== 0040000) {
            throw new RuntimeException('Cannot identify the snapshot directory.');
        }

        return FileIdentity::fromStat($stat);
    }

    public function check(bool $canCreateDirectories): void
    {
        if (!$this->inspect($canCreateDirectories)) {
            throw new RuntimeException('Missing snapshot directory.');
        }
    }

    private function inspect(bool $canCreateDirectories): bool
    {
        if (!$this->root->inspect($canCreateDirectories) || !SnapshotRoot::directory($this->path, $canCreateDirectories)) {
            return false;
        }
        $mode = fileperms($this->path->value());
        if ($mode === false || ($mode & 0077) !== 0) {
            throw new CacheRootUntrusted('Snapshot project directory must be private.');
        }

        return true;
    }

    /**
     * @template T
     *
     * @param Closure(): T $operation
     *
     * @return T
     */
    public function locked(bool $canCreateLock, Closure $operation): mixed
    {
        $this->check(false);
        $path = $this->path->value() . '/.lock';
        $target = TargetPath::resolve($path);
        if ($target->path?->value() !== $path || !($target->identity?->isRegularFile() ?? $canCreateLock)) {
            throw new RuntimeException('Missing or unsafe snapshot lock.');
        }
        $lock = HeldLock::pending();
        try {
            $lock->acquireFor($target, 10.0);
            $held = self::verifyLock($target);
            $result = $operation();
            self::verifyLock($held);

            return $result;
        } finally {
            $lock->release();
        }
    }

    private static function verifyLock(ResolvedTarget $target): ResolvedTarget
    {
        $now = TargetPath::resolve($target->spelling);
        $matches = $target->identity === null
            ? self::createdInPlace($target, $now)
            : $target->sameAs($now);
        if (!$matches) {
            throw new RuntimeException('Snapshot lock or project directory changed.');
        }

        return $now;
    }

    private static function createdInPlace(ResolvedTarget $target, ResolvedTarget $now): bool
    {
        $parent = $target->directories[array_key_last($target->directories)]['identity'] ?? null;
        $current = $now->directories[array_key_last($now->directories)]['identity'] ?? null;

        return $now->path?->value() === $target->spelling && $now->identity?->isRegularFile() === true
            && $current !== null && $parent?->sameAs($current) === true;
    }
}
