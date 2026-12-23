<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Reach;

use InvalidArgumentException;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachLimit;

final class Allowance
{
    private int $remaining;

    /** @param 'work'|'output_bytes'|'preview' $dimension */
    public function __construct(private readonly string $dimension, private readonly int $limit)
    {
        if ($limit < 1) {
            throw new InvalidArgumentException('Reach limits must be positive.');
        }
        $this->remaining = $limit;
    }

    public function charge(int $units, int $count = 1): void
    {
        if ($units < 0 || $count < 0) {
            throw new InvalidArgumentException('Reach charges cannot be negative.');
        }
        if ($count > 0 && $units > intdiv($this->remaining, $count)) {
            throw new ReachLimit($this->dimension, $this->limit);
        }
        $this->remaining -= $units * $count;
    }
}
