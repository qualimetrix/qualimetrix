<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Run\Integration;

use Qualimetrix\Analysis\Run\Contract\Collection\SourceVersionInterface;

/** Match only in a child, keeping the key stable for parent-side validation. */
final readonly class ChildSourceVersion implements SourceVersionInterface
{
    public function __construct(private int $parent, private string $digest) {}

    public function matches(string $bytes): bool
    {
        return getmypid() !== $this->parent && hash('sha256', $bytes) === $this->digest;
    }

    public function key(): string
    {
        return $this->digest;
    }
}
