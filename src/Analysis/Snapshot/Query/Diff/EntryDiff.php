<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Query\Diff;

use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentRead;

/** @phpstan-import-type Changes from RowDiff */
final class EntryDiff
{
    /** @return array{entryCriteria?:Changes, entryOutcomes?:Changes, maxReachWork?:Changes} */
    public static function compare(AssignmentRead $before, AssignmentRead $after, RowDiff $diff): array
    {
        $result = [];
        if ($before->entryCriteria() !== $after->entryCriteria()) {
            $result['entryCriteria'] = $diff->rows(self::criteria($before, $diff), self::criteria($after, $diff));
        }
        $left = $before->entryOutcomes();
        $right = $after->entryOutcomes();
        if ($left !== $right) {
            $changes = RowDiff::EMPTY;
            self::changed($changes, 'removed', $left, $right, $diff);
            self::changed($changes, 'added', $right, $left, $diff);
            $result['entryOutcomes'] = $changes;
        }
        if ($before->maxReachWork() !== $after->maxReachWork()) {
            $result['maxReachWork'] = $diff->rows([['value' => $before->maxReachWork()]], [['value' => $after->maxReachWork()]]);
        }

        return $result;
    }

    /** @return list<array{position:int, field:string, value:string|int|bool|null}> */
    private static function criteria(AssignmentRead $evidence, RowDiff $diff): array
    {
        $rows = [];
        foreach ($evidence->entryCriteria() as $position => $clause) {
            foreach ($clause as $part => $criteria) {
                foreach (ViewPolicy::values($part, $criteria) as $field => $value) {
                    $diff->appending(\count($rows));
                    $rows[] = compact('position', 'field', 'value');
                }
            }
        }

        return $rows;
    }

    /**
     * Outcome maps already follow canonical name order. Materialize only displayed changes.
     *
     * @param Changes $changes
     * @param 'removed'|'added' $side
     * @param array<string,string> $rows
     * @param array<string,string> $other
     */
    private static function changed(array &$changes, string $side, array $rows, array $other, RowDiff $diff): void
    {
        foreach ($rows as $name => $outcomes) {
            $diff->check();
            if (($other[$name] ?? null) === $outcomes) {
                continue;
            }
            if (\count($changes[$side]) < $diff->limit) {
                $diff->appending(\count($changes[$side]));
                $changes[$side][] = compact('name', 'outcomes');
            } else {
                ++$changes['omitted'][$side];
            }
        }
    }
}
