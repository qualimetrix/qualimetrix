<?php

declare(strict_types=1);

namespace Fixtures\NarrowControl;

/**
 * A limit stricter than the one in force that nothing has reached.
 *
 * Both boundaries sit below the defaults, because one looser boundary would
 * make the directive inert.
 */
final class UnreachedGuard
{
    /**
     * @qmx-threshold complexity.ccn warning=5 error=15 -- guard: a straight-line method stays below
     *                both boundaries.
     */
    public function guarded(): int
    {
        return 1;
    }
}
