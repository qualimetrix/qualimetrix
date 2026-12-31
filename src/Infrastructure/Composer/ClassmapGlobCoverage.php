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
        if (!\function_exists('fnmatch') || strpbrk($pattern, '?[{}\\') !== false || (string) \ini_get('open_basedir') !== '') {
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
            $names = self::names($directory, $part);
            if ($names === null) {
                return null;
            }
            foreach ($names as $name) {
                $path = $directory . '/' . $name;
                if (is_dir($path)) {
                    $next[] = $path;
                } elseif (!is_file($path)) {
                    return null;
                }
            }
        }

        return $next;
    }

    /** @return list<string>|null */
    private static function names(string $directory, string $part): ?array
    {
        $wildcard = str_contains($part, '*');
        if (!$wildcard && file_exists($directory . '/' . $part)) {
            return [$part];
        }
        // A missing literal and an inaccessible one both fail file_exists().
        $entries = scandir($directory === '' ? '/' : $directory, \SCANDIR_SORT_NONE);
        if ($entries === false) {
            return null;
        }
        if (!$wildcard) {
            return \in_array($part, $entries, true) ? null : [];
        }

        return array_values(array_filter($entries, static fn(string $name): bool => fnmatch($part, $name, \FNM_PERIOD)));
    }
}
