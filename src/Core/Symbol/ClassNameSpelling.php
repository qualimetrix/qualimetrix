<?php

declare(strict_types=1);

namespace Qualimetrix\Core\Symbol;

use InvalidArgumentException;

/**
 * @qmx-threshold coupling.class-rank 5.175992 -- Graph and view restoration must share spelling identity with live assignment.
 */
final class ClassNameSpelling
{
    private const string ASCII_UPPER = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';
    private const string ASCII_LOWER = 'abcdefghijklmnopqrstuvwxyz';

    public static function fold(string $name): string
    {
        return strtr($name, self::ASCII_UPPER, self::ASCII_LOWER);
    }

    /**
     * @param list<string> $spellings
     */
    public static function canonical(array $spellings): string
    {
        if ($spellings === []) {
            throw new InvalidArgumentException('At least one class-name spelling is required');
        }

        sort($spellings, \SORT_STRING);

        return $spellings[0];
    }
}
