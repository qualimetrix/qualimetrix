<?php

declare(strict_types=1);

namespace Qualimetrix\Reporting\Formatter\Detail;

use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Reporting\Contract\Formatting\FormatterContext;
use Qualimetrix\Reporting\Contract\Report\Report;
use Qualimetrix\Reporting\Formatter\Ordering\FindingSorter;

/** Groups only visible events, preserving their relative order within each component. */
final class CycleGroups
{
    /**
     * @param list<Finding> $sorted
     *
     * @return array{list<Finding>, array<array-key, non-empty-list<Finding>>}
     */
    public static function split(array $sorted, bool $isGroupByExplicit): array
    {
        if ($isGroupByExplicit) {
            return [$sorted, []];
        }

        $ordinary = [];
        $components = [];
        foreach ($sorted as $finding) {
            $key = $finding->cycleExplanation()?->groupingKey();
            if ($key === null) {
                $ordinary[] = $finding;
            } else {
                $components[$key][] = $finding;
            }
        }

        return [$ordinary, $components];
    }

    /**
     * Compact output has no file headers. Place each component at its first event.
     *
     * @return iterable<int, Finding>
     */
    public static function compact(Report $report, FormatterContext $context): iterable
    {
        $sorted = FindingSorter::sort($report->findings, $context->groupBy, $report->fileNamespaces);
        [, $components] = self::split($sorted, $context->isGroupByExplicit);
        if ($components === []) {
            yield from $sorted;
            return;
        }

        foreach ($sorted as $finding) {
            $key = $finding->cycleExplanation()?->groupingKey();
            if ($key === null) {
                yield $finding;
            } elseif (isset($components[$key])) {
                yield from $components[$key];
                unset($components[$key]);
            }
        }
    }
}
