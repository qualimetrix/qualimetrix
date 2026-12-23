<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Contract\Storage;

use Qualimetrix\Analysis\Snapshot\Contract\Capture\AnalysisObservation;
use Qualimetrix\Analysis\Snapshot\Format\LoadedSnapshot;
use Qualimetrix\Analysis\Snapshot\Format\Publication;

/**
 * @phpstan-import-type Summary from SnapshotSelection
 */
final class SnapshotSummary
{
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
