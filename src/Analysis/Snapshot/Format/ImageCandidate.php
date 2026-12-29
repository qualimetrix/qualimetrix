<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Format;

use Closure;
use LogicException;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\AnalysisObservation;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\MeasurementTransfer;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\ImageFilesInterface;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\ImageSessionInterface;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\ImageWriteFailure;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\PendingImageInterface;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\ProjectFilesInterface;
use RuntimeException;
use UnexpectedValueException;

/** Bind the decoded owner tuples to the actual transfers, including the early source batch. */
final class ImageCandidate
{
    /** @var array<string, string> */
    private array $expected = [];
    private readonly PendingImageInterface $image;

    public function __construct(ProjectFilesInterface $files, private readonly ObservationReader $reader)
    {
        $this->image = $files instanceof ImageFilesInterface ? $files->beginImage() : throw new LogicException('Expected image storage.');
    }

    /** @return 'pending'|'attempting'|'committed' */
    public function publicationState(): string
    {
        return $this->image->publicationState();
    }

    public function discard(): void
    {
        $this->image->discard();
    }

    /** @param iterable<list<mixed>> $rows */
    public function sources(iterable $rows): ?RuntimeException
    {
        try {
            $this->image->append('sources', $this->encode('sources', $rows));
        } catch (ImageWriteFailure $error) {
            return $error;
        }

        return null;
    }

    /** @param Closure(): void $cancel */
    public function measurements(MeasurementTransfer $transfer, Closure $cancel): void
    {
        $cancel();
        $rows = (new MeasurementWriter($this->image, $cancel))->write($transfer->take());
        $this->image->append('measurement', $this->encode('measurement', $rows));
    }

    /**
     * @param iterable<list<mixed>> $records
     *
     * @return iterable<string>
     */
    private function encode(string $name, iterable $records): iterable
    {
        $digest = hash_init('sha256');
        foreach ($records as $record) {
            hash_update($digest, serialize($record));
            try {
                $line = RecordLine::encode($record);
            } catch (UnexpectedValueException $error) {
                throw new ImageWriteFailure('Cannot encode snapshot record.', previous: $error);
            }
            yield $line;
        }
        $this->expected[$name] = hash_final($digest, true);
    }

    /**
     * @param iterable<string, iterable<list<mixed>>> $sections
     * @param Closure(): void $cancel
     */
    public function publish(iterable $sections, AnalysisObservation $observation, Publication $publication, Closure $cancel): void
    {
        $cancel();
        $this->image->append('summary', $this->encode('summary', SnapshotSummary::rows($publication, $observation)));
        foreach ($sections as $name => $records) {
            $cancel();
            $this->image->append($name, $this->encode($name, $records));
        }
        $receipt = $this->image->seal(
            $publication->suffix(),
            $publication->terminal(...),
            function (ImageSessionInterface $session) use ($publication, $observation): void {
                $this->reader->image($session, $publication->project, $publication->id, $observation, $this->expected);
            },
            $cancel,
        );
        $this->image->publish($receipt, $cancel);
    }
}
