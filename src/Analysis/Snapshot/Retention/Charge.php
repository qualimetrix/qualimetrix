<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Retention;

use InvalidArgumentException;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\History\HistoryCategory;

/** One entry against both the project and root budgets. */
abstract readonly class Charge
{
    public function __construct(public HistoryCategory $category, public int $bytes)
    {
        if ($bytes < 1) {
            throw new InvalidArgumentException('Snapshot charges require a positive byte length.');
        }
    }
}
