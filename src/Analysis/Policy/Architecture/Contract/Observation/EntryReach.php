<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Contract\Observation;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyFactsInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachIndex;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachWork;

/** Static entry reach shared by analysis and verified graph questions. */
final class EntryReach
{
    /**
     * @param array<string, string> $outcomes One byte per clause (1, 0, ?) for each declared logical FQN.
     *
     * @return array{roots: list<string>, possible: list<string>}
     */
    public static function roots(array $outcomes): array
    {
        ksort($outcomes, \SORT_STRING);

        return self::orderedRoots($outcomes);
    }

    /**
     * @param array<string,string> $outcomes Ordered by declared logical name.
     *
     * @return array{roots:list<string>,possible:list<string>}
     */
    private static function orderedRoots(array $outcomes): array
    {
        $roots = $possible = [];
        foreach ($outcomes as $name => $row) {
            if (str_contains($row, '1')) {
                $roots[] = $name;
            } elseif (str_contains($row, '?')) {
                $possible[] = $name;
            }
        }
        return ['roots' => $roots, 'possible' => $possible];
    }

    /**
     * @param array<string, string> $outcomes Verified outcomes for exactly the declared logical FQNs.
     *
     * @qmx-ignore code-smell.boolean-argument -- Collection completeness is an observed input to the absence proof.
     *
     * @return array{roots: list<string>, possible: list<string>, uncertain: list<string>, unreached: list<string>, gap: bool}
     */
    public static function classify(DependencyFactsInterface $graph, array $outcomes, bool $complete, ReachWork $work): array
    {
        // One ordering pass covers roots and both disjoint result lists.
        ksort($outcomes, \SORT_STRING);
        $entries = self::orderedRoots($outcomes);
        if (!$complete || $entries['roots'] === []) {
            $work->charge();

            return $entries + ['uncertain' => [], 'unreached' => [], 'gap' => true];
        }

        $index = (new ReachIndex($graph, $work))->throughImplementations();
        $proven = $index->multiSourceReach($entries['roots']);
        // A proven root may only name a type that a possible root demands; the vertex tells them apart.
        $second = $index->multiSourceReach($entries['possible'], static fn(string $vertex): bool => !$proven->reaches($vertex));

        $uncertain = $unreached = [];
        foreach ($outcomes as $name => $_) {
            if ($second->reaches($name) && !$proven->reaches($name)) {
                $work->charge();
                $uncertain[] = $name;
            } elseif (!$proven->reaches($name)) {
                $unreached[] = $name;
            }
        }
        return $entries + ['uncertain' => $uncertain, 'unreached' => $unreached, 'gap' => $uncertain !== []];
    }
}
