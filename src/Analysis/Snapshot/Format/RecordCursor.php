<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Format;

use Generator;
use UnexpectedValueException;

/** Owner codecs borrow a contiguous section; no section is buffered or revisited. */
final readonly class RecordCursor
{
    /** @var Generator<int, list<mixed>, void, Publication> */
    private Generator $rows;

    /** @param iterable<string> $lines */
    public function __construct(iterable $lines)
    {
        $this->rows = Document::records($lines);
    }

    public function at(string $tag): bool
    {
        return ($this->rows->current()[0] ?? null) === $tag;
    }

    /** @return list<mixed> */
    public function take(string $tag, int $width): array
    {
        $row = $this->rows->current();
        if ($row === null || \count($row) !== $width || $row[0] !== $tag) {
            throw new UnexpectedValueException('Missing or malformed snapshot record.');
        }
        $this->rows->next();

        return $row;
    }

    /** @return list<mixed> */
    public function tuple(string $tag): array
    {
        $tuple = $this->take($tag, 2)[1];
        if (!\is_array($tuple) || !array_is_list($tuple)) {
            throw new UnexpectedValueException('Expected a snapshot tuple.');
        }

        return $tuple;
    }

    /** @return iterable<list<mixed>> */
    public function section(string $tag): iterable
    {
        if ($this->take('section', 2)[1] !== $tag) {
            throw new UnexpectedValueException('Unexpected snapshot section.');
        }
        while ($this->at($tag)) {
            yield $this->tuple($tag);
        }
    }

    public function publication(): Publication
    {
        if ($this->rows->valid()) {
            throw new UnexpectedValueException('Unexpected snapshot records after the last section.');
        }

        return $this->rows->getReturn();
    }
}
