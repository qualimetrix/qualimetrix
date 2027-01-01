<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Discovery\Observation;

/** Candidate and header indexes have independent counts but share their storage reservation. */
final class InventoryMemory
{
    public const string HEADROOM_REFUSAL = 'memory headroom limit reached (16 MiB reserved).';
    private const int HEADROOM = 16_777_216;
    private readonly int $ceiling;
    private int $remaining;

    public function __construct(int $storageBytes)
    {
        $limit = ini_parse_quantity((string) \ini_get('memory_limit'));
        $this->ceiling = $limit > 0 ? $limit - self::HEADROOM : \PHP_INT_MAX;
        $this->remaining = min($storageBytes, $this->ceiling - memory_get_usage(true));
    }

    public function reserve(int $length): ?string
    {
        if (!$this->hasHeadroom()) {
            return self::HEADROOM_REFUSAL;
        }
        // Include listing and hash table growth, a sample or gap, and verification.
        $this->remaining -= 2048 + 4 * $length;

        return $this->remaining >= 0 ? null : 'memory reservation limit reached.';
    }

    public function reserveUnion(int $required, int $additional): ?string
    {
        // Keys share their strings. Allow for buckets, resizing and the temporary extra set.
        $bytes = 2048 + 128 * ($required + 2 * $additional);
        if ($this->ceiling - memory_get_usage(true) <= $bytes) {
            return self::HEADROOM_REFUSAL;
        }
        $this->remaining -= $bytes;

        return $this->remaining >= 0 ? null : 'memory reservation limit reached.';
    }

    public function hasHeadroom(): bool
    {
        return memory_get_usage(true) < $this->ceiling;
    }
}
