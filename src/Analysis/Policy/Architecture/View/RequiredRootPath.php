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

    public static function validDirectory(string $path): bool
    {
        return $path === '.' || self::relative($path);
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
