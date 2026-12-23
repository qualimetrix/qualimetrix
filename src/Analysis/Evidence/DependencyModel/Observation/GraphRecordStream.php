<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Observation;

use Generator;
use UnexpectedValueException;

/** Consume a single pass, charging retained strings and slots before growing the input lists. */
final readonly class GraphRecordStream
{
    /** @var Generator<mixed, mixed> */
    private Generator $rows;
    private ReplayBudget $budget;

    /** @param iterable<mixed> $records */
    public function __construct(iterable $records, int $maxEntries, int $maxBytes)
    {
        $this->rows = (static function () use ($records): Generator {
            yield from $records;
        })();
        $this->budget = new ReplayBudget($maxEntries, $maxBytes);
    }

    public function take(string $tag, int $width, int $slots = 1): GraphRecord
    {
        $row = $this->rows->current();
        if (!\is_array($row) || \count($row) !== $width || !array_is_list($row) || $row[0] !== $tag
            || !$this->budget->reserve($slots, 0)
        ) {
            throw new UnexpectedValueException('Invalid or over-budget graph record.');
        }
        // Copy by value before advancing: the producer can reuse referenced fields.
        $fields = [$tag];
        for ($i = 1; $i < $width; ++$i) {
            $value = $row[$i];
            if (\is_string($value) && !$this->budget->reserve(0, \strlen($value))) {
                throw new UnexpectedValueException('Graph byte limit exceeded.');
            }
            $fields[] = $value;
        }
        $this->rows->next();

        return new GraphRecord($fields);
    }

    /** @return array{array<string, string>, array<string, string>} */
    public function nodes(int $count): array
    {
        $canonical = $statuses = [];
        for ($i = 0; $i < $count; ++$i) {
            $row = $this->take('node', 4, 3);
            $fold = $row->text(1);
            if (isset($canonical[$fold]) || (string) (int) $fold === $fold) {
                throw new UnexpectedValueException('Invalid or repeated graph node.');
            }
            $canonical[$fold] = $row->text(2);
            $statuses[$fold] = $row->text(3);
        }

        return [$canonical, $statuses];
    }

    /** @return list<array{string, ?string}> */
    public function lookups(int $count): array
    {
        $lookups = [];
        for ($i = 0; $i < $count; ++$i) {
            $row = $this->take('lookup', 3, 4);
            $lookups[] = [$row->text(1), $row->fields[2] === null ? null : $row->text(2)];
        }

        return $lookups;
    }

    public function finish(): void
    {
        if ($this->rows->valid()) {
            throw new UnexpectedValueException('Trailing graph records.');
        }
    }
}
