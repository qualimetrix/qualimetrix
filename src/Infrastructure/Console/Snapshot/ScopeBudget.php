<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot;

/** One scope pass. Charge each collection entry and variable spelling before retention. */
final class ScopeBudget
{
    public function __construct(private int $entries, private int $bytes) {}

    public function row(?string ...$parts): bool
    {
        if ($this->entries < 1) {
            return false;
        }
        --$this->entries;
        foreach ($parts as $part) {
            $size = \strlen($part ?? '');
            if ($size > $this->bytes) {
                return false;
            }
            $this->bytes -= $size;
        }

        return true;
    }

    /**
     * Only the fixed-depth path, mapping, issue and reason records of measured scope.
     * Count prefixes even for empty mappings and repeated elements independently.
     *
     * @param array<array-key, mixed> $fields
     */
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
