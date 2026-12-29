<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Format;

use Closure;

use Exception;
use Generator;
use Qualimetrix\Analysis\Run\Contract\Observation\Measurement\MeasurementRecords;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\ImageWriteFailure;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\PendingImageInterface;
use Qualimetrix\Analysis\Snapshot\Format\Measurement\MeasurementDigest;
use Qualimetrix\Analysis\Snapshot\Format\Measurement\MeasurementValue;

final readonly class MeasurementWriter
{
    /** @param Closure(): void $cancel */
    public function __construct(private PendingImageInterface $image, private Closure $cancel) {}

    /** @return iterable<list<mixed>> */
    public function write(MeasurementRecords $records): iterable
    {
        $definitions = $this->append('definitions', $this->metadata($records->definitions()));
        $subjects = $this->append('subjects', $this->metadata($records->subjects()));
        $values = $this->append('values', $this->values($records));

        return $this->summary($records, ['measurements', $records->mode()->value, $records->reason(), $definitions, $subjects, $values]);
    }

    /**
     * @param 'definitions'|'subjects'|'values' $relation
     * @param Generator<int,array{int,string,string,string}|array{int,string,string,?int,string}|array{int,int,int,int|float|null,?string,int},void,array{int,string}> $rows
     *
     * @return array{int,string}
     */
    private function append(string $relation, Generator $rows): array
    {
        $this->image->appendMeasurements($relation, $rows);
        try {
            // A storage adapter that stopped at a prefix cannot supply the producer's return value.
            return $rows->getReturn();
        } catch (Exception $failure) {
            throw new ImageWriteFailure('Incomplete measurement transfer.', previous: $failure);
        }
    }

    /**
     * @param list<mixed> $header
     *
     * @return iterable<list<mixed>>
     */
    private function summary(MeasurementRecords $records, array $header): iterable
    {
        yield $header;
        yield from $records->summary();
    }

    /**
     * @param iterable<array{int,string,string,list<mixed>}|array{int,string,string,?int,list<mixed>}> $rows
     *
     * @return Generator<int,array{int,string,string,string}|array{int,string,string,?int,string},void,array{int,string}>
     */
    private function metadata(iterable $rows): Generator
    {
        $digest = new MeasurementDigest();
        foreach ($rows as $row) {
            ($this->cancel)();
            $digest->add($row);
            yield \count($row) === 4
                ? [$row[0], $row[1], $row[2], RecordLine::encode($row[3])]
                : [$row[0], $row[1], $row[2], $row[3], RecordLine::encode($row[4])];
        }

        return $digest->finish();
    }

    /** @return Generator<int,array{int,int,int,int|float|null,?string,int},void,array{int,string}> */
    private function values(MeasurementRecords $records): Generator
    {
        $digest = new MeasurementDigest();
        $position = 0;
        foreach ($records->values() as $row) {
            if (($position++ & 255) === 0) {
                ($this->cancel)();
            }
            $digest->number($row);
            yield MeasurementValue::encode($row);
        }

        return $digest->finish();
    }
}
