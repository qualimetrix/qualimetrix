<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Format;

use Closure;
use Qualimetrix\Analysis\Run\Contract\Observation\Measurement\MeasurementRecords;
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
        $counts = [];
        foreach (['definitions' => $records->definitions(), 'subjects' => $records->subjects()] as $relation => $rows) {
            $digest = new MeasurementDigest();
            $this->image->appendMeasurements($relation, $this->metadata($rows, $digest));
            $counts[] = $digest->finish();
        }
        $digest = new MeasurementDigest();
        $this->image->appendMeasurements('values', $this->values($records, $digest));
        return $this->summary($records, ['measurements', $records->mode()->value, $records->reason(), ...$counts, $digest->finish()]);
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
     * @return iterable<array{int,string,string,string}|array{int,string,string,?int,string}>
     */
    private function metadata(iterable $rows, MeasurementDigest $digest): iterable
    {
        foreach ($rows as $row) {
            ($this->cancel)();
            $digest->add($row);
            yield \count($row) === 4
                ? [$row[0], $row[1], $row[2], RecordLine::encode($row[3])]
                : [$row[0], $row[1], $row[2], $row[3], RecordLine::encode($row[4])];
        }
    }

    /** @return iterable<array{int,int,int,int|float|null,?string,int}> */
    private function values(MeasurementRecords $records, MeasurementDigest $digest): iterable
    {
        $position = 0;
        foreach ($records->values() as $row) {
            if (($position++ & 255) === 0) {
                ($this->cancel)();
            }
            $digest->number($row);
            yield MeasurementValue::encode($row);
        }
    }
}
