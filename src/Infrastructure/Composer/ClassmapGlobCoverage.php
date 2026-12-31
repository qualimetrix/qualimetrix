<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Composer;

/** GLOB_ERR can silently drop a branch, even for a literal suffix after '*'. */
final class ClassmapGlobCoverage
{
    /** @return array{list<string>|false, bool} */
    public static function inspect(string $absolute): array
    {
        $warned = false;
        set_error_handler(static function () use (&$warned): bool {
            $warned = true;
            return true;
        }, \E_WARNING);
        try {
            // Composer prefers an existing literal file or directory to a mask.
            if (is_file($absolute) || is_dir($absolute)) {
                return [[$absolute], !$warned];
            }
            $matches = glob($absolute, \GLOB_ONLYDIR);
            $confirmed = $matches !== false && self::confirms($absolute, $matches);

            return [$matches, $confirmed && !$warned];
        } finally {
            restore_error_handler();
        }
    }

    /** @param list<string> $matches */
    private static function confirms(string $pattern, array $matches): bool
    {
        // Retain native matches for other glob dialects without certifying them.
        if (strpbrk($pattern, '?[{}\\') !== false || (string) \ini_get('open_basedir') !== '') {
            return false;
        }
        $prefix = substr($pattern, 0, (int) strpos($pattern, '*'));
        $start = (int) strrpos($prefix, '/');
        $directories = [substr($pattern, 0, $start)];
        foreach (explode('/', substr($pattern, $start + 1)) as $part) {
            if ($part === '..' || str_starts_with($part, '.*') || str_starts_with($part, '..*')) {
                return false;
            }
            $directories = self::descend($directories, $part);
            if ($directories === null) {
                return false;
            }
        }
        sort($directories);
        sort($matches);

        return $directories === $matches;
    }

    /**
     * @param list<string> $directories
     *
     * @return list<string>|null null when a branch could not be inspected
     */
    private static function descend(array $directories, string $part): ?array
    {
        $next = [];
        foreach ($directories as $directory) {
            $paths = self::children($directory, $part);
            if ($paths === null) {
                return null;
            }
            foreach ($paths as $path) {
                if (is_dir($path)) {
                    $next[] = $path;
                } elseif (!is_file($path) && !self::missing($path)) {
                    return null;
                }
            }
        }

        return $next;
    }

    /** @return list<string>|null */
    private static function children(string $directory, string $part): ?array
    {
        $path = $directory . '/' . $part;
        if (!str_contains($part, '*')) {
            return self::literal($path);
        }
        // Inspect one searchable parent at a time. Never reinterpret an expanded name as a pattern.
        $parent = $directory === '' ? '/' : $directory;
        if (!is_readable($parent) || !is_executable($parent)) {
            return self::missing($parent) ? [] : null;
        }
        if (strpbrk($parent, '*?[{}\\') !== false) {
            return null;
        }
        $matches = glob($path, \GLOB_ERR | \GLOB_NOSORT);

        return $matches === false ? null : $matches;
    }

    /** @return list<string>|null */
    private static function literal(string $path): ?array
    {
        if (file_exists($path)) {
            return [$path];
        }
        return self::missing($path) ? [] : null;
    }

    /** Directory listings cannot prove absence under filesystem case or Unicode folding. */
    private static function missing(string $path): bool
    {
        return \function_exists('posix_access') && \function_exists('posix_get_last_error')
            && !posix_access($path) && posix_get_last_error() === 2;
    }
}
