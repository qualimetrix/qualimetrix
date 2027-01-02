<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Query;

use Closure;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentRead;
use Qualimetrix\Analysis\Snapshot\Format\StoredViews;
use UnexpectedValueException;

/**
 * A definite layer name, true for uncertain, false for unassigned.
 *
 * @phpstan-import-type Owners from \Qualimetrix\Analysis\Snapshot\Query\Metrics\Join\JoinPopulation
 */
final class MetricOwners
{
    /**
     * @param Closure(int):void $checkpoint
     *
     * @return Owners
     */
    public static function collect(AssignmentRead $facts, string $view, Closure $checkpoint): array
    {
        $owners = [];
        $observe = static function (array $row) use ($view, $checkpoint, &$owners): void {
            if ($row['viewName'] !== $view) {
                return;
            }
            $checkpoint(2048 + 96 * \count($owners));
            $name = $row['observedName'];
            if (isset($owners[$name])) {
                throw new UnexpectedValueException('Duplicate view assignment.');
            }
            // As in ViewQuery::groupings(), even a single contender can be uncertain.
            $owners[$name] = $row['undecided'] !== [] ? true : ($row['matches'][0]['layerName'] ?? false);
        };
        if ($facts instanceof StoredViews && $facts->observeAdmission($observe)) {
            return $owners;
        }
        foreach ($facts->assignments() as $row) {
            $observe($row);
            unset($row);
        }

        return $owners;
    }
}
