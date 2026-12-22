<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Root;

use Qualimetrix\Core\FileTarget\FileIdentity;
use Qualimetrix\Core\FileTarget\NativeCall;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Cache\Root\CacheLocationJudgement;

final readonly class DirectoryAuthority
{
    private FileIdentity $identity;
    private int $pid;
    private int $uid;

    public function __construct(public AbsolutePath $parent, private AbsolutePath $working)
    {
        $pid = getmypid();
        if (\DIRECTORY_SEPARATOR !== '/' || $pid === false || !\extension_loaded('posix') || !\function_exists('posix_geteuid')) {
            throw new RootFailure(RootRefusal::Unavailable);
        }
        $this->pid = $pid;
        $this->uid = posix_geteuid();
        $this->checkLocation();
        $this->identity = $this->directory($parent->value());
        if (CacheLocationJudgement::reason($parent, $working) !== null) {
            throw new RootFailure(RootRefusal::Unsafe);
        }
        $this->verify();
        $this->assertOutsideProject();
    }

    private function assertOutsideProject(): void
    {
        // realpath may preserve a case alias. Compare the prefix at project depth without listing ancestors.
        $project = $this->working->value();
        $path = $this->parent->value();
        $depth = substr_count($path, '/') - substr_count($project, '/');
        if ($project === '/' || $depth < 0) {
            return;
        }
        $prefix = $depth === 0 ? $path : \dirname($path, $depth);
        [$ancestor, $warning] = NativeCall::attempt(static fn() => lstat($prefix));
        [$current, $failure] = NativeCall::attempt(static fn() => lstat('.'));
        if ($warning !== null || $failure !== null || $ancestor === false || $current === false
            || FileIdentity::fromStat($ancestor)->sameAs(FileIdentity::fromStat($current))) {
            throw new RootFailure(RootRefusal::Unsafe);
        }
    }

    private function checkLocation(): void
    {
        $path = $this->parent->value();
        if (str_contains($path, "\0") || str_contains($this->working->value(), "\0")) {
            throw new RootFailure(RootRefusal::Unsafe);
        }
        // The longest bootstrap path is a 17-byte temporary sibling in the child.
        if (\strlen($path . '/' . DirectoryInventory::NAME . '/') + 17 >= \PHP_MAXPATHLEN) {
            throw new RootFailure(RootRefusal::Limit);
        }
        if (preg_match('~/(?:ast-v[0-9]+|\.clearing-[0-9a-f]{16}|qmx-snapshots|qmx-history-v1)(?:/|$)~i', $path) !== 0) {
            throw new RootFailure(RootRefusal::Unsafe);
        }
    }

    public function verify(): void
    {
        clearstatcache(true);
        $cwd = $this->working->value();
        if ($this->pid !== getmypid() || $this->uid !== posix_geteuid() || getcwd() !== $cwd || realpath($cwd) !== $cwd) {
            throw new RootFailure(RootRefusal::Unsafe);
        }
        $path = $this->parent->value();
        if (!$this->identity->sameAs($this->directory($path)) || !is_writable($path) || !is_executable($path)) {
            throw new RootFailure(RootRefusal::Unsafe);
        }
        if (self::present($path . '/qmx-snapshots')) {
            throw new RootFailure(RootRefusal::Unsafe);
        }
    }

    public function child(string $path): ?FileIdentity
    {
        if (!self::present($path)) {
            return null;
        }
        $child = $this->directory($path);
        if ($child->device !== $this->identity->device || $child->sameAs($this->identity)) {
            throw new RootFailure(RootRefusal::Unsafe);
        }

        return $child;
    }

    private static function present(string $path): bool
    {
        clearstatcache(true);

        return file_exists($path) || is_link($path);
    }

    private function directory(string $path): FileIdentity
    {
        clearstatcache(true);
        [$stat, $warning] = NativeCall::attempt(static fn() => lstat($path));
        if ($warning !== null || $stat === false || $stat['ino'] === 0 || $stat['uid'] !== $this->uid || realpath($path) !== $path) {
            throw new RootFailure(RootRefusal::Unsafe);
        }
        $valid = $path === $this->parent->value()
            ? ($stat['mode'] & 0172022) === 0040000
            : $stat['mode'] === 0040700;
        if (!$valid) {
            throw new RootFailure(RootRefusal::Unsafe);
        }

        return FileIdentity::fromStat($stat);
    }
}
