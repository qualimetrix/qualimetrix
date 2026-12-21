<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Retention\Admission;

use InvalidArgumentException;
use Qualimetrix\Analysis\Snapshot\Retention\HistoryCategory;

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
