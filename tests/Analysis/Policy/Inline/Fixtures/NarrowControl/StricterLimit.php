<?php

declare(strict_types=1);

namespace Fixtures\NarrowControl;

/**
 * A limit that only tightens the one in force, and moves no finding.
 *
 * Both boundaries sit below the defaults, because one looser boundary would
 * make the directive inert.
 */
final class StricterLimit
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
