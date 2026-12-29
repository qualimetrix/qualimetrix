<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Format;

use Generator;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\ImageSessionInterface;
use Qualimetrix\Analysis\Snapshot\Format\Measurement\MeasurementCatalog;
use Qualimetrix\Analysis\Snapshot\Format\Measurement\MeasurementDigest;
use Qualimetrix\Analysis\Snapshot\Format\Measurement\MeasurementSummary;
use Qualimetrix\Analysis\Snapshot\Format\Measurement\MeasurementValue;
use UnexpectedValueException;

/** Join the ordered value stream to one subject at a time, including subjects with no values. */
final readonly class MeasurementReader
{
    public function __construct(private ImageSessionInterface $session) {}

    /**
     * @param iterable<list<mixed>> $rows
     * @param list<ClassLikeDeclaration> $declarations
     */
    public function verify(LoadedSnapshot $snapshot, iterable $rows, array $declarations): void
    {
        // Reuse DependencyModel's verified endpoints, including mixed spelling.
        $this->session->checkpoint(96 * \count($declarations));
        $names = [];
        foreach ($declarations as $class) {
            $this->session->checkpoint(0);
            $names[$class->declaration->toCanonical()] = $class->logical->symbolPath->toString();
        }
        $catalog = new MeasurementCatalog($this->session->checkpoint(...), $snapshot->roster, $names);
        $header = null;
        foreach ($rows as $row) {
            if ($header === null) {
                $header = $row;
                continue;
            }
            if (($row[0] ?? null) === 'scope') {
                MeasurementSummary::checkScope($row, $snapshot->roster);
            }
            $catalog->summary($row);
        }
        if ($header === null || \count($header) !== 6 || $header[0] !== 'measurements') {
            throw new UnexpectedValueException('Missing measurement header.');
        }
        $catalog->mode($header[1], $header[2]);
        $this->definitions($catalog, $header[3]);
        $this->subjects($catalog, $header[4], $header[5]);
        $catalog->finish();
    }

    private function definitions(MeasurementCatalog $catalog, mixed $expected): void
    {
        $digest = new MeasurementDigest();
        $position = 0;
        foreach ($this->session->measurements('definitions') as [$id, $level, $key, $payload]) {
            if ($id !== ++$position) {
                throw new UnexpectedValueException('Invalid definition order.');
            }
            $metadata = RecordLine::decode($payload);
            $digest->add([$id, $level, $key, $metadata]);
            $catalog->define($id, $level, $key, $metadata);
        }
        if ($expected !== $digest->finish()) {
            throw new UnexpectedValueException('Inconsistent definition stream.');
        }
    }

    private function subjects(MeasurementCatalog $catalog, mixed $subjects, mixed $values): void
    {
        $digest = new MeasurementDigest();
        $numbers = new MeasurementDigest();
        $stream = $this->numbers();
        $position = 0;
        foreach ($this->session->measurements('subjects') as [$id, $canonical, $kind, $logical, $payload]) {
            if ($id !== ++$position) {
                throw new UnexpectedValueException('Invalid subject order.');
            }
            $metadata = RecordLine::decode($payload);
            $digest->add([$id, $canonical, $kind, $logical, $metadata]);
            $catalog->subject($id, $canonical, $kind, $logical, $metadata);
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
        }
        if ($stream->valid() || $subjects !== $digest->finish() || $values !== $numbers->finish()) {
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
