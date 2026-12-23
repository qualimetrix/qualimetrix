<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot;

/** Charge the fingerprint and displayed path exclusions before retention. */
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
}
