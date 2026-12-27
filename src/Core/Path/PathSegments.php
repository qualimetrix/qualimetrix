<?php

declare(strict_types=1);

namespace Qualimetrix\Core\Path;

/** @internal */
trait PathSegments
{
    /** Returns the slash-separated tail, empty at the base or null beyond it. */
    private static function normalizeSegments(string $value): ?string
    {
        $resolved = [];
        foreach (explode('/', $value) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }

            if ($segment === '..') {
                if ($resolved === []) {
                    return null;
                }
                array_pop($resolved);

                continue;
            }

            $resolved[] = $segment;
        }

        return implode('/', $resolved);
    }
}
