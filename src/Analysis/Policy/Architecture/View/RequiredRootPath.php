<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\View;

/** Lexical policy only. Presence and file kind require live evidence. */
final class RequiredRootPath
{
    public static function directory(string $written): string
    {
        return str_ends_with($written, '/') ? substr($written, 0, -1) : $written;
    }

    /**
     * @param list<string> $written
     *
     * @return non-empty-list<string>|null A canonical set, or null for empty, repeated or invalid paths.
     */
    public static function references(array $written): ?array
    {
        $paths = [];
        foreach ($written as $value) {
            $path = self::directory($value);
            if (!self::validDirectory($path) || isset($paths[$path])) {
                return null;
            }
            $paths[$path] = $path;
        }
        return $paths === [] ? null : array_values($paths);
    }

    public static function validDirectory(string $path): bool
    {
        return $path === '.' || (!self::numericRoot($path) && self::relative($path));
    }

    /** PHP can turn a decimal key into an integer even when YAML quotes it. */
    public static function numericRoot(string $path): bool
    {
        return preg_match('/^[+-]?[0-9]+$/D', $path) === 1;
    }

    public static function validException(string $path): bool
    {
        return str_ends_with($path, '.php') && self::relative($path);
    }

    private static function relative(string $path): bool
    {
        if (strpbrk($path, '\\:*?[]{}') !== false || preg_match('/\p{Cc}/u', $path) !== 0) {
            return false;
        }

        foreach (explode('/', $path) as $segment) {
            if (\in_array($segment, ['', '.', '..', '.git', 'vendor', 'node_modules'], true)) {
                return false;
            }
        }

        return true;
    }
}
