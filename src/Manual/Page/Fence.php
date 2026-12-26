<?php

declare(strict_types=1);

namespace Qualimetrix\Manual\Page;

/** Follows fenced code while the lines of a text are read in order. */
final class Fence
{
    private ?string $marker = null;

    /** Whether the line belongs to fenced code; the opening and closing lines do. */
    public function covers(string $line): bool
    {
        $isMarker = preg_match('/^\s*(`{3,}|~{3,})(.*)$/', $line, $match) === 1;

        if ($this->marker !== null) {
            if ($isMarker && str_starts_with($match[1], $this->marker) && trim($match[2]) === '') {
                $this->marker = null;
            }

            return true;
        }

        if ($isMarker) {
            $this->marker = $match[1];
        }

        return $isMarker;
    }

    public function isOpen(): bool
    {
        return $this->marker !== null;
    }
}
