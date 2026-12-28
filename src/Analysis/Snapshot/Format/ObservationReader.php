<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Format;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Observation\GraphRecords;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentRecordsInterface;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceOutcome;
use Qualimetrix\Analysis\Run\Contract\Observation\RosterRecords;
use Qualimetrix\Analysis\Run\Contract\Observation\SourceRecord;
use Qualimetrix\Analysis\Snapshot\Capture\ClosedInstall;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\AnalysisObservation;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallLimits;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\ImageSessionInterface;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\ProjectFilesInterface;
use Qualimetrix\Analysis\Snapshot\Format\Installation\InstallRecords;
use UnexpectedValueException;

/**
 * @qmx-threshold coupling.instability 0.875001 -- Both storage formats share one cross-owner check of roster, graph, installation and assignments.
 */
final readonly class ObservationReader
{
    public function __construct(private InstallLimits $limits, private string $build, private AssignmentRecordsInterface $assignments) {}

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
        return $this->restore(new RecordCursor($lines), $files->projectKey(), $id, $suffix, null);
    }

    /** @param array<string,string>|null $expected */
    public function image(ImageSessionInterface $session, string $project, string $id, ?AnalysisObservation $accepted = null, ?array $expected = null): LoadedSnapshot
    {
        $publication = Publication::read($session->terminal(), null);

        return $this->restore(new RecordCursor($session, $expected), $project, $id, $publication->suffix(), $accepted);
    }

    private function restore(RecordCursor $cursor, string $projectKey, string $id, string $suffix, ?AnalysisObservation $accepted): LoadedSnapshot
    {
        $sources = $this->sources($cursor);
        $scope = ScopeRecord::read($cursor, $this->limits->maxEntries);
        $key = ScopeRecord::key($scope);
        $schedule = $this->schedule($cursor);
        $entries = $this->limits->maxEntries;
        $bytes = $this->limits->maxBytes;
        $roster = RosterRecords::decode($cursor->section('roster'), $sources, $entries, $bytes);
        $install = InstallRecords::decode($cursor->section('install'), $entries, $bytes);
        [$project, $paths] = $install->metadata['project'][0];
        if ([$scope[1], $scope[5]] !== [array_column($roster['roots'], 0), $roster['selection']['policy']]
            || $scope[1] !== $paths || !str_starts_with($project, '/') || hash('sha256', $project) !== $projectKey
        ) {
            throw new UnexpectedValueException('Snapshot scope contradicts the measured selection.');
        }
        $closed = new ClosedInstall($install);
        $graph = GraphRecords::decode($cursor->section('graph'), $closed, $entries, $bytes);
        $records = $cursor->section('views');
        $views = $accepted === null
            ? $this->assignments->decode($records, $entries, $bytes)
            : $this->assignments->verifyCandidate($records, $accepted->assignments, $schedule, $entries, $bytes);
        $publication = $cursor->publication();
        if ([$publication->id, $publication->suffix(), $publication->scope, $publication->project, $publication->build]
            !== [$id, $suffix, $key, $projectKey, $this->build]
        ) {
            throw new UnexpectedValueException('Incompatible or misplaced snapshot.');
        }
        $loaded = new LoadedSnapshot($publication, $scope, $roster, $schedule, $install, $graph, $views);
        self::checkDeclarations($loaded);
        $views->verifyGraph($graph->facts(), $closed, $schedule, $entries, $bytes);
        if (!$closed->exhausted()) {
            throw new UnexpectedValueException('Unconsumed installation evidence.');
        }

        return $loaded;
    }

    /** @return list<SourceOutcome> */
    private function sources(RecordCursor $cursor): array
    {
        $count = $cursor->take('sources', 2)[1];
        if (!\is_int($count) || $count < 0 || $count > $this->limits->maxEntries) {
            throw new UnexpectedValueException('Invalid snapshot source count.');
        }
        $sources = [];
        for ($i = 0; $i < $count; ++$i) {
            $sources[] = SourceRecord::decode($cursor->tuple('source'));
        }

        return $sources;
    }

    /** @return array{bool, bool, list<string>|null} */
    private function schedule(RecordCursor $cursor): array
    {
        [, $prepared, $queried, $present] = $cursor->take('schedule', 4);
        if (!\is_bool($prepared) || !\is_bool($queried) || !\is_bool($present)) {
            throw new UnexpectedValueException('Invalid assignment schedule.');
        }
        return [$prepared, $queried, $present ? $this->questions($cursor) : null];
    }

    /** @return list<string> */
    private function questions(RecordCursor $cursor): array
    {
        $paths = [];
        while ($cursor->at('question')) {
            $path = $cursor->take('question', 2)[1];
            if (!\is_string($path) || $path === '' || \count($paths) >= $this->limits->maxEntries) {
                throw new UnexpectedValueException('Invalid assignment question.');
            }
            $paths[] = $path;
        }

        return $paths;
    }

    private static function checkDeclarations(LoadedSnapshot $loaded): void
    {
        $lines = $loaded->roster['declarationLines'];
        // Run checked these sites against successful parser inputs, including late inspection failures.
        foreach ($loaded->graph->input->declarations as $class) {
            $key = $class->declaration->toCanonical();
            if (!isset($lines[$key])) {
                throw new UnexpectedValueException('Snapshot declaration has no measured site.');
            }
            unset($lines[$key]);
        }
        if ($lines !== []) {
            throw new UnexpectedValueException('Snapshot contains sites without declarations.');
        }
    }
}
