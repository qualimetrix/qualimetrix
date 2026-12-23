<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Contract\Storage;

use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentRecordsInterface;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallLimits;
use Qualimetrix\Analysis\Snapshot\Format\ObservationReader;

/**
 * @phpstan-type Summary array{id:string,created:int,status:string,scope:string,complete:bool,files:int,declarations:int,dependencies:int,views:list<string>,failures:list<array{string,string}>,pin:?string}
 */
final class SnapshotSummary
{
    /** @return Summary */
    public static function fixed(ProjectFilesInterface $files, string $id, string $build, InstallLimits $limits, AssignmentRecordsInterface $assignments): array
    {
        $snapshot = (new ObservationReader($limits, $build, $assignments))->fixed($files, $id);
        $publication = $snapshot->publication;
        $failures = [];
        foreach ($snapshot->roster['failures'] as [$path, $code]) {
            $failures[] = [$code, $path];
        }

        return [
            'id' => $publication->id,
            'created' => $publication->created,
            'status' => 'fixed snapshot',
            'scope' => $publication->scope,
            'complete' => $failures === [],
            'files' => \count($snapshot->roster['analyzedFiles']),
            'declarations' => \count($snapshot->graph->input->declarations),
            'dependencies' => \count($snapshot->graph->input->dependencies),
            'views' => $snapshot->assignments->viewNames(),
            'failures' => $failures,
            'pin' => $publication->pin,
        ];
    }
}
