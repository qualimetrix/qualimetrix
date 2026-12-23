<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Contract\Retention\Capacity;

use InvalidArgumentException;

final readonly class Budget
{
    public function __construct(
        public int $entries,
        public int $bytes,
        public int $protectedEntries,
        public int $protectedBytes,
    ) {
        if ($protectedEntries < 0 || $protectedEntries >= $entries || $protectedBytes < 0 || $protectedBytes >= $bytes) {
            throw new InvalidArgumentException('Snapshot budget must leave capacity for automatic publications.');
        }
    }

    public function fitsWithin(self $root): bool
    {
        return $this->entries <= $root->entries && $this->bytes <= $root->bytes
            && $this->protectedEntries <= $root->protectedEntries && $this->protectedBytes <= $root->protectedBytes;
    }
}
