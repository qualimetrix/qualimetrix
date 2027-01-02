<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\SQLite;

use Closure;
use Qualimetrix\Infrastructure\Cache\Snapshot\SQLite\Measurements\Relation;
use Qualimetrix\Infrastructure\Cache\Snapshot\SQLite\Measurements\Sequence;
use Qualimetrix\Infrastructure\Cache\Snapshot\SQLite\Measurements\ValueLookup;
use SQLite3;
use SQLite3Stmt;
use UnexpectedValueException;

final class DatabaseRecords
{
    private const array SECTIONS = [
        'sources', 'scope', 'schedule', 'roster', 'install', 'graph', 'views', 'summary', 'measurement',
        'outgoing', 'owners',
    ];

    // Disjoint rowid ranges give each section an ordered seek without
    // duplicating the key in a secondary index.
    private const int RANGE = 64_000_000;
    private const string VALID = "typeof(payload) = 'blob' AND length(payload) BETWEEN 1 AND 65536";

    /** @var array<string, int> */
    private array $counts = [];
    private ?Sequence $measurements = null;

    /** @var array<string, SQLite3Stmt> */
    private array $statements = [];

    public function __construct(private readonly SQLite3 $db) {}

    private function statement(?Relation $relation = null): SQLite3Stmt
    {
        $key = $relation->value ?? 'records';
        if (isset($this->statements[$key])) {
            return $this->statements[$key];
        }
        $insert = DatabaseFailure::checked(fn() => $this->db->prepare($relation?->insert() ?? 'INSERT INTO records VALUES (?, ?)'), isWriting: true);
        if ($insert === false) {
            throw new DatabaseFailure('Cannot prepare snapshot insert.');
        }

        return $this->statements[$key] = $insert;
    }

    /** @param iterable<string> $records */
    public function append(string $section, iterable $records, int $ceiling): void
    {
        $base = self::base($section);
        ImageBudget::check($ceiling);
        $insert = $this->statement();
        foreach ($records as $record) {
            ImageBudget::check($ceiling);
            $ordinal = ($this->counts[$section] ?? 0) + 1;
            if ($ordinal > self::RANGE || !\is_string($record) || $record === '' || \strlen($record) > 65_536) {
                throw new DatabaseFailure('Invalid snapshot record or section size.');
            }
            self::insert($insert, [$base + $ordinal, $record]);
            $this->counts[$section] = $ordinal;
            // Advancing the producer can allocate the next encoded record.
            ImageBudget::check($ceiling);
        }
        ImageBudget::check($ceiling);
    }

    /** @param iterable<mixed> $rows */
    public function appendMeasurements(Relation $relation, iterable $rows, int $ceiling): void
    {
        ImageBudget::check($ceiling);
        $insert = $this->statement($relation);
        $sequence = $this->measurements ??= new Sequence();
        foreach ($rows as $row) {
            ImageBudget::check($ceiling);
            $tuple = $sequence->accept($relation, $row) ?? throw new DatabaseFailure('Invalid snapshot measurement tuple.');
            self::insert($insert, $tuple);
            ImageBudget::check($ceiling);
        }
        ImageBudget::check($ceiling);
    }

    /** @return Closure(array<int,mixed>): (array{int,string,string,string}|array{int,string,string,?int,string}|array{int,int,int,int|float|null,?string,int}) */
    public static function measurementDecoder(Relation $relation): Closure
    {
        $sequence = new Sequence();

        return static fn(array $row): array => $sequence->accept($relation, $row)
            ?? throw new UnexpectedValueException('Invalid stored measurement tuple.');
    }

    /** @return Closure(array<int,mixed>): array{int,int,int,int|float|null,?string,int} */
    public static function valueDecoder(ValueLookup $lookup, int $id): Closure
    {
        if ($id < 1) {
            throw new DatabaseFailure('Invalid snapshot measurement ID.');
        }
        $sequence = new Sequence();

        return static fn(array $row): array => $sequence->value($row, $lookup, $id)
            ?? throw new UnexpectedValueException('Invalid stored measurement tuple.');
    }

    /** @return Closure(array<int,mixed>): array{int,string,string,?int,string} */
    public static function subjectDecoder(int|string|null $key): Closure
    {
        $sequence = new Sequence();
        $found = false;

        return static function (array $row) use ($sequence, $key, &$found): array {
            $subject = $sequence->subject($row) ?? throw new UnexpectedValueException('Invalid snapshot subject.');
            $valid = match (true) {
                \is_string($key) => !$found && $subject[1] === $key,
                \is_int($key) => !$found && $subject[0] === $key,
                default => \in_array($subject[2], ['class', 'logical'], true),
            };
            if (!$valid) {
                throw new UnexpectedValueException('Invalid snapshot subject lookup.');
            }
            $found = true;

            return $subject;
        };
    }

    public static function prepare(SQLite3 $db, string $sql): SQLite3Stmt
    {
        $statement = DatabaseFailure::checked(static fn() => $db->prepare($sql));
        if ($statement === false) {
            throw new DatabaseFailure('Cannot prepare snapshot read.');
        }

        return $statement;
    }

    /** @param list<int|float|string|null> $tuple */
    private static function insert(SQLite3Stmt $insert, array $tuple): void
    {
        DatabaseFailure::checked(static function () use ($insert, $tuple): bool {
            if (!$insert->reset()) {
                return false;
            }
            foreach ($tuple as $index => $value) {
                $type = match (true) {
                    \is_int($value) => \SQLITE3_INTEGER,
                    \is_float($value) => \SQLITE3_FLOAT,
                    \is_string($value) => \SQLITE3_BLOB,
                    default => \SQLITE3_NULL,
                };
                if (!$insert->bindValue($index + 1, $value, $type)) {
                    return false;
                }
            }
            $result = $insert->execute();
            if ($result === false) {
                return false;
            }

            return $result->finalize();
        }, isWriting: true);
    }

    public static function base(string $section): int
    {
        $index = array_search($section, self::SECTIONS, true);
        if ($index === false) {
            throw new DatabaseFailure('Unknown snapshot section.');
        }

        return $index * self::RANGE;
    }

    public static function select(SQLite3 $db, int $base, int $first = 1, ?int $count = null): SQLite3Stmt
    {
        $count ??= self::RANGE;
        if ($first < 1 || $count < 1 || $first - 1 > self::RANGE - $count) {
            throw new UnexpectedValueException('Invalid snapshot section range.');
        }
        // CASE prevents oversized values crossing the PHP boundary, including
        // when a caller reads only one section without full verification.
        $statement = self::prepare(
            $db,
            'SELECT id, CASE WHEN ' . self::VALID . ' THEN payload END FROM records WHERE id BETWEEN ? AND ? ORDER BY id',
        );
        DatabaseFailure::checked(static fn() => $statement->bindValue(1, $base + $first, \SQLITE3_INTEGER)
            && $statement->bindValue(2, $base + $first - 1 + $count, \SQLITE3_INTEGER));

        return $statement;
    }

    public static function verify(SQLite3 $db): void
    {
        $last = \count(self::SECTIONS) * self::RANGE;
        $outside = DatabaseFailure::checked(static fn() => $db->querySingle('SELECT 1 FROM records WHERE id < 1 OR id > ' . $last . ' LIMIT 1'));
        if ($outside !== null) {
            throw new UnexpectedValueException('Unknown snapshot record range.');
        }
        foreach (self::SECTIONS as $section) {
            DatabaseFailure::checked(static fn() => self::validRange($db, self::base($section)));
        }
        if (DatabaseFailure::checked(static fn() => $db->querySingle('PRAGMA integrity_check(1)')) !== 'ok') {
            throw new UnexpectedValueException('Damaged snapshot SQLite image.');
        }
        if (DatabaseFailure::checked(static fn() => $db->querySingle('PRAGMA foreign_key_check')) !== null) {
            throw new UnexpectedValueException('Invalid snapshot foreign key.');
        }
    }

    private static function validRange(SQLite3 $db, int $base): bool
    {
        $sql = 'SELECT count(*) = coalesce(max(id), :base) - :base AND coalesce(min(CASE WHEN '
            . self::VALID . ' THEN 1 ELSE 0 END), 1) FROM records WHERE id > :base AND id <= :last';
        $query = $db->prepare($sql);
        if ($query === false || !$query->bindValue(':base', $base, \SQLITE3_INTEGER)
            || !$query->bindValue(':last', $base + self::RANGE, \SQLITE3_INTEGER)) {
            return false;
        }
        $result = $query->execute();

        if ($result === false) {
            return false;
        }
        $range = $result->fetchArray(\SQLITE3_NUM);
        if ($range === [0]) {
            throw new UnexpectedValueException('Invalid snapshot record range.');
        }

        return $range === [1];
    }
}
