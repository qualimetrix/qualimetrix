<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Exhaustion;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachLimit;
use Throwable;

final class ReachFailure
{
    public static function analysis(Throwable $failure, ?Throwable $cause = null): ?string
    {
        $limit = $cause ?? $failure;
        if (!$limit instanceof ReachLimit) {
            return null;
        }
        $key = $limit->dimension === 'work' ? 'max_reach_work' : 'max_reach_output_bytes';

        return $failure->getMessage() . ' Narrow the reach policy or raise architecture.' . $key . '.';
    }
}
