<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Contract\Capture;

use InvalidArgumentException;

/** Separate the cumulative evidence budget from admission of a single cold read. */
final readonly class InstallLimits
{
    public function __construct(
        public int $maxEntries,
        public int $maxBytes,
        public int $maxFileBytes,
    ) {
        if (min($maxEntries, $maxBytes, $maxFileBytes) < 1) {
            throw new InvalidArgumentException('Installation observation limits must be positive.');
        }
    }
}
