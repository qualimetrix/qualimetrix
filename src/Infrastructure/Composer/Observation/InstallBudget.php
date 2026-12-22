<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Composer\Observation;

use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallLimits;
use Qualimetrix\Infrastructure\Composer\Declaration\Observation\DeclarationObservationUnavailable;

/** Retained evidence and additional parser inputs have independent byte allowances. */
final class InstallBudget
{
    private int $entries;
    private int $bytes;
    private int $input;
    public private(set) bool $valid = true;

    public function __construct(public readonly InstallLimits $limits)
    {
        $this->entries = $limits->maxEntries;
        $this->bytes = $this->input = $limits->maxBytes;
    }

    public function reserve(int $entries, int $bytes): bool
    {
        if (!$this->valid || $entries > $this->entries || $bytes > $this->bytes) {
            $this->valid = false;

            return false;
        }
        $this->entries -= $entries;
        $this->bytes -= $bytes;

        return true;
    }

    public function require(int $entries, int $bytes): void
    {
        if (!$this->reserve($entries, $bytes)) {
            throw new DeclarationObservationUnavailable();
        }
    }

    public function invalidate(): void
    {
        $this->valid = false;
    }

    public function admit(int $size): void
    {
        $memory = ini_parse_quantity((string) \ini_get('memory_limit'));
        if ($size < 0 || $size > $this->limits->maxFileBytes || $size > $this->input
            || ($memory > 0 && $size > intdiv($memory - memory_get_usage(true), 64))
        ) {
            throw new DeclarationObservationUnavailable();
        }
        $this->input -= $size;
    }
}
