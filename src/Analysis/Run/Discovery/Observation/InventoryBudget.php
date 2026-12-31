<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Discovery\Observation;

/** Separate from snapshot admission: live evidence must survive a refused capture. */
final class InventoryBudget
{
    private readonly int $ceiling;

    public function __construct(private int $entries = 100_000, private int $bytes = 16_777_216)
    {
        $limit = ini_parse_quantity((string) \ini_get('memory_limit'));
        $this->ceiling = $limit > 0 ? $limit - 16_777_216 : \PHP_INT_MAX;
    }

    public function admit(string $parent, string $name): bool
    {
        $this->bytes -= \strlen($parent) + 1 + \strlen($name);

        return --$this->entries >= 0 && $this->bytes >= 0 && memory_get_usage(true) < $this->ceiling;
    }
}
