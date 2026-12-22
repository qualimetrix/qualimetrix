<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Composer;

use FilesystemIterator;
use Qualimetrix\Infrastructure\Composer\Observation\InstallInputs;
use SplFileInfo;
use UnexpectedValueException;

/** Exact byte-segment path lookup within the roots of one analysed Composer install. */
final class ComposerClassPathLookup
{
    /** @var list<string> */
    private array $roots = [];

    /** @var array<string, list<string>> */
    private array $directoryEntries = [];

    /** @var array<string, list<string>> */
    private array $inherited = [];

    public function __clone(): void
    {
        // Keep the live index read-only. Adding a cold key must not copy the whole table.
        $this->inherited = $this->directoryEntries;
        $this->directoryEntries = [];
    }

    /** @param list<string> $roots */
    public function pointAt(array $roots): void
    {
        $this->roots = $roots;
        $this->directoryEntries = [];
        $this->inherited = [];
    }

    public function isConfigured(): bool
    {
        return $this->roots !== [];
    }

    /** @return list<string> */
    public function roots(): array
    {
        return $this->roots;
    }

    /** Returns an exact existing path only when it stays within an analysed root. */
    public function within(string $path, ?InstallInputs $inputs = null): ?string
    {
        $resolved = $this->existingPath($path, $inputs);
        if ($resolved === null) {
            return null;
        }

        foreach ($this->roots as $root) {
            $inputs?->reserve(\strlen($root) + 1);
            if ($resolved === $root || str_starts_with($resolved, $root . '/')) {
                return $resolved;
            }
        }

        return null;
    }

    public function existingPath(string $path, ?InstallInputs $inputs = null): ?string
    {
        $resolved = $this->resolve($path, $inputs);
        $inputs?->record('paths', [$path, $resolved]);

        return $resolved;
    }

    private function resolve(string $path, ?InstallInputs $inputs): ?string
    {
        if ($path === '' || !str_starts_with($path, '/')) {
            return null;
        }

        // The suffix and its split segments coexist until traversal starts.
        $inputs?->reserve(\strlen($path) - 1);
        $inputs?->reserve(\strlen($path) - 1, substr_count($path, '/'));
        $current = '/';
        foreach (explode('/', substr($path, 1)) as $segment) {
            $current = $this->nextExactSegment($current, $segment, $inputs);
            if ($current === null) {
                return null;
            }
        }

        return $this->physicalPath($current, $inputs);
    }

    private function physicalPath(string $path, ?InstallInputs $inputs): ?string
    {
        // Even a directory index hit resolves links, whose targets can be longer.
        $inputs?->reserve(\PHP_MAXPATHLEN);
        $resolved = realpath($path);
        if ($resolved === false) {
            $inputs?->uncertain();
        }

        return $resolved === false ? null : $resolved;
    }

    private function nextExactSegment(string $current, string $segment, ?InstallInputs $inputs): ?string
    {
        if ($segment === '' || $segment === '.') {
            return $current;
        }
        $inputs?->reserve(\strlen($current));
        $parent = rtrim($current, '/');
        if ($segment === '..') {
            return self::parentDirectory($parent, $inputs);
        }

        $parent = $parent === '' ? '/' : $parent;
        if (!\in_array($segment, $this->entriesOf($parent, $inputs), true)) {
            return null;
        }

        $inputs?->reserve(\strlen($parent) + \strlen($segment) + 1);

        return $parent === '/' ? '/' . $segment : "{$parent}/{$segment}";
    }

    private static function parentDirectory(string $trimmed, ?InstallInputs $inputs): string
    {
        $length = max(1, \strlen($trimmed));
        $inputs?->reserve($length);
        $inputs?->reserve($length + 1);

        return \dirname($trimmed) . '/';
    }

    /** @return list<string> */
    private function entriesOf(string $directory, ?InstallInputs $inputs): array
    {
        $key = $this->physicalPath($directory, $inputs);
        if ($key === null) {
            return [];
        }
        if (isset($this->inherited[$key])) {
            return $this->inherited[$key];
        }

        return $this->directoryEntries[$key] ??= $this->enumerate($key, $inputs);
    }

    /** @return list<string> */
    private function enumerate(string $key, ?InstallInputs $inputs): array
    {
        $inputs?->reserve(\strlen($key));

        try {
            $entries = [];
            $iterator = new FilesystemIterator(
                $key,
                FilesystemIterator::SKIP_DOTS | FilesystemIterator::CURRENT_AS_FILEINFO,
            );
            foreach ($iterator as $entry) {
                if (!$entry instanceof SplFileInfo) {
                    continue;
                }
                $name = $entry->getFilename();
                $inputs?->reserve(\strlen($name));
                $entries[] = $name;
            }
        } catch (UnexpectedValueException) {
            $inputs?->uncertain();
            $entries = [];
        }

        return $entries;
    }
}
