<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Contract\Storage;

use RuntimeException;
use UnexpectedValueException;

/** Storage refused a deferred read after selection. Never refresh this answer. */
final class SnapshotReadFailure extends RuntimeException
{
    public static function during(string $section, RuntimeException $error): self
    {
        if ($error instanceof self) {
            return $error;
        }
        // Never forward a driver message, path or pattern from an untrusted image.
        $reason = match (true) {
            $error instanceof UnexpectedValueException => 'Invalid stored evidence.',
            str_contains($error->getMessage(), 'memory_limit') => $section === 'metric answer'
                ? 'Insufficient memory. Reduce --limit or check PHP memory_limit.'
                : 'Insufficient memory. Check PHP memory_limit.',
            default => 'Check storage access and temporary space.',
        };

        return new self("Cannot read snapshot {$section}. {$reason}", previous: $error);
    }
}
