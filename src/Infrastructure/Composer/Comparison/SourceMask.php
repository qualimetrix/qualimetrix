<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Composer\Comparison;

use Closure;
use Qualimetrix\Core\FileTarget\NativeCall;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\RelativePath;

/** Project source names, symlink destinations and hard-link identities at discovery. */
final class SourceMask
{
    /** @var array<string, true> */
    private array $names = [];

    /** @var array<string, true> */
    private array $identities = [];

    private bool $complete = true;

    /**
     * @param list<RelativePath> $paths
     * @param (Closure(string): (array<int, string>|false))|null $scan
     */
    public function __construct(AbsolutePath $projectRoot, array $paths, ?Closure $scan = null)
    {
        [$root, $warning] = NativeCall::attempt(static fn() => realpath($projectRoot->value()));
        if ($warning !== null || $root === false || !is_dir($root)) {
            $this->complete = false;

            return;
        }

        $base = AbsolutePath::fromString($root);
        $pending = [];
        foreach ($paths as $path) {
            $this->includeSource($base->joinRelative($path)->value(), $pending);
        }

        $scan ??= static fn(string $directory): array|false => scandir($directory, \SCANDIR_SORT_NONE);
        foreach (array_keys($pending) as $directory) {
            if (!self::absentFrom($directory, $pending[$directory], $scan)) {
                $this->complete = false;

                return;
            }
            unset($pending[$directory]);
        }
    }

    public function complete(): bool
    {
        return $this->complete;
    }

    /** ComposerAutoloadMap already returns resolved filenames. */
    public function protects(string $file): bool
    {
        if (!$this->complete || isset($this->names[$file])) {
            return true;
        }

        $identity = self::identity($file);
        if ($identity === null) {
            $this->complete = false;

            return true;
        }

        return isset($this->identities[$identity]);
    }

    /** @param array<string, array<array-key, true>> $pending */
    private function includeSource(string $file, array &$pending): void
    {
        $this->names[$file] = true;
        if (str_contains($file, "\0")) {
            $this->complete = false;

            return;
        }
        [$resolved, $warning] = NativeCall::attempt(static fn() => realpath($file));
        if ($warning !== null) {
            $this->complete = false;

            return;
        }
        if ($resolved === false) {
            $this->recordMissing($file, $pending);

            return;
        }

        $this->names[$resolved] = true;
        $identity = self::identity($resolved);
        if ($identity === null) {
            $this->complete = false;

            return;
        }
        $this->identities[$identity] = true;
    }

    private static function identity(string $file): ?string
    {
        [$stat, $warning] = NativeCall::attempt(static fn() => stat($file));

        return $warning !== null || $stat === false ? null : $stat['dev'] . ':' . $stat['ino'];
    }

    /** @param array<string, array<array-key, true>> $pending */
    private function recordMissing(string $file, array &$pending): void
    {
        while ($file !== '/') {
            // Split POSIX names by byte, including names outside the current locale.
            $separator = (int) strrpos($file, '/');
            $parent = substr($file, 0, max(1, $separator));
            [$resolved, $warning] = NativeCall::attempt(static fn() => realpath($parent));
            [$link, $linkWarning] = NativeCall::attempt(static fn() => is_link($file));
            if ($warning !== null || $linkWarning !== null || $link) {
                break;
            }
            if ($resolved === false) {
                $file = $parent;

                continue;
            }
            // A regular file replacing an old directory cannot have children.
            if (is_file($resolved)) {
                return;
            }
            if (is_dir($resolved) && is_executable($resolved)) {
                $pending[$resolved][substr($file, $separator + 1)] = true;

                return;
            }
            break;
        }
        $this->complete = false;
    }

    /**
     * @param array<array-key, true> $children
     * @param Closure(string): (array<int, string>|false) $scan
     */
    private static function absentFrom(string $directory, array $children, Closure $scan): bool
    {
        [$entries, $warning] = NativeCall::attempt(static fn() => $scan($directory));
        if ($warning !== null || $entries === false) {
            return false;
        }
        foreach ($entries as $entry) {
            if (isset($children[$entry])) {
                return false;
            }
        }

        return true;
    }
}
