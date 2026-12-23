<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Contract\Storage;

use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentRecordsInterface;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\AnalysisObservation;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallLimits;
use Qualimetrix\Analysis\Snapshot\Format\LoadedSnapshot;
use Qualimetrix\Analysis\Snapshot\Format\ObservationReader;
use Qualimetrix\Analysis\Snapshot\Format\Publication;

/**
 * @phpstan-type Summary array{id:string,created:int,status:string,scope:string,complete:bool,files:int,declarations:int,dependencies:int,views:list<string>,failures:list<array{string,string}>,pin:?string,reason?:string,warning?:string}
 */
final class SnapshotSummary
{
    /** @return Summary */
    public static function fixed(ProjectFilesInterface $files, string $id, string $build, InstallLimits $limits, AssignmentRecordsInterface $assignments): array
    {
        $snapshot = (new ObservationReader($limits, $build, $assignments))->fixed($files, $id);
        return self::describe($snapshot->publication, $snapshot);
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
