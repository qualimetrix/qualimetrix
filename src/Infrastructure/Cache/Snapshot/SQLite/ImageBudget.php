<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\SQLite;

final class ImageBudget
{
    public static function ceiling(): int
    {
        $limit = ini_parse_quantity((string) \ini_get('memory_limit'));
        $start = memory_get_usage(true);
        $available = $limit > 0 ? $limit - $start : \PHP_INT_MAX;

        return $start + min(536_870_912, $available - max(8_388_608, intdiv($available, 4)));
    }

    public static function check(int $ceiling, int $bytes = 0): void
    {
        // A small allocation can grow Zend's heap by a full chunk. Large tables
        // may need a separate allocation even with free pages in older chunks.
        if (max(2_097_152, $bytes) >= $ceiling - memory_get_usage(true)) {
            throw new DatabaseFailure('Insufficient memory for the snapshot image. Check PHP memory_limit.');
        }
    }
}
