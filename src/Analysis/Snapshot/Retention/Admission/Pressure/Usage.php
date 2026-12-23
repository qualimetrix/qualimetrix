<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Retention\Admission\Pressure;

use InvalidArgumentException;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\Capacity\Budget;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\History\HistoryCategory;
use Qualimetrix\Analysis\Snapshot\Retention\Charge;

/** Counts one decision's steady charges. Only automatic charges can be credited. */
final class Usage
{
    private int $entries = 0;
    private int $bytes = 0;
    private int $protectedEntries = 0;
    private int $protectedBytes = 0;

    public function charge(Charge $charge): void
    {
        if ($charge->bytes > \PHP_INT_MAX - $this->bytes) {
            throw new InvalidArgumentException('Snapshot byte total exceeds the integer range.');
        }
        ++$this->entries;
        $this->bytes += $charge->bytes;
        if ($charge->category !== HistoryCategory::Automatic) {
            ++$this->protectedEntries;
            $this->protectedBytes += $charge->bytes;
        }
    }

    public function credit(int $bytes): void
    {
        --$this->entries;
        $this->bytes -= $bytes;
    }

    public function hasProtected(): bool
    {
        return $this->protectedEntries > 0;
    }

    public function fitsWithin(Budget $budget): bool
    {
        return !$this->exceeds($budget) && !$this->exceedsProtected($budget);
    }

    public function exceedsProtected(Budget $budget): bool
    {
        return $this->protectedEntries > $budget->protectedEntries || $this->protectedBytes > $budget->protectedBytes;
    }

    public function exceeds(Budget $budget): bool
    {
        return $this->entries > $budget->entries || $this->bytes > $budget->bytes;
    }
}
