<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Format\Measurement;

use Closure;
use Generator;
use Qualimetrix\Analysis\Snapshot\Format\Measurement\Lookup\RankPopulation;
use Qualimetrix\Analysis\Snapshot\Format\Measurement\Lookup\RecordedMeasurements;
use Qualimetrix\Analysis\Snapshot\Format\Measurement\Lookup\SubjectDetails;
use Qualimetrix\Analysis\Snapshot\Format\Measurement\Lookup\SubjectProjectionInterface;
use UnexpectedValueException;

/**
 * Join measured subjects to all numbers or the indexed slices required for one question.
 *
 * @phpstan-import-type Stored from MeasurementValue
 *
 * @phpstan-type Subject array{int,string,string,?int,list<mixed>}
 * @phpstan-type Roster array{selection:array<string,mixed>,scope:array<string,mixed>,measuredFiles:array<string,true>,declarationLines:array<string,int>,excluded:list<string>,generatedExcludedFiles:list<string>,...}
 */
final readonly class MeasurementStream
{
    /**
     * @param Roster $roster
     * @param array<string,string>|null $canonicalByFold
     * @param Closure(int):void $checkpoint
     * @param Closure(Closure(list<mixed>):void):void $summary
     * @param Closure(Closure(array{int,string,string,list<mixed>}):void):void $definitions
     * @param Closure(Closure(array{int,string,string,?int,list<mixed>}):void):void $subjects
     */
    public function __construct(
        private array $roster,
        private ?array $canonicalByFold,
        private Closure $checkpoint,
        private Closure $summary,
        private Closure $definitions,
        private Closure $subjects,
    ) {}

    /**
     * @param Closure(int,Closure(Stored):void):void $bag
     * @param Closure(Closure(Subject):void):void $declaration
     *
     * @return array<string,mixed>
     */
    public function show(string $subject, int $limit, Closure $bag, Closure $declaration): array
    {
        [$measurement, $records, $catalog, $digest] = $this->lookup($limit);
        $details = new SubjectDetails($subject, $limit, $this->checkpoint, function ($details, $id, $logical) use ($catalog, $bag): void {
            $this->bag($bag, $catalog, $details, $id);
            if ($logical !== null) {
                $catalog->overlay();
                $this->bag($bag, $catalog, $details, $logical);
            }
        });
        if ($measurement['mode'] === 'full' && str_starts_with($subject, 'declaration:class:')
            && self::classes($catalog, $digest, $details, $declaration)) {
            $catalog->finishClassLookup(null);

            return compact('measurement') + $details->result($records, \count($this->roster['declarationLines']));
        }
        $this->project($catalog, $digest, $measurement['mode'] === 'full' ? $details : null);

        return compact('measurement') + ($measurement['mode'] === 'full' ? $details->result($records) : []);
    }

    /** @param Closure(int,Closure(Stored):void):void $bag */
    private function bag(Closure $bag, MeasurementCatalog $catalog, SubjectDetails $details, int $id): void
    {
        $last = 0;
        $bag($id, static function ($row) use ($catalog, $details, $id, &$last): void {
            $last = $details->number($catalog->value(...), $id, $last, MeasurementValue::decode($row));
        });
    }

    /**
     * @param Closure(int,Closure(Stored):void):void $column
     * @param Closure(Closure(Subject):void):void $classes
     *
     * @return array<string,mixed>
     */
    public function rank(string $key, string $level, int $limit, Closure $column, Closure $classes): array
    {
        [$measurement, $records, $catalog, $digest] = $this->lookup($limit);
        if ($measurement['mode'] === 'none') {
            $this->project($catalog, $digest, null);

            return compact('measurement');
        }
        [$definition, $storage, $paired] = $records->select($key, $level);
        $population = new RankPopulation($definition, $storage === 'logical' ? 'logical' : $level, $limit, $this->checkpoint, $catalog->value(...));
        foreach ([$definition, $paired] as $id) {
            if ($id !== null) {
                $column($id, static function ($row) use ($population, $id): void {
                    $population->number($id, MeasurementValue::decode($row));
                });
            }
        }
        if ($level === 'class') {
            self::classes($catalog, $digest, $population, $classes);
            $catalog->finishClassLookup($definition);
        } else {
            $this->project($catalog, $digest, $population, $definition);
        }

        return compact('measurement', 'storage') + ['rows' => $population->rows()];
    }

    /** @param Closure(Closure(Subject):void):void $read */
    private static function classes(MeasurementCatalog $catalog, mixed $digest, SubjectProjectionInterface $projection, Closure $read): bool
    {
        $bound = MeasurementDigest::subjectBound($digest);
        $last = 0;
        $accept = $projection->subject(...);

        $read(static function ($row) use ($catalog, $accept, $bound, &$last): void {
            [$id, , $kind] = $row;
            if ($id <= $last || $id > $bound || !\in_array($kind, ['class', 'logical'], true)) {
                throw new UnexpectedValueException('Invalid indexed class subject.');
            }
            $last = $id;
            self::subject($catalog, $row, $accept);
        });

        return $last !== 0;
    }

    private function project(MeasurementCatalog $catalog, mixed $digest, ?SubjectProjectionInterface $projection, ?int $definition = null): void
    {
        $this->population($catalog, $digest, $projection === null ? null : $projection->subject(...));
        $catalog->finishLookup($definition);
    }

    /** @return array{array<string,mixed>,RecordedMeasurements,MeasurementCatalog,mixed} */
    private function lookup(int $limit): array
    {
        $roster = $this->roster;
        $catalog = new MeasurementCatalog($this->checkpoint, $roster, null, $this->canonicalByFold);
        $records = new RecordedMeasurements($limit, $this->checkpoint);
        $header = $this->header($catalog, $records);
        $this->definitions($catalog, $header[3], $records);
        $measurement = $records->describe($header[1], $header[2], \count($roster['excluded']), \count($roster['generatedExcludedFiles']));

        return [$measurement, $records, $catalog, $header[4]];
    }

    /**
     * @param array<string,string> $names
     * @param iterable<Stored> $values
     */
    public function verify(array $names, iterable $values): void
    {
        $catalog = new MeasurementCatalog($this->checkpoint, $this->roster, $names);
        $header = $this->header($catalog, null);
        $this->definitions($catalog, $header[3]);
        $this->subjects($catalog, $header[4], $header[5], $values);
        $catalog->finish();
    }

    /** @return list<mixed> */
    private function header(MeasurementCatalog $catalog, ?RecordedMeasurements $records): array
    {
        $roster = $this->roster;
        $header = null;
        ($this->summary)(static function ($row) use (&$header, $roster, $catalog, $records): void {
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
        ($this->definitions)(static function ($row) use (&$position, $digest, $catalog, $records): void {
            [$id, $level, $key, $metadata] = $row;
            if ($id !== ++$position) {
                throw new UnexpectedValueException('Invalid definition order.');
            }
            $digest->add([$id, $level, $key, $metadata]);
            $catalog->define($id, $level, $key, $metadata);
            $records?->define($id, $level, $key, $metadata);
        });
        if ($expected !== $digest->finish()) {
            throw new UnexpectedValueException('Inconsistent definition stream.');
        }
    }

    /** @param iterable<Stored> $rows */
    private function subjects(MeasurementCatalog $catalog, mixed $subjects, mixed $values, iterable $rows): void
    {
        $numbers = new MeasurementDigest();
        $stream = $this->numbers($rows);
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
        ($this->subjects)(static function ($row) use (&$position, $digest, $catalog, $accept): void {
            if ($row[0] !== ++$position) {
                throw new UnexpectedValueException('Invalid subject order.');
            }
            $digest->add($row);
            self::subject($catalog, $row, $accept);
        });
        if ($expected !== $digest->finish()) {
            throw new UnexpectedValueException('Inconsistent measurement stream.');
        }
    }

    /**
     * @param Subject $row
     * @param (Closure(int,?int,array{subject:string,kind:string,file:?string,line:?int}):void)|null $accept
     */
    private static function subject(MeasurementCatalog $catalog, array $row, ?Closure $accept): void
    {
        [$id, $subject, $kind, $logical, $metadata] = $row;
        $catalog->subject($id, $subject, $kind, $logical, $metadata);
        if ($accept !== null) {
            $accept($id, $logical, [
                'subject' => $subject, 'kind' => $kind,
                'file' => $kind === 'logical' ? null : $metadata[3], 'line' => $kind === 'logical' ? null : $metadata[4],
            ]);
        }
    }

    /**
     * @param iterable<Stored> $rows
     *
     * @return Generator<int,array{int,int,int|float,int}>
     */
    private function numbers(iterable $rows): Generator
    {
        foreach ($rows as $row) {
            yield MeasurementValue::decode($row);
        }
    }
}
