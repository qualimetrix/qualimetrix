<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Format\Installation;

use Generator;
use UnexpectedValueException;

/** Charge one entry per tuple and raw field bytes before retaining evidence. */
final class InstallRecordStream
{
    /** @var Generator<mixed, mixed> */
    private readonly Generator $rows;

    /** @param iterable<mixed> $records */
    public function __construct(iterable $records, private int $entries, private int $bytes)
    {
        if ($bytes < 0) {
            throw new UnexpectedValueException('Invalid installation byte limit.');
        }
        $this->rows = (static function () use ($records): Generator {
            yield from $records;
        })();
    }

    /**
     * @phpstan-assert-if-true list<mixed> $values
     */
    public static function isList(mixed $values): bool
    {
        return \is_array($values) && array_is_list($values);
    }

    /** @return list<mixed> */
    public function take(string $tag, int $width): array
    {
        $row = $this->rows->current();
        if ($this->entries < 1 || !self::isList($row) || \count($row) !== $width || $row[0] !== $tag) {
            throw new UnexpectedValueException('Invalid or over-budget installation record.');
        }
        --$this->entries;
        $this->charge($row);
        $this->rows->next();

        return $row;
    }

    /** @param list<mixed> $row */
    private function charge(array $row): void
    {
        foreach ($row as $index => $field) {
            if ($index !== 0 && \is_string($field)) {
                $this->bytes -= \strlen($field);
                if ($this->bytes < 0) {
                    throw new UnexpectedValueException('Installation byte limit exceeded.');
                }
            }
        }
    }

    public function size(mixed $count): int
    {
        if (!\is_int($count) || $count < 0 || $count > $this->entries) {
            throw new UnexpectedValueException('Invalid installation count.');
        }

        return $count;
    }

    /** @return list<string> */
    public function strings(string $tag, mixed $count): array
    {
        $values = [];
        for ($i = $this->size($count); $i > 0; --$i) {
            [, $value] = $this->take($tag, 2);
            if (!\is_string($value) || $value === '') {
                throw new UnexpectedValueException('Invalid installation name.');
            }
            $values[] = $value;
        }

        return $values;
    }

    public function finish(): void
    {
        if ($this->rows->valid()) {
            throw new UnexpectedValueException('Trailing installation records.');
        }
    }
}
