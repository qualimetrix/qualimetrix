<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Discovery\Observation;

/** Separate from snapshot admission: live evidence must survive a refused capture. */
final class InventoryBudget
{
    public private(set) ?string $refusal = null;
    private int $entriesLeft;
    private int $bytesLeft;
    private int $rereadLeft;
    private readonly InventoryMemory $memory;

    public function __construct(
        private readonly int $entries = 100_000,
        private readonly int $bytes = 16_777_216,
        private readonly int $rereadBytes = 268_435_456,
        int $storageBytes = \PHP_INT_MAX,
    ) {
        $this->entriesLeft = $entries;
        $this->bytesLeft = $bytes;
        $this->rereadLeft = $rereadBytes;
        $this->memory = new InventoryMemory($storageBytes);
    }

    public function explain(string $stage, string $fallback): string
    {
        return $this->refusal === null ? $fallback : $stage . ': ' . $this->refusal;
    }

    /** Charge the accepted byte count and the EOF probe before opening the stream. */
    public function reread(int $length): bool
    {
        if ($length < 0 || $length >= $this->rereadLeft) {
            $this->refusal = "cumulative reread byte limit reached ({$this->rereadBytes} bytes).";
            return false;
        }
        if (!$this->hasHeadroom()) {
            return false;
        }
        $this->rereadLeft -= $length + 1;
        $this->refusal = null;

        return true;
    }

    public function admit(string $parent, string $name): bool
    {
        $length = \strlen($parent) + 1 + \strlen($name);
        // A rejected unsorted listing must not leave a name-order-dependent remainder.
        $this->refusal = match (true) {
            --$this->entriesLeft < 0 => "entry limit reached ({$this->entries} entries).",
            ($this->bytesLeft -= $length) < 0 => "path byte limit reached ({$this->bytes} bytes).",
            default => $this->memory->reserve($length),
        };

        return $this->refusal === null;
    }

    /** Recheck actual allocation when consuming a previously reserved entry. */
    public function hasHeadroom(): bool
    {
        if (!$this->memory->hasHeadroom()) {
            $this->refusal = InventoryMemory::HEADROOM_REFUSAL;
            return false;
        }

        return true;
    }
}
