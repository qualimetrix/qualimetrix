<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Discovery\Observation;

/** Separate from snapshot admission: live evidence must survive a refused capture. */
final class InventoryBudget
{
    private const int HEADROOM = 16_777_216;
    // Reserve the listing, hash table growth, a sample or gap and subsequent verification.
    private const int ENTRY_STORAGE = 2048;
    private readonly int $ceiling;
    private int $storage;

    public function __construct(
        private int $entries = 100_000,
        private int $bytes = 16_777_216,
        private int $rereadBytes = 268_435_456,
    ) {
        $limit = ini_parse_quantity((string) \ini_get('memory_limit'));
        $this->ceiling = $limit > 0 ? $limit - self::HEADROOM : \PHP_INT_MAX;
        $this->storage = $this->ceiling - memory_get_usage(true);
    }

    /** Charge the accepted byte count and the EOF probe before opening the stream. */
    public function reread(int $length): bool
    {
        if ($length < 0 || $length >= $this->rereadBytes || !$this->hasHeadroom()) {
            return false;
        }
        $this->rereadBytes -= $length + 1;

        return true;
    }

    public function admit(string $parent, string $name): bool
    {
        $length = \strlen($parent) + 1 + \strlen($name);
        // Charge before retaining even an unsorted name. Its eventual kind is unknown.
        $this->storage -= self::ENTRY_STORAGE + 4 * $length;
        $this->bytes -= $length;

        return --$this->entries >= 0 && $this->bytes >= 0 && $this->storage >= 0 && $this->hasHeadroom();
    }

    /** Recheck actual allocation when consuming a previously reserved entry. */
    public function hasHeadroom(): bool
    {
        return memory_get_usage(true) < $this->ceiling;
    }
}
