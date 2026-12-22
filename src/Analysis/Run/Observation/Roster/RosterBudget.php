<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Observation\Roster;

/** Counts rows and variable bytes, including temporary canonical keys. */
final class RosterBudget
{
    public function __construct(private int $entries, private int $bytes) {}

    public function row(?string ...$values): bool
    {
        if ($this->entries <= 0) {
            return false;
        }
        --$this->entries;
        foreach ($values as $value) {
            if (!$this->reserve(\strlen($value ?? ''))) {
                return false;
            }
        }

        return true;
    }

    public function canonicalKey(?string ...$parts): bool
    {
        // Prefixes, separators and decimal ordinal, then worst-case percent escaping.
        if (!$this->row() || !$this->reserve(48)) {
            return false;
        }
        foreach ($parts as $part) {
            $length = \strlen($part ?? '');
            if ($length > intdiv($this->bytes, 3)) {
                return false;
            }
            $this->bytes -= 3 * $length;
        }

        return true;
    }

    private function reserve(int $length): bool
    {
        if ($length > $this->bytes) {
            return false;
        }
        $this->bytes -= $length;

        return true;
    }
}
