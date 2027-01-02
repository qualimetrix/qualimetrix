<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\SQLite;

use Qualimetrix\Infrastructure\Cache\Snapshot\SQLite\Measurements\Relation;
use Qualimetrix\Infrastructure\Cache\Snapshot\SQLite\Measurements\Sequence;
use Qualimetrix\Infrastructure\Cache\Snapshot\SQLite\Measurements\ValueLookup;
use SQLite3;
use SQLite3Result;
use SQLite3Stmt;
use Traversable;
use UnexpectedValueException;

final class ImageDatabase
{
    private bool $closed = false;
    private bool $incomplete = false;
    private ?int $ceiling = null;
    private bool $afterAnalysis = false;

    private function __construct(
        private readonly SQLite3 $db,
        private ?DatabaseRecords $writer = null,
        ?int $readCeiling = null,
    ) {
        $ceiling = $readCeiling ?? ImageBudget::ceiling();
        ImageBudget::check($ceiling);
        if ($writer === null) {
            $this->ceiling = $ceiling;
        }
    }

    public static function create(string $path): self
    {
        return DatabaseSchema::create($path, static fn(SQLite3 $db): self => new self($db, new DatabaseRecords($db)));
    }

    public static function open(string $path, ?int $ceiling = null): self
    {
        return DatabaseSchema::open($path, static fn(SQLite3 $db): self => new self($db, readCeiling: $ceiling));
    }

    /** @param iterable<string> $records */
    public function append(string $section, iterable $records): void
    {
        $writer = $this->writer();
        $writer->append($section, $records, $this->beginBatch($section));
        $this->incomplete = false;
    }

    /** @param iterable<mixed> $rows */
    public function appendMeasurements(string $relation, iterable $rows): void
    {
        $writer = $this->writer();
        $ceiling = $this->beginBatch();
        $name = Relation::tryFrom($relation) ?? throw new DatabaseFailure('Unknown snapshot measurement relation.');
        $writer->appendMeasurements($name, $rows, $ceiling);
        $this->incomplete = false;
    }

    private function beginBatch(?string $section = null): int
    {
        $this->incomplete = true;
        // The measured result can grow between early source capture and
        // transfer. Charge later sections and commit to one fresh allowance.
        if (!$this->afterAnalysis && $section !== 'sources') {
            $this->afterAnalysis = true;
            $this->ceiling = ImageBudget::ceiling();
        }

        return $this->ceiling ??= ImageBudget::ceiling();
    }

    public function seal(): void
    {
        $this->writer();
        $this->incomplete = true;
        ImageBudget::check($this->ceiling ?? ImageBudget::ceiling());
        DatabaseFailure::checked(fn() => $this->db->exec('COMMIT'), isWriting: true);
        $this->close();
    }

    private function writer(): DatabaseRecords
    {
        if ($this->writer === null || $this->closed || $this->incomplete) {
            throw new DatabaseFailure('Snapshot image is not writable.');
        }

        return $this->writer;
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        // Closing the connection rolls back any uncommitted transaction.
        $isWriting = $this->writer !== null;
        $this->writer = null;
        DatabaseFailure::checked(fn() => $this->db->close(), $isWriting);
    }

    /** @return iterable<int, string> */
    public function records(string $section): iterable
    {
        $this->assertReadable();
        return new DatabaseSection(fn() => $this->cursor($section));
    }

    /** @return Traversable<int, string> */
    public function cursor(string $section, int $first = 1, ?int $count = null): Traversable
    {
        $this->assertReadable();
        $base = DatabaseRecords::base($section);
        $statement = DatabaseRecords::select($this->db, $base, $first, $count);
        $position = $base + $first - 1;
        foreach ($this->rows($statement) as $row) {
            if ($row[0] !== ++$position || !\is_string($row[1])) {
                throw new UnexpectedValueException('Invalid snapshot record.');
            }
            yield $row[1];
        }
        if ($count !== null && $position !== $base + $first - 1 + $count) {
            throw new UnexpectedValueException('Incomplete snapshot section range.');
        }
    }

    /** @return Traversable<int,array<int,mixed>> */
    private function rows(SQLite3Stmt $statement, int|string|null $id = null): Traversable
    {
        try {
            if ($id !== null) {
                DatabaseFailure::checked(static fn() => $statement->bindValue(1, $id, \is_int($id) ? \SQLITE3_INTEGER : \SQLITE3_BLOB));
            }
            $result = DatabaseFailure::checked($statement->execute(...));
            if ($result === false) {
                throw new DatabaseFailure('Cannot read snapshot rows.');
            }
            try {
                yield from $this->fetch($result);
            } finally {
                if (!$this->closed) {
                    DatabaseFailure::checked($result->finalize(...));
                }
            }
        } finally {
            if (!$this->closed) {
                DatabaseFailure::checked($statement->close(...));
            }
        }
    }

    /** @return Traversable<int,array<int,mixed>> */
    private function fetch(SQLite3Result $result): Traversable
    {
        $fetch = DatabaseFailure::fetcher($result);
        while (true) {
            $this->assertReadable();
            $row = DatabaseFailure::checked($fetch);
            if ($row === null) {
                return;
            }
            yield $row;
        }
    }

    /** @return iterable<array{int,string,string,string}|array{int,string,string,?int,string}|array{int,int,int,int|float|null,?string,int}> */
    public function measurements(string $relation): iterable
    {
        $this->assertReadable();
        $name = Relation::tryFrom($relation) ?? throw new DatabaseFailure('Unknown snapshot measurement relation.');

        return new DatabaseSection(function () use ($name): Traversable {
            $decode = DatabaseRecords::measurementDecoder($name);
            foreach ($this->rows($this->prepare($name->select())) as $row) {
                yield $decode($row);
            }
        });
    }

    /** @return Traversable<int,array{int,int,int,int|float|null,?string,int}> */
    public function values(ValueLookup $lookup, int $id): Traversable
    {
        $decode = DatabaseRecords::valueDecoder($lookup, $id);
        foreach ($this->rows($this->prepare($lookup->select()), $id) as $row) {
            yield $decode($row);
        }
    }

    /** @return Traversable<int,array{int,string,string,?int,string}> */
    public function subjects(int|string|null $key): Traversable
    {
        $where = match (true) {
            \is_string($key) => 'canonical = ?',
            \is_int($key) => 'id = ?',
            default => "kind IN (CAST('class' AS BLOB), CAST('logical' AS BLOB))",
        };
        $statement = $this->prepare(Relation::subjectProjection() . ' WHERE ' . $where . ' ORDER BY id');
        $sequence = new Sequence();
        $found = false;
        foreach ($this->rows($statement, $key) as $row) {
            $subject = $sequence->subject($row, sparse: true);
            if ($subject === null || ($key !== null && ($found || $subject[\is_int($key) ? 0 : 1] !== $key))
                || ($key === null && !\in_array($subject[2], ['class', 'logical'], true))) {
                throw new UnexpectedValueException('Invalid snapshot subject lookup.');
            }
            $found = true;
            yield $subject;
        }
    }

    private function prepare(string $sql): SQLite3Stmt
    {
        $this->assertReadable();
        $statement = DatabaseFailure::checked(fn() => $this->db->prepare($sql));
        if ($statement === false) {
            throw new DatabaseFailure('Cannot read snapshot measurements.');
        }

        return $statement;
    }

    public function verify(): void
    {
        $this->assertReadable();
        DatabaseRecords::verify($this->db);
    }

    public function checkpoint(int $bytes): void
    {
        ImageBudget::check($this->ceiling ?? throw new DatabaseFailure('Missing snapshot read budget.'), $bytes);
    }

    private function assertReadable(): void
    {
        if ($this->closed || $this->writer !== null) {
            throw new DatabaseFailure('Snapshot image is not readable.');
        }
        $this->checkpoint(0);
    }
}
