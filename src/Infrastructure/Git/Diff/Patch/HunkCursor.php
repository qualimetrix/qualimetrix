<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Git\Diff\Patch;

/** Counts consumed lines, so a zero-length range starts at its stated anchor. */
final class HunkCursor
{
    public private(set) int $position = 0;
    public private(set) int $remaining = 0;
    private bool $closed = false;

    public function begin(string $start, string $count): ?int
    {
        $length = $count === '' ? 1 : (int) $count;
        $before = (int) $start - ($length === 0 ? 0 : 1);
        $gap = $before - $this->position;
        if ($gap < 0 || $length > \PHP_INT_MAX - $before || $this->remaining !== 0) {
            return null;
        }

        if ($this->closed && ($gap !== 0 || $length !== 0)) {
            return null;
        }

        $this->position = $before;
        $this->remaining = $length;

        return $gap;
    }

    public function advance(): bool
    {
        if ($this->remaining === 0) {
            return false;
        }

        ++$this->position;
        --$this->remaining;

        return true;
    }

    public function close(): bool
    {
        $this->closed = true;

        return $this->remaining === 0;
    }
}
