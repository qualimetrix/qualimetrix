<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Format;

use Closure;
use HashContext;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Observation\GraphRecords;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentRecordsInterface;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceOutcome;
use Qualimetrix\Analysis\Run\Contract\Observation\RosterRecords;
use Qualimetrix\Analysis\Run\Contract\Observation\SourceRecord;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\AnalysisObservation;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\MeasurementTransfer;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\ImageSessionInterface;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\ImageWriteFailure;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\PendingImageInterface;
use Qualimetrix\Analysis\Snapshot\Format\Installation\InstallRecords;
use Qualimetrix\Analysis\Snapshot\Format\Owners\OwnerIndex;
use Qualimetrix\Analysis\Snapshot\Retention\HistoryCategory;
use RuntimeException;
use UnexpectedValueException;

/** Bind the decoded owner tuples to the actual transfers, including the early source batch. */
final class ImageCandidate
{
    /** @var array<string, string> */
    private array $expected = [];
    private readonly HashContext $roster;

    public function __construct(
        private readonly PendingImageInterface $image,
        private readonly AssignmentRecordsInterface $assignments,
        private readonly ObservationReader $reader,
    ) {
        $this->roster = hash_init('sha256');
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

    /** @param list<SourceOutcome> $outcomes */
    public function sources(array $outcomes): ?RuntimeException
    {
        try {
            $this->image->append('sources', $this->encode('sources', $this->sourceRows($outcomes)));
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
     * @param Closure(): void $cancel
     */
    public function publish(AnalysisObservation $observation, Publication $publication, Closure $cancel): void
    {
        $cancel();
        $this->image->append('summary', $this->encode('summary', SnapshotSummary::rows($publication, $observation)));
        foreach ($this->sections($observation, $publication, $cancel) as $name => $records) {
            $cancel();
            $this->image->append($name, $this->encode($name, $records));
        }
        $checkpoint = function (int $bytes) use ($cancel): void {
            $cancel();
            $this->image->checkpoint($bytes);
        };
        $this->image->append('outgoing', $this->encode('outgoing', GraphRecords::outgoingIndex($observation->graph, $checkpoint)));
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

    /**
     * @param list<SourceOutcome> $outcomes
     *
     * @return iterable<list<mixed>>
     */
    private function sourceRows(array $outcomes): iterable
    {
        yield ['sources', \count($outcomes)];
        foreach ($outcomes as $outcome) {
            // Correlation distinguishes attempts, but must not randomize the readable ID prefix.
            try {
                hash_update($this->roster, RecordLine::encode([$outcome->slot->publishedPath->value(), $outcome->proof?->sha256, $outcome->failure?->value]));
            } catch (UnexpectedValueException $error) {
                throw new ImageWriteFailure($error->getMessage(), previous: $error);
            }
            yield ['source', SourceRecord::encode($outcome)];
        }
    }

    public function publication(
        AnalysisObservation $observation,
        string $project,
        string $build,
        HistoryCategory $category,
        ?string $pin,
        int $created,
    ): Publication {
        $scope = ScopeRecord::key(ScopeRecord::encode($observation->scope));
        $id = Publication::newId($created, $scope, hash_final($this->roster));

        return new Publication($project, $scope, $build, $id, $created, $category, $pin);
    }

    /**
     * @param Closure():void $cancel
     *
     * @return iterable<string, iterable<list<mixed>>>
     */
    private function sections(AnalysisObservation $observation, Publication $publication, Closure $cancel): iterable
    {
        $scope = ScopeRecord::encode($observation->scope);
        if (ScopeRecord::key($scope) !== $publication->scope) {
            throw new UnexpectedValueException('Snapshot scope changed during publication.');
        }
        yield 'scope' => ScopeRecord::rows($scope);
        yield 'schedule' => self::schedule($observation);
        yield 'roster' => RosterRecords::encode($observation->roster);
        yield 'install' => InstallRecords::encode($observation->install);
        yield 'graph' => GraphRecords::encode($observation->graph);
        $owners = new OwnerIndex(function (int $bytes) use ($cancel): void {
            $cancel();
            $this->image->checkpoint($bytes);
        });
        yield 'views' => $this->assignments->encode($observation->assignments, $owners->observe(...));
        yield 'owners' => $owners->rows($observation->assignments);
    }

    /** @return iterable<list<mixed>> */
    private static function schedule(AnalysisObservation $observation): iterable
    {
        $schedule = $observation->schedule;
        yield ['schedule', $schedule['prepared'], $schedule['queried'], $schedule['paths'] !== null];
        foreach ($schedule['paths'] ?? [] as $path) {
            yield ['question', $path->toCanonical()];
        }
    }
}
