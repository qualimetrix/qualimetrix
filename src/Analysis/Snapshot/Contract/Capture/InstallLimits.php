<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Contract\Capture;

use InvalidArgumentException;

/**
 * Per-pass limits. Each owner charges its own work before growth. The installation
 * has separate allowances for evidence, distinct metadata and cumulative cold
 * parser input. maxFileBytes applies to each additional parser input.
 * These limits do not bound PHP heap usage.
 */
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
