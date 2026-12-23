<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Query\Diff;

use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentEvidence;

/** @phpstan-import-type Changes from RowDiff */
final class EntryDiff
{
    /** @return array{entryCriteria?:Changes, entryOutcomes?:Changes, maxReachWork?:Changes} */
    public static function compare(AssignmentEvidence $before, AssignmentEvidence $after, int $limit): array
    {
        $result = [];
        if ($before->entryCriteria() !== $after->entryCriteria()) {
            $result['entryCriteria'] = RowDiff::rows(self::criteria($before), self::criteria($after), $limit);
        }
        $left = $before->entryOutcomes();
        $right = $after->entryOutcomes();
        if ($left !== $right) {
            $changes = RowDiff::EMPTY;
            self::changed($changes, 'removed', $left, $right, $limit);
            self::changed($changes, 'added', $right, $left, $limit);
            $result['entryOutcomes'] = $changes;
        }
        if ($before->maxReachWork() !== $after->maxReachWork()) {
            $result['maxReachWork'] = RowDiff::rows([['value' => $before->maxReachWork()]], [['value' => $after->maxReachWork()]], $limit);
        }

        return $result;
    }

    /** @return list<array{position:int, field:string, value:string|int|bool|null}> */
    private static function criteria(AssignmentEvidence $evidence): array
    {
        $rows = [];
        foreach ($evidence->entryCriteria() as $position => $clause) {
            foreach ($clause as $part => $criteria) {
                foreach (ViewPolicy::values($part, $criteria) as $field => $value) {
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
    private static function changed(array &$changes, string $side, array $rows, array $other, int $limit): void
    {
        foreach ($rows as $name => $outcomes) {
            if (($other[$name] ?? null) === $outcomes) {
                continue;
            }
            if (\count($changes[$side]) < $limit) {
                $changes[$side][] = compact('name', 'outcomes');
            } else {
                ++$changes['omitted'][$side];
            }
        }
    }
}
