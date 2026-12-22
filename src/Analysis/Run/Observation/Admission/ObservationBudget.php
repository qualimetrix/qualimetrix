<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Observation\Admission;

/** One independent pass. Count entries and variable bytes, including repetitions. */
final class ObservationBudget
{
    public function __construct(private int $entries, private int $bytes) {}

    public function reserve(int $entries, int $bytes, string|false|null ...$parts): bool
    {
        if ($entries > $this->entries || $bytes > $this->bytes) {
            return false;
        }
        $this->entries -= $entries;
        $this->bytes -= $bytes;

        foreach ($parts as $part) {
            $size = \strlen((string) $part);
            if ($size > $this->bytes) {
                return false;
            }
            $this->bytes -= $size;
        }

        return true;
    }

    public function row(?string ...$parts): bool
    {
        return $this->reserve(1, 0, ...$parts);
    }

    public function canonicalKey(?string ...$parts): bool
    {
        // Prefixes, separators and decimal ordinal, then worst-case percent escaping.
        if (!$this->reserve(1, 48)) {
            return false;
        }
        foreach ($parts as $part) {
            $length = \strlen($part ?? '');
            if ($length > intdiv($this->bytes, 3)) {
                return false;
            }
            $this->bytes -= 3 * $length;
        }

        return true;
    }

    /** @param array<array-key, mixed> $fields Fixed-depth path, mapping, issue and reason records. */
    public function fields(array $fields): bool
    {
        foreach ($fields as $key => $value) {
            $name = \is_string($key) ? $key : null;
            if (\is_array($value)) {
                if (!$this->row($name) || !$this->fields($value)) {
                    return false;
                }
            } elseif (!$this->row($name, (string) $value)) {
                return false;
            }
        }

        return true;
    }
}
