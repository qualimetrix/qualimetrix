<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Format;

use Generator;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\AnalysisObservation;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\SnapshotSelection;
use UnexpectedValueException;

/**
 * @phpstan-import-type Summary from SnapshotSelection
 */
final class SnapshotSummary
{
    /** @param iterable<list<mixed>> $rows */
    public static function verify(LoadedSnapshot $snapshot, iterable $rows): void
    {
        $expected = self::rows($snapshot->publication, $snapshot);
        foreach ($rows as $row) {
            if ($expected->current() !== $row) {
                throw new UnexpectedValueException('Snapshot summary contradicts the observation.');
            }
            $expected->next();
        }
        if ($expected->valid()) {
            throw new UnexpectedValueException('Incomplete snapshot summary.');
        }
    }

    /** @return Generator<int,list<mixed>> */
    public static function rows(Publication $publication, AnalysisObservation|LoadedSnapshot $snapshot): Generator
    {
        $coverage = $snapshot instanceof AnalysisObservation ? $snapshot->roster->coverage : $snapshot->roster;
        yield [
            'summary', $publication->id, $publication->project, $publication->scope, $publication->build,
            $publication->created, $publication->category->name, $publication->pin,
            \count($coverage['analyzedFiles']), \count($snapshot->graph->input->declarations),
            \count($snapshot->graph->input->dependencies), \count($coverage['failures']),
        ];
        foreach ($snapshot->assignments->viewNames() as $view) {
            yield ['view', $view];
        }
        foreach ($coverage['failures'] as [$path, $code]) {
            yield ['failure', $code, $path];
        }
    }

    /** @return Summary */
    public static function describe(Publication $publication, AnalysisObservation|LoadedSnapshot $snapshot): array
    {
        $coverage = $snapshot instanceof AnalysisObservation ? $snapshot->roster->coverage : $snapshot->roster;
        $failures = [];
        foreach ($coverage['failures'] as [$path, $code]) {
            $failures[] = [$code, $path];
        }

        return [
            'id' => $publication->id,
            'created' => $publication->created,
            'status' => $snapshot instanceof AnalysisObservation ? 'created' : 'fixed snapshot',
            'scope' => $publication->scope,
            'complete' => $failures === [],
            'files' => \count($coverage['analyzedFiles']),
            'declarations' => \count($snapshot->graph->input->declarations),
            'dependencies' => \count($snapshot->graph->input->dependencies),
            'views' => $snapshot->assignments->viewNames(),
            'failures' => $failures,
            'pin' => $publication->pin,
        ];
    }
}
