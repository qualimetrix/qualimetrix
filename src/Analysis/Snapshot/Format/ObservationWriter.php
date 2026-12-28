<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Format;

use HashContext;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Observation\GraphRecords;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentRecordsInterface;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceOutcome;
use Qualimetrix\Analysis\Run\Contract\Observation\RosterRecords;
use Qualimetrix\Analysis\Run\Contract\Observation\SourceRecord;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\AnalysisObservation;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallLimits;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\ImageWriteFailure;
use Qualimetrix\Analysis\Snapshot\Format\Installation\InstallRecords;
use Qualimetrix\Analysis\Snapshot\Retention\HistoryCategory;
use UnexpectedValueException;

/** Only the checked document and a rolling roster digest span the two transfers. */
final readonly class ObservationWriter
{
    private Document $document;
    private HashContext $roster;

    public function __construct(private AssignmentRecordsInterface $assignments)
    {
        $this->document = new Document();
        $this->roster = hash_init('sha256');
    }

    public function verifier(InstallLimits $limits, string $build): ObservationReader
    {
        return new ObservationReader($limits, $build, $this->assignments);
    }

    /**
     * @param list<SourceOutcome> $outcomes
     *
     * @return iterable<string>
     */
    public function sources(array $outcomes): iterable
    {
        foreach ($this->sourceRows($outcomes) as $row) {
            yield $this->document->line($row);
        }
    }

    /**
     * @param list<SourceOutcome> $outcomes
     *
     * @return iterable<list<mixed>>
     */
    public function sourceRows(array $outcomes): iterable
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

    /** @return iterable<string> */
    public function finish(AnalysisObservation $observation, Publication $publication): iterable
    {
        foreach ($this->sections($observation, $publication) as $name => $records) {
            if ($name === 'scope' || $name === 'schedule') {
                foreach ($records as $row) {
                    yield $this->document->line($row);
                }
            } else {
                yield from $this->section($name, $records);
            }
        }
        yield $this->document->finish($publication);
    }

    /** @return iterable<string, iterable<list<mixed>>> */
    public function sections(AnalysisObservation $observation, Publication $publication): iterable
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
        yield 'views' => $this->assignments->encode($observation->assignments);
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

    /**
     * @param iterable<list<mixed>> $records
     *
     * @return iterable<string>
     */
    private function section(string $name, iterable $records): iterable
    {
        yield $this->document->line(['section', $name]);
        foreach ($records as $record) {
            yield $this->document->line([$name, $record]);
        }
    }
}
