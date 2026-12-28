<?php

declare(strict_types=1);

namespace Qualimetrix\Core\FileTarget;

/**
 * @qmx-threshold coupling.class-rank 7.72 -- SQLite calls and private image handles share the scoped warning handler with publication.
 */
final class NativeCall
{
    /**
     * @template T
     *
     * @param callable(): T $operation
     *
     * @return array{T, ?string}
     */
    public static function attempt(callable $operation): array
    {
        $warning = null;
        set_error_handler(static function (int $severity, string $message) use (&$warning): bool {
            $warning = $message;

            return true;
        });

        try {
            return [$operation(), $warning];
        } finally {
            restore_error_handler();
        }
    }
}
