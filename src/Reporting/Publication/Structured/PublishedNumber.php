<?php

declare(strict_types=1);

namespace Qualimetrix\Reporting\Publication\Structured;

/** JSON and embedded HTML records must agree before either is encoded. */
final class PublishedNumber
{
    public static function finite(int|float|null $value): int|float|null
    {
        return \is_float($value) && !is_finite($value) ? null : $value;
    }

    /**
     * @param array<string, int|float> $values
     *
     * @return array<string, int|float|null>
     */
    public static function map(array $values): array
    {
        return array_map(self::finite(...), $values);
    }
}
