<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Format;

use Closure;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallLimits;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\ImageSessionInterface;
use Qualimetrix\Analysis\Snapshot\Format\Measurement\MeasurementStream;
use Throwable;
use UnexpectedValueException;

/** @phpstan-import-type Roster from MeasurementStream */
final readonly class MeasurementReader
{
    public function __construct(private ImageSessionInterface $session) {}

    /** @return array<string,mixed> */
    public function show(string $subject, int $limit, InstallLimits $limits): array
    {
        $stream = $this->stream($this->measuredRoster($limits), RecordCursor::tuples($this->session, 'measurement'));

        return $stream->show($subject, $limit, function (int $id, Closure $accept): void {
            RecordCursor::consume($this->session->valuesForSubject($id), $accept);
        });
    }

    /** @return array<string,mixed> */
    public function rank(string $key, string $level, int $limit, InstallLimits $limits, ?LoadedSnapshot $loaded): array
    {
        $roster = $loaded->roster ?? $this->measuredRoster($limits);
        $stream = $this->stream($roster, RecordCursor::tuples($this->session, 'measurement'), $loaded?->graph->input->canonicalByFold);

        return $stream->rank($key, $level, $limit, function (int $id, Closure $accept): void {
            RecordCursor::consume($this->session->valuesForDefinition($id), $accept);
        });
    }

    /**
     * @param iterable<list<mixed>> $rows
     * @param array<string,string> $names
     */
    public function verify(LoadedSnapshot $snapshot, iterable $rows, array $names): void
    {
        $this->stream($snapshot->roster, $rows)->verify($names, $this->session->measurements('values'));
    }

    /**
     * @param Roster $roster
     * @param iterable<list<mixed>> $rows
     * @param array<string,string>|null $names
     */
    private function stream(array $roster, iterable $rows, ?array $names = null): MeasurementStream
    {
        return new MeasurementStream(
            $roster,
            $names,
            $this->session->checkpoint(...),
            static function (Closure $accept) use ($rows): void {
                RecordCursor::consume($rows, $accept);
            },
            function (Closure $accept): void {
                RecordCursor::definitions($this->session->measurements('definitions'), $accept);
            },
            function (Closure $accept): void {
                RecordCursor::subjects($this->session->measurements('subjects'), $accept);
            },
        );
    }

    /** @return Roster */
    private function measuredRoster(InstallLimits $limits): array
    {
        $session = $this->session;
        $cursor = new RecordCursor($session, isRosterOnly: true);
        try {
            $sources = $cursor->sources($limits->maxEntries);
            $cursor->enter('scope');
            $scope = ScopeRecord::read($cursor, $limits->maxEntries);
            $roster = $cursor->roster($limits, $sources, $scope);
            $publication = $cursor->publication();
            if ($publication->scope !== ScopeRecord::key($scope)) {
                throw new UnexpectedValueException('Snapshot scope contradicts its terminal.');
            }
        } catch (Throwable $failure) {
            $cursor->fail($failure);
        }
        $summary = SnapshotSummary::read($session, $publication, $limits);
        if ($summary['files'] !== \count($roster['analyzedFiles']) || $summary['declarations'] !== \count($roster['declarationLines'])
            || \count($summary['failures']) !== \count($roster['failures'])) {
            throw new UnexpectedValueException('Snapshot roster contradicts the summary.');
        }
        foreach ($roster['failures'] as $index => [$path, $code]) {
            if ($summary['failures'][$index] !== [$code, $path]) {
                throw new UnexpectedValueException('Snapshot failures contradict the summary.');
            }
        }

        return $roster;
    }
}
