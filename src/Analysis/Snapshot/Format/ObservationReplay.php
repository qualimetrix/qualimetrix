<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Format;

use Generator;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Observation\GraphObservation;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Observation\GraphRecords;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentRecordsInterface;
use Qualimetrix\Analysis\Run\Contract\Observation\RosterRecords;
use Qualimetrix\Analysis\Snapshot\Capture\ClosedInstall;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\AnalysisObservation;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallEvidence;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallLimits;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\ImageSessionInterface;
use Qualimetrix\Analysis\Snapshot\Format\Installation\InstallRecords;
use Qualimetrix\Analysis\Snapshot\Format\Owners\OwnerIndex;
use UnexpectedValueException;

/** @phpstan-import-type Projection from RosterRecords as Roster */
final readonly class ObservationReplay
{
    public function __construct(private InstallLimits $limits, private string $build, private AssignmentRecordsInterface $assignments) {}

    /**
     * Return verified declaration spellings and the two remaining lazy sections on the same image.
     *
     * @param array<string,string>|null $expected
     *
     * @return array{LoadedSnapshot,array<string,string>,iterable<list<mixed>>,iterable<list<mixed>>}
     */
    public function restore(
        ImageSessionInterface $session,
        string $projectKey,
        string $id,
        string $suffix,
        ?AnalysisObservation $accepted,
        ?array $expected,
    ): array {
        $cursor = new RecordCursor($session, $expected);
        [$scope, $roster, $schedule, $install, $closed, $graph] = $this->prefix($cursor, $projectKey);
        self::verifyProjection(
            GraphRecords::outgoingIndex($graph, $session->checkpoint(...)),
            RecordCursor::tuples($session, 'outgoing', $expected),
            'Outgoing index contradicts the graph.',
            'Incomplete outgoing index.',
        );
        $entries = $this->limits->maxEntries;
        $bytes = $this->limits->maxBytes;
        $checkpoint = $cursor->checkpoint;
        $records = $cursor->section('views');
        $owners = $accepted === null ? new OwnerIndex($checkpoint) : null;
        $views = $accepted === null
            ? $this->assignments->decode($records, $entries, $bytes, $checkpoint, $owners->observe(...))
            : $this->assignments->verifyCandidate($records, $accepted->assignments, $schedule, $entries, $bytes, $checkpoint);
        $publication = $cursor->publication();
        $projection = RecordCursor::tuples($session, 'owners', $expected);
        if ($owners !== null) {
            self::verifyProjection(
                $owners->rows($views),
                $projection,
                'Owner projection contradicts assignments.',
                'Incomplete owner projection.',
            );
            unset($owners);
        } else {
            // verifyCandidate proves the assignment stream that produced this transfer digest.
            if (!isset($expected['owners'])) {
                throw new UnexpectedValueException('Missing owner projection digest.');
            }
            iterator_count($projection);
        }
        if ([$publication->id, $publication->suffix(), $publication->scope, $publication->project, $publication->build]
            !== [$id, $suffix, ScopeRecord::key($scope), $projectKey, $this->build]
        ) {
            throw new UnexpectedValueException('Incompatible or misplaced snapshot.');
        }
        $loaded = new LoadedSnapshot($publication, $scope, $roster, $schedule, $install, $graph, $views);
        $cursor->checkMemory();
        self::checkDeclarations($loaded);
        $facts = $graph->facts($checkpoint);
        $views->verifyGraph($facts, $closed, $schedule, $entries, $bytes, $checkpoint);
        $declarations = $facts->getClassLikeDeclarations();
        unset($facts);
        $cursor->checkMemory();
        if (!$closed->exhausted()) {
            throw new UnexpectedValueException('Unconsumed installation evidence.');
        }
        // Keep DependencyModel's verified endpoint spelling, including mixed-case declarations.
        $cursor->checkMemory(96 * \count($declarations));
        $names = [];
        foreach ($declarations as $class) {
            $cursor->checkMemory();
            $names[$class->declaration->toCanonical()] = $class->logical->symbolPath->toString();
        }

        return [$loaded, $names, RecordCursor::tuples($session, 'summary', $expected), RecordCursor::tuples($session, 'measurement', $expected)];
    }

    /**
     * @param Generator<int,list<mixed>> $rows
     * @param iterable<list<mixed>> $stored
     */
    private static function verifyProjection(Generator $rows, iterable $stored, string $mismatch, string $incomplete): void
    {
        RecordCursor::consume($stored, static function (array $row) use ($rows, $mismatch): void {
            if ($rows->current() !== $row) {
                throw new UnexpectedValueException($mismatch);
            }
            $rows->next();
        });
        if ($rows->valid()) {
            throw new UnexpectedValueException($incomplete);
        }
    }

    /** @param list<string> $names */
    public function graph(ImageSessionInterface $session, Publication $publication, array $names): LoadedSnapshot
    {
        [$scope, $roster, $schedule, $install, , $graph] = $this->prefix(new RecordCursor($session), $publication->project);
        if ($publication->scope !== ScopeRecord::key($scope)) {
            throw new UnexpectedValueException('Snapshot scope contradicts its terminal.');
        }
        $checkpoint = $session->checkpoint(...);
        $views = new StoredViews($session, $names, fn() => $this->assignments->hydrate(
            static fn() => RecordCursor::tuples($session, 'views'),
            $graph->facts($checkpoint),
            $schedule,
            $this->limits->maxEntries,
            $this->limits->maxBytes,
            $checkpoint,
        ), static fn() => self::observedNames($graph, $session));
        $loaded = new LoadedSnapshot($publication, $scope, $roster, $schedule, $install, $graph, $views);
        self::checkDeclarations($loaded);

        return $loaded;
    }

    /** @return list<string> */
    private static function observedNames(GraphObservation $graph, ImageSessionInterface $session): array
    {
        // Ordinary classes already include declarations. Declaration-only relations
        // add endpoints such as built-in interfaces, but not a type-hint-only Closure.
        $facts = $graph->facts($session->checkpoint(...));
        $names = [];
        foreach ($facts->getOrdinaryClasses() as $class) {
            $session->checkpoint(80 * \count($names));
            $names[$class->toString()] = true;
        }
        foreach ($facts->getDeclarationDependencies() as $edge) {
            $session->checkpoint(80 * (\count($names) + 2));
            $names[$edge->sourceLogical()->toString()] = true;
            $names[$edge->targetLogical()->toString()] = true;
        }
        $session->checkpoint(32 * \count($names));

        return array_keys($names);
    }

    /**
     * @return array{list<mixed>,Roster,array{bool,bool,list<string>|null},InstallEvidence,ClosedInstall,GraphObservation}
     */
    private function prefix(RecordCursor $cursor, string $projectKey): array
    {
        $sources = $cursor->sources($this->limits->maxEntries);
        $cursor->enter('scope');
        $scope = ScopeRecord::read($cursor, $this->limits->maxEntries);
        $cursor->enter('schedule');
        $schedule = $this->schedule($cursor);
        $entries = $this->limits->maxEntries;
        $bytes = $this->limits->maxBytes;
        $roster = $cursor->roster($this->limits, $sources, $scope);
        $install = InstallRecords::decode($cursor->section('install'), $entries, $bytes);
        [$project, $paths] = $install->metadata['project'][0];
        if ($scope[1] !== $paths || !str_starts_with($project, '/') || hash('sha256', $project) !== $projectKey) {
            throw new UnexpectedValueException('Snapshot scope contradicts the measured selection.');
        }
        $closed = new ClosedInstall($install, $cursor->checkpoint);
        $graph = GraphRecords::decode($cursor->section('graph'), $closed, $entries, $bytes, $cursor->checkpoint);

        return [$scope, $roster, $schedule, $install, $closed, $graph];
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
        }
        // Graph decoding rejects repeated declaration keys, so membership and size prove equality.
        if (\count($lines) !== \count($loaded->graph->input->declarations)) {
            throw new UnexpectedValueException('Snapshot contains sites without declarations.');
        }
    }
}
