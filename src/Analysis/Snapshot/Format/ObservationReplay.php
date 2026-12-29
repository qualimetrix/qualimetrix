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
use Qualimetrix\Analysis\Snapshot\Format\Installation\InstallRecords;
use RuntimeException;
use UnexpectedValueException;

final readonly class ObservationReplay
{
    public function __construct(private InstallLimits $limits, private string $build, private AssignmentRecordsInterface $assignments) {}

    public function restore(RecordCursor $cursor, string $projectKey, string $id, string $suffix, ?AnalysisObservation $accepted): LoadedSnapshot
    {
        $cursor->enterHeader('sources');
        $sources = $this->sources($cursor);
        $cursor->enterHeader('scope');
        $scope = ScopeRecord::read($cursor, $this->limits->maxEntries);
        $key = ScopeRecord::key($scope);
        $cursor->enterHeader('schedule');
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
        if ($cursor->partitioned) {
            self::reserveReplay($loaded);
        }
        self::checkDeclarations($loaded);
        $views->verifyGraph($graph->facts(), $closed, $schedule, $entries, $bytes);
        if (!$closed->exhausted()) {
            throw new UnexpectedValueException('Unconsumed installation evidence.');
        }

        return $loaded;
    }

    private static function reserveReplay(LoadedSnapshot $loaded): void
    {
        $limit = ini_parse_quantity((string) \ini_get('memory_limit'));
        if ($limit <= 0) {
            return;
        }
        // The last cursor check precedes projection. Architecture checks variable-depth
        // prefixes and ancestor chains while rebuilding contexts.
        $input = $loaded->graph->input;
        $projection = 4_096 * \count($input->canonicalByFold) + 256 * \count($input->dependencies);
        if ($limit - memory_get_usage() < $projection + 8_388_608) {
            throw new RuntimeException('Insufficient memory to verify the snapshot graph. Check PHP memory_limit.');
        }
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
