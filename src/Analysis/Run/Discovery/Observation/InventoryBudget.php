<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Discovery\Observation;

use Qualimetrix\Core\Path\AbsolutePath;

/** Separate from snapshot admission: live evidence must survive a refused capture. */
final class InventoryBudget
{
    public private(set) ?string $refusal = null;
    private int $entriesLeft;
    private int $bytesLeft;
    private int $rereadLeft;
    private readonly InventoryMemory $memory;
    private string $prefix = '';
    public private(set) string $stage = '';

    public function __construct(
        private int $entries = 100_000,
        private readonly int $bytes = 16_777_216,
        private readonly int $rereadBytes = 268_435_456,
        int $storageBytes = \PHP_INT_MAX,
    ) {
        $this->entriesLeft = $entries;
        $this->bytesLeft = $bytes;
        $this->rereadLeft = $rereadBytes;
        $this->memory = new InventoryMemory($storageBytes);
    }

    /** One work allowance per supporting pass. All copies retain the same memory guard. */
    public function supporting(AbsolutePath $project): self
    {
        $copy = clone $this;
        $root = $project->value();
        if (realpath($root) === $root) {
            $copy->prefix = rtrim($root, '/') . '/';
        }

        return $copy;
    }

    public function pass(string $stage, ?int $entries = null): self
    {
        $copy = clone $this;
        $copy->stage = $stage;
        if ($entries !== null) {
            $copy->entries = $copy->entriesLeft = min($entries, $copy->entriesLeft);
        }

        return $copy;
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
        if (!$this->charge($parent, $name, $length)) {
            return false;
        }
        $this->refusal = $this->memory->reserve($length);

        return $this->refusal === null;
    }

    public function reserveUnion(int $required, int $additional): bool
    {
        $this->refusal = $this->memory->reserveUnion($required, $additional);

        return $this->refusal === null;
    }

    public function confirm(string $input, string $published): bool
    {
        return $this->charge($input, $published, \strlen($input) + 1 + \strlen($published)) && $this->hasHeadroom();
    }

    private function charge(string $left, string $right, int $length): bool
    {
        if ($this->prefix !== '') {
            $length -= $this->discount($left) + $this->discount($right);
        }
        // A rejected unsorted listing must not leave a name-order-dependent remainder.
        $this->refusal = match (true) {
            --$this->entriesLeft < 0 => "entry limit reached ({$this->entries} entries).",
            ($this->bytesLeft -= $length) < 0 => "path byte limit reached ({$this->bytes} bytes).",
            default => null,
        };

        return $this->refusal === null;
    }

    private function discount(string $path): int
    {
        return str_starts_with($path, $this->prefix) && !str_contains($path, '/../') && !str_ends_with($path, '/..')
            ? \strlen($this->prefix)
            : 0;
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
