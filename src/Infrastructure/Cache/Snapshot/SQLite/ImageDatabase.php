<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\SQLite;

use SQLite3;
use Traversable;

final class ImageDatabase
{
    private bool $closed = false;
    private bool $incomplete = false;
    private readonly int $ceiling;

    private function __construct(
        private readonly SQLite3 $db,
        private ?DatabaseRecords $writer = null,
    ) {
        $limit = ini_parse_quantity((string) \ini_get('memory_limit'));
        $start = memory_get_usage(true);
        $available = $limit > 0 ? $limit - $start : \PHP_INT_MAX;
        $this->ceiling = $start + min(536_870_912, $available - max(8_388_608, intdiv($available, 4)));
        $this->checkMemory();
    }

    public static function create(string $path): self
    {
        $db = DatabaseSchema::create($path);

        return new self($db, DatabaseRecords::prepare($db));
    }

    public static function open(string $path): self
    {
        return new self(DatabaseSchema::open($path));
    }

    /** @param iterable<string> $records */
    public function append(string $section, iterable $records): void
    {
        $writer = $this->writer();
        $this->incomplete = true;
        $writer->append($section, $records);
        $this->incomplete = false;
    }

    public function seal(): void
    {
        $this->writer();
        $this->incomplete = true;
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

    private function assertReadable(): void
    {
        if ($this->closed || $this->writer !== null) {
            throw new DatabaseFailure('Snapshot image is not readable.');
        }
        $this->checkMemory();
    }

    private function checkMemory(): void
    {
        if (memory_get_usage(true) >= $this->ceiling) {
            throw new DatabaseFailure('Insufficient memory for the snapshot image.');
        }
    }
}
