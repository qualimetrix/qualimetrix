<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Configuration\Contract\Refusal;

use Closure;
use Throwable;

/**
 * Judges things that do not depend on one another, so that one refused does
 * not hide the next.
 *
 * There is one operation, and it throws by itself: results can only be had
 * when nothing was refused, so no caller can go on with what a refused item
 * left missing.
 */
final class IndependentRefusals
{
    /**
     * Visits every item in order. When any was refused, throws the first
     * refusal carrying the others once the last item was visited.
     *
     * @template K of array-key
     * @template V
     * @template R
     *
     * @param iterable<K, V> $items
     * @param Closure(V, K): R $visit
     *
     * @throws ConfigurationRefusal
     * @throws Throwable anything else `$visit` throws, at once and without the refusals collected so far
     *
     * @return array<K, R> what `$visit` returned, under the keys of `$items`
     */
    public static function each(iterable $items, Closure $visit): array
    {
        $results = [];
        $refusals = [];
        foreach ($items as $key => $item) {
            try {
                $results[$key] = $visit($item, $key);
            } catch (ConfigurationRefusal $refusal) {
                $refusals[] = $refusal;
            }
        }

        $first = array_shift($refusals);
        if ($first !== null) {
            throw $refusals === [] ? $first : $first->followedBy($refusals);
        }

        return $results;
    }
}
