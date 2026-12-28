<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\SQLite;

use Closure;
use IteratorAggregate;
use Traversable;

/** @implements IteratorAggregate<int, string> */
final readonly class DatabaseSection implements IteratorAggregate
{
    /** @param Closure(): Traversable<int, string> $cursor */
    public function __construct(private Closure $cursor) {}

    public function getIterator(): Traversable
    {
        return ($this->cursor)();
    }
}
