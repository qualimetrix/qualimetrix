<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot;

use Closure;
use Qualimetrix\Core\FileTarget\Publication\HeldLock;
use Qualimetrix\Core\FileTarget\Resolution\ResolvedTarget;
use Qualimetrix\Core\FileTarget\Resolution\TargetPath;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Cache\CacheLayout;
use Qualimetrix\Infrastructure\Cache\Root\CacheLocationJudgement;
use Qualimetrix\Infrastructure\Cache\Root\CacheRootUntrusted;
use RuntimeException;

final readonly class ProjectDirectory
{
    public string $key;
    public AbsolutePath $path;
    private AbsolutePath $root;

    public function __construct(private AbsolutePath $project, ?AbsolutePath $root)
    {
        if ($root === null) {
            throw new CacheRootUntrusted('No snapshot cache directory. Set XDG_CACHE_HOME or use --cache-dir.');
        }
        $this->root = $root;
        $this->key = hash('sha256', $project->value());
        $this->path = AbsolutePath::fromString($root->value() . '/snapshots/' . $this->key);
    }

    public function check(bool $canCreateDirectories): void
    {
        clearstatcache(true);
        $this->checkRoot();
        foreach ([$this->root->value(), \dirname($this->path->value()), $this->path->value()] as $path) {
            if ($canCreateDirectories) {
                CacheLayout::ensureDirectory($path);
            }
            if (!is_dir($path) || realpath($path) !== $path) {
                throw new RuntimeException('Missing or indirect snapshot directory: ' . $path);
            }
            $reason = CacheLocationJudgement::trustReason(AbsolutePath::fromString($path));
            if ($reason !== null) {
                throw new CacheRootUntrusted($reason);
            }
        }
        $mode = fileperms($this->path->value());
        if ($mode === false || ($mode & 0077) !== 0) {
            throw new CacheRootUntrusted('Snapshot project directory must be private.');
        }
    }

    private function checkRoot(): void
    {
        $reason = CacheLocationJudgement::reason($this->root, $this->project);
        if ($reason !== null) {
            throw new CacheRootUntrusted($reason);
        }
        // Reject indirect ancestors before recursive creation can follow them.
        $existing = $this->root->value();
        while ($existing !== '/' && !file_exists($existing) && !is_link($existing)) {
            $existing = \dirname($existing);
        }
        if (realpath($existing) !== $existing) {
            throw new CacheRootUntrusted('Snapshot storage requires a physical cache directory.');
        }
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
