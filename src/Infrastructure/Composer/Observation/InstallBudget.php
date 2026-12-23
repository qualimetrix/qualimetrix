<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Composer\Observation;

use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallLimits;
use Qualimetrix\Infrastructure\Composer\Declaration\Observation\DeclarationObservationUnavailable;

/** Evidence and transient placement work share E/B. Parser input and distinct metadata each have their own B. */
final class InstallBudget
{
    private int $entries;
    private int $bytes;
    private int $input;
    private int $metadata;
    public private(set) bool $valid = true;
    public private(set) bool $limitExceeded = false;

    public function __construct(private readonly InstallLimits $limits)
    {
        $this->entries = $limits->maxEntries;
        $this->bytes = $this->input = $this->metadata = $limits->maxBytes;
    }

    public function maxEntries(): int
    {
        return $this->limits->maxEntries;
    }

    /** Charge repeated temporary representations without forming an overflowing product. */
    public function requireCopies(int $copies, int $entries, int $bytes): void
    {
        if ($copies === 0) {
            $this->require(0, 0);

            return;
        }
        if ($entries > intdiv($this->entries, $copies) || $bytes > intdiv($this->bytes, $copies)) {
            $this->exhaust();

            throw new DeclarationObservationUnavailable();
        }
        $this->require($entries * $copies, $bytes * $copies);
    }

    public function reserve(int $entries, int $bytes): bool
    {
        if (!$this->valid) {
            return false;
        }
        if ($entries > $this->entries || $bytes > $this->bytes) {
            return $this->exhaust();
        }
        $this->entries -= $entries;
        $this->bytes -= $bytes;

        return true;
    }

    /** @param array<mixed> $values */
    public function reserveValues(array $values): bool
    {
        if (!$this->reserve(\count($values), 0)) {
            return false;
        }
        foreach ($values as $value) {
            if (\is_string($value) && !$this->reserve(0, \strlen($value))) {
                return false;
            }
            if (\is_array($value) && !$this->reserveValues($value)) {
                return false;
            }
        }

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

    public function exhaust(): false
    {
        if ($this->valid) {
            $this->limitExceeded = true;
            $this->valid = false;
        }

        return false;
    }

    public function sentinel(int $bytes): bool
    {
        if (!$this->valid || $bytes < 0) {
            return false;
        }
        if ($bytes > $this->metadata) {
            return $this->exhaust();
        }
        $this->metadata -= $bytes;

        return true;
    }

    public function admit(int $size): void
    {
        if (!$this->valid || $size < 0) {
            throw new DeclarationObservationUnavailable();
        }
        if ($size > $this->limits->maxFileBytes || $size > $this->input) {
            $this->exhaust();
            throw new DeclarationObservationUnavailable();
        }
        if (!$this->hasHeadroom($size)) {
            $this->invalidate();
            throw new DeclarationObservationUnavailable();
        }
        $this->input -= $size;
    }

    private function hasHeadroom(int $size): bool
    {
        // PHP accepts some malformed limits with a warning and a fallback integer.
        $limit = (string) \ini_get('memory_limit');
        set_error_handler(function (): never {
            $this->invalidate();

            throw new DeclarationObservationUnavailable();
        }, \E_WARNING);
        try {
            $memory = ini_parse_quantity($limit);
        } finally {
            restore_error_handler();
        }

        return $memory <= 0 || $size <= intdiv($memory - memory_get_usage(true), 64);
    }
}
