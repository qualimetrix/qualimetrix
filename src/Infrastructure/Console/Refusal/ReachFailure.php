<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Refusal;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachLimit;
use Throwable;

final class ReachFailure
{
    public static function analysis(?Throwable $failure): ?string
    {
        if (!$failure instanceof ReachLimit) {
            return null;
        }
        $key = $failure->dimension === 'work' ? 'max_reach_work' : 'max_reach_output_bytes';

        return $failure->getMessage() . ' Narrow the reach policy or raise architecture.' . $key . '.';
    }
}
