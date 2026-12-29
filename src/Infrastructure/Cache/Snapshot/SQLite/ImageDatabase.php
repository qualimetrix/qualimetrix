<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\SQLite;

use SQLite3;
use Traversable;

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
        return DatabaseSchema::create($path, static fn(SQLite3 $db): self => new self($db, DatabaseRecords::prepare($db)));
    }

    public static function open(string $path, ?int $ceiling = null): self
    {
        return DatabaseSchema::open($path, static fn(SQLite3 $db): self => new self($db, readCeiling: $ceiling));
    }

    /** @param iterable<string> $records */
    public function append(string $section, iterable $records): void
    {
        $writer = $this->writer();
        $this->incomplete = true;
        // The measured result can grow between early source capture and
        // transfer. Charge later sections and commit to one fresh allowance.
        if (!$this->afterAnalysis && $section !== 'sources') {
            $this->afterAnalysis = true;
            $this->ceiling = ImageBudget::ceiling();
        }
        $writer->append($section, $records, $this->ceiling ??= ImageBudget::ceiling());
        $this->incomplete = false;
    }

    public function seal(): void
    {
        $this->writer();
        $this->incomplete = true;
        ImageBudget::check($this->ceiling ?? ImageBudget::ceiling());
        DatabaseFailure::checked(fn() => $this->db->exec('COMMIT'));
        $this->writer = null;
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
        $this->writer = null;
        DatabaseFailure::checked(fn() => $this->db->close());
    }

    /** @return iterable<int, string> */
    public function records(string $section): iterable
    {
        $this->assertReadable();
        $base = DatabaseRecords::base($section);

        return new DatabaseSection(fn() => $this->cursor($base));
    }

    /** @return Traversable<int, string> */
    private function cursor(int $base): Traversable
    {
        $this->assertReadable();
        $statement = DatabaseRecords::select($this->db, $base);
        $result = DatabaseFailure::checked($statement->execute(...));
        if ($result === false) {
            throw new DatabaseFailure('Cannot read snapshot section.');
        }
        $fetch = static function () use ($result): ?array {
            $row = $result->fetchArray(\SQLITE3_NUM);

            return $row === false ? null : $row;
        };
        while (true) {
            $this->assertReadable();
            $row = DatabaseFailure::checked($fetch);
            if ($row === null) {
                return;
            }
            if ($row[0] !== ++$base || !\is_string($row[1])) {
                throw new DatabaseFailure('Invalid snapshot record.');
            }
            yield $row[1];
        }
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
