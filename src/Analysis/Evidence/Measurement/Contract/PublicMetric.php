<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Measurement\Contract;

final class PublicMetric
{
    public static function accepts(string $key): bool
    {
        return !str_contains($key, ':');
    }
}
