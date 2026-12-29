<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\SQLite;

use Closure;
use IteratorAggregate;
use Traversable;

/**
 * @template T
 *
 * @implements IteratorAggregate<int, T>
 */
final readonly class DatabaseSection implements IteratorAggregate
{
    /** @param Closure(): Traversable<int, T> $cursor */
    public function __construct(private Closure $cursor) {}

    public function getIterator(): Traversable
    {
        // A retained generator created by a bound closure keeps its owner even
        // after exhaustion. A method generator drops the factory on unwind.
        yield from ($this->cursor)();
    }
}
