<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Format;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Observation\GraphRecords;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentRecordsInterface;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\AnalysisObservation;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallLimits;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\ImageSessionInterface;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\ProjectFilesInterface;
use Throwable;
use UnexpectedValueException;

final readonly class ObservationReader
{
    private ObservationReplay $replay;

    public function __construct(private InstallLimits $limits, private string $build, AssignmentRecordsInterface $assignments)
    {
        $this->replay = new ObservationReplay($limits, $build, $assignments);
    }

    public function stored(ImageSessionInterface $session, string $project, string $id): StoredSnapshot
    {
        $publication = Publication::read($session->terminal(), null);
        if ([$publication->project, $publication->id, $publication->build] !== [$project, $id, $this->build]) {
            throw new UnexpectedValueException('Incompatible or misplaced snapshot.');
        }
        $summary = SnapshotSummary::read($session, $publication, $this->limits);

        return new StoredSnapshot($summary, $session, fn() => $this->replay->graph($session, $publication, $summary['views']), $this->limits);
    }

    public function fixed(ProjectFilesInterface $files, string $id): LoadedSnapshot
    {
        if (!Publication::validId($id)) {
            throw new UnexpectedValueException('Invalid snapshot ID.');
        }
        $session = ($files->hold($id))($this->build);
        try {
            $session->verify();

            return $this->image($session, $files->projectKey(), $id);
        } finally {
            $session->release();
        }
    }

    /** @param array<string,string>|null $expected */
    public function image(ImageSessionInterface $session, string $project, string $id, ?AnalysisObservation $accepted = null, ?array $expected = null): LoadedSnapshot
    {
        try {
            $publication = Publication::read($session->terminal(), null);

            [$loaded, $names, $summary, $measurements] = $this->replay->restore($session, $project, $id, $publication->suffix(), $accepted, $expected);
            SnapshotSummary::verify($loaded, $summary);
            $rows = GraphRecords::outgoingIndex($loaded->graph, $session->checkpoint(...));
            RecordCursor::consume(RecordCursor::tuples($session, 'outgoing', $expected), static function (array $row) use ($rows): void {
                if ($rows->current() !== $row) {
                    throw new UnexpectedValueException('Outgoing index contradicts the graph.');
                }
                $rows->next();
            });
            if ($rows->valid()) {
                throw new UnexpectedValueException('Incomplete outgoing index.');
            }
            $reader = new MeasurementReader($session);
            $reader->verify($loaded, $measurements, $names);
            $session->checkpoint(0);

            return $loaded;
        } catch (Throwable $failure) {
            // Trace arguments can keep a failed decoder and its suspended cursors alive.
            $session->release();
            throw $failure;
        }
    }
}
