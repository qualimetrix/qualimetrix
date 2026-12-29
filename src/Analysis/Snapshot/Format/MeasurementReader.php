<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Format;

use Closure;
use Generator;

use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallLimits;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\ImageSessionInterface;
use Qualimetrix\Analysis\Snapshot\Format\Measurement\Lookup\RankPopulation;
use Qualimetrix\Analysis\Snapshot\Format\Measurement\Lookup\RecordedMeasurements;
use Qualimetrix\Analysis\Snapshot\Format\Measurement\Lookup\SubjectDetails;
use Qualimetrix\Analysis\Snapshot\Format\Measurement\MeasurementCatalog;
use Qualimetrix\Analysis\Snapshot\Format\Measurement\MeasurementDigest;
use Qualimetrix\Analysis\Snapshot\Format\Measurement\MeasurementSummary;
use Qualimetrix\Analysis\Snapshot\Format\Measurement\MeasurementValue;
use UnexpectedValueException;

/** Verify the full population with either all numbers or the indexed slices required for one question. */
final readonly class MeasurementReader
{
    public function __construct(private ImageSessionInterface $session) {}

    /** @return array<string,mixed> */
    public function show(string $subject, int $limit, InstallLimits $limits): array
    {
        [$measurement, $records, $catalog, $digest] = $this->lookup($limits, $limit, null);
        $details = new SubjectDetails($subject, $limit, $this->session->checkpoint(...));
        $this->population($catalog, $digest, function ($id, $logical, $site) use ($catalog, $details, $measurement): void {
            if ($measurement['mode'] === 'full' && $details->select($id, $logical, $site)) {
                $this->bag($catalog, $details, $id);
                if ($logical !== null) {
                    $catalog->overlay();
                    $this->bag($catalog, $details, $logical);
                }
            }
        });
        $catalog->finishLookup(null);

        return compact('measurement') + ($measurement['mode'] === 'full' ? $details->result($records) : []);
    }

    private function bag(MeasurementCatalog $catalog, SubjectDetails $details, int $id): void
    {
        $last = 0;
        RecordCursor::consume($this->session->valuesForSubject($id), static function ($row) use ($catalog, $details, $id, &$last): void {
            $last = $details->number($catalog, $id, $last, MeasurementValue::decode($row));
        });
    }

    /** @return array<string,mixed> */
    public function rank(string $key, string $level, int $limit, InstallLimits $limits, ?LoadedSnapshot $loaded): array
    {
        [$measurement, $records, $catalog, $digest] = $this->lookup($limits, $limit, $loaded);
        if ($measurement['mode'] === 'none') {
            $this->population($catalog, $digest, null);
            $catalog->finishLookup(null);

            return compact('measurement');
        }
        [$definition, $storage, $paired] = $records->select($key, $level);
        $population = new RankPopulation($definition, $storage === 'logical' ? 'logical' : $level, $limit, $this->session->checkpoint(...));
        foreach ([$definition, $paired] as $id) {
            if ($id !== null) {
                RecordCursor::consume($this->session->valuesForDefinition($id), static function ($row) use ($population, $id): void {
                    $population->number($id, MeasurementValue::decode($row));
                });
            }
        }
        $this->population($catalog, $digest, static function ($id, $logical, $site) use ($population, $catalog): void {
            $population->subject($catalog, $id, $logical, $site);
        });
        $catalog->finishLookup($definition);

        return compact('measurement', 'storage') + ['rows' => $population->rows()];
    }

    /** @return array{array<string,mixed>,RecordedMeasurements,MeasurementCatalog,mixed} */
    private function lookup(InstallLimits $limits, int $limit, ?LoadedSnapshot $loaded): array
    {
        $roster = $loaded->roster ?? ObservationReplay::measuredRoster($this->session, $limits);
        $catalog = new MeasurementCatalog($this->session->checkpoint(...), $roster, null, $loaded?->graph->input->canonicalByFold);
        $records = new RecordedMeasurements($limit, $this->session->checkpoint(...));
        $header = $this->header(RecordCursor::tuples($this->session, 'measurement'), $roster, $catalog, $records);
        $this->definitions($catalog, $header[3], $records);
        $measurement = $records->describe($header[1], $header[2], \count($roster['excluded']), \count($roster['generatedExcludedFiles']));

        return [$measurement, $records, $catalog, $header[4]];
    }

    /**
     * @param iterable<list<mixed>> $rows
     * @param array<string,string> $names
     */
    public function verify(LoadedSnapshot $snapshot, iterable $rows, array $names): void
    {
        $catalog = new MeasurementCatalog($this->session->checkpoint(...), $snapshot->roster, $names);
        $header = $this->header($rows, $snapshot->roster, $catalog, null);
        $this->definitions($catalog, $header[3]);
        $this->subjects($catalog, $header[4], $header[5]);
        $catalog->finish();
    }

    /**
     * @param iterable<list<mixed>> $rows
     * @param array{selection:array<string,mixed>,scope:array<string,mixed>,measuredFiles:array<string,true>,...} $roster
     *
     * @return list<mixed>
     */
    private function header(iterable $rows, array $roster, MeasurementCatalog $catalog, ?RecordedMeasurements $records): array
    {
        $header = null;
        RecordCursor::consume($rows, static function ($row) use (&$header, $roster, $catalog, $records): void {
            if ($header === null) {
                $header = $row;

                return;
            }
            if (($row[0] ?? null) === 'scope') {
                MeasurementSummary::checkScope($row, $roster);
            }
            $catalog->summary($row);
            $records?->summary($row);
        });
        if ($header === null || \count($header) !== 6 || $header[0] !== 'measurements') {
            throw new UnexpectedValueException('Missing measurement header.');
        }
        MeasurementDigest::checkValues($header[5], $header[1] === 'full' && $roster['measuredFiles'] !== []);
        $catalog->mode($header[1], $header[2], $header[5][0]);

        return $header;
    }

    private function definitions(MeasurementCatalog $catalog, mixed $expected, ?RecordedMeasurements $records = null): void
    {
        $digest = new MeasurementDigest();
        $position = 0;
        RecordCursor::consume($this->session->measurements('definitions'), static function ($row) use (&$position, $digest, $catalog, $records): void {
            [$id, $level, $key, $payload] = $row;
            if ($id !== ++$position) {
                throw new UnexpectedValueException('Invalid definition order.');
            }
            $metadata = RecordLine::decode($payload);
            $digest->add([$id, $level, $key, $metadata]);
            $catalog->define($id, $level, $key, $metadata);
            $records?->define($id, $level, $key, $metadata);
        });
        if ($expected !== $digest->finish()) {
            throw new UnexpectedValueException('Inconsistent definition stream.');
        }
    }

    private function subjects(MeasurementCatalog $catalog, mixed $subjects, mixed $values): void
    {
        $numbers = new MeasurementDigest();
        $stream = $this->numbers();
        $this->population($catalog, $subjects, static function (int $id) use ($stream, $catalog, $numbers): void {
            $last = 0;
            while (($row = $stream->current()) !== null && $row[0] === $id) {
                if ($row[1] <= $last) {
                    throw new UnexpectedValueException('Invalid measurement order.');
                }
                $last = $row[1];
                $catalog->value($last, $row[2], $row[3]);
                $numbers->number($row);
                $stream->next();
            }
        });
        if ($stream->valid() || $values !== $numbers->finish()) {
            throw new UnexpectedValueException('Inconsistent measurement stream.');
        }
    }

    /** @param (Closure(int,?int,array{subject:string,kind:string,file:?string,line:?int}):void)|null $accept */
    private function population(MeasurementCatalog $catalog, mixed $expected, ?Closure $accept): void
    {
        $digest = new MeasurementDigest();
        $position = 0;
        RecordCursor::consume($this->session->measurements('subjects'), static function ($row) use (&$position, $digest, $catalog, $accept): void {
            [$id, $subject, $kind, $logical, $payload] = $row;
            if ($id !== ++$position) {
                throw new UnexpectedValueException('Invalid subject order.');
            }
            $metadata = RecordLine::decode($payload);
            $digest->add([$id, $subject, $kind, $logical, $metadata]);
            $catalog->subject($id, $subject, $kind, $logical, $metadata);
            if ($accept !== null) {
                $accept($id, $logical, [
                    'subject' => $subject, 'kind' => $kind,
                    'file' => $kind === 'logical' ? null : $metadata[3], 'line' => $kind === 'logical' ? null : $metadata[4],
                ]);
            }
        });
        if ($expected !== $digest->finish()) {
            throw new UnexpectedValueException('Inconsistent measurement stream.');
        }
    }

    /** @return Generator<int,array{int,int,int|float,int}> */
    private function numbers(): Generator
    {
        foreach ($this->session->measurements('values') as $row) {
            yield MeasurementValue::decode($row);
        }
    }
}
