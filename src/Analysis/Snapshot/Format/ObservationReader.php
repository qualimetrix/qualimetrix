<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Format;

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

    public function __construct(InstallLimits $limits, private string $build, AssignmentRecordsInterface $assignments)
    {
        $this->replay = new ObservationReplay($limits, $build, $assignments);
    }

    public function fixed(ProjectFilesInterface $files, string $id): LoadedSnapshot
    {
        if (!Publication::validId($id)) {
            throw new UnexpectedValueException('Invalid snapshot ID.');
        }
        return $this->held($files, $id, $files->read($id));
    }

    /** @param array{string, iterable<string>} $input */
    public function held(ProjectFilesInterface $files, string $id, array $input): LoadedSnapshot
    {
        [$suffix, $lines] = $input;
        // A body written under another build's rules can fail anywhere. Say what is wrong with the file first.
        if (Publication::buildOf($suffix) !== $this->build) {
            throw new UnexpectedValueException('Incompatible snapshot: another QMX build or PHP runtime created it. Create a new snapshot, or read this one with that build.');
        }

        return $this->replay->restore(new RecordCursor($lines), $files->projectKey(), $id, $suffix, null);
    }

    /** @param array<string,string>|null $expected */
    public function image(ImageSessionInterface $session, string $project, string $id, ?AnalysisObservation $accepted = null, ?array $expected = null): LoadedSnapshot
    {
        try {
            $publication = Publication::read($session->terminal(), null);

            return $this->replay->restore(new RecordCursor($session, $expected), $project, $id, $publication->suffix(), $accepted);
        } catch (Throwable $failure) {
            // Trace arguments can keep a failed decoder and its suspended cursors alive.
            $session->release();
            throw $failure;
        }
    }
}
