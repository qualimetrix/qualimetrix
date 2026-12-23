<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach;

use Qualimetrix\Analysis\Evidence\DependencyModel\Reach\Allowance;

/** Shared across indexing, searches, joins and witness reconstruction for one operation. */
final readonly class ReachWork
{
    public const int DEFAULT_LIMIT = 100_000_000;

    private Allowance $work;

    public function __construct(int $limit = self::DEFAULT_LIMIT)
    {
        $this->work = new Allowance('work', $limit);
    }

    public function charge(int $units = 1, int $count = 1): void
    {
        $this->work->charge($units, $count);
    }
}
