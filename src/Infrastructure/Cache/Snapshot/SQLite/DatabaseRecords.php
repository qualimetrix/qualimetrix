<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\SQLite;

use SQLite3;
use SQLite3Stmt;

final class DatabaseRecords
{
    private const array SECTIONS = [
        'sources', 'scope', 'schedule', 'roster', 'install', 'graph', 'views', 'summary', 'measurement',
    ];

    // Disjoint rowid ranges give each section an ordered seek without
    // duplicating the key in a secondary index.
    private const int RANGE = 64_000_000;
    private const string VALID = "typeof(payload) = 'blob' AND length(payload) BETWEEN 1 AND 65536";

    /** @var array<string, int> */
    private array $counts = [];

    public function __construct(private readonly SQLite3Stmt $insert) {}

    public static function prepare(SQLite3 $db): self
    {
        $insert = DatabaseFailure::checked(static fn() => $db->prepare('INSERT INTO records VALUES (?, ?)'));
        if ($insert === false) {
            throw new DatabaseFailure('Cannot prepare snapshot insert.');
        }

        return new self($insert);
    }

    /** @param iterable<string> $records */
    public function append(string $section, iterable $records, int $ceiling): void
    {
        $base = self::base($section);
        ImageBudget::check($ceiling);
        foreach ($records as $record) {
            ImageBudget::check($ceiling);
            $ordinal = ($this->counts[$section] ?? 0) + 1;
            if ($ordinal > self::RANGE || !\is_string($record) || $record === '' || \strlen($record) > 65_536) {
                throw new DatabaseFailure('Invalid snapshot record or section size.');
            }
            $this->insert($base + $ordinal, $record);
            $this->counts[$section] = $ordinal;
            // Advancing the producer can allocate the next encoded record.
            ImageBudget::check($ceiling);
        }
        ImageBudget::check($ceiling);
    }

    private function insert(int $id, string $record): void
    {
        DatabaseFailure::checked(function () use ($id, $record): bool {
            if (!$this->insert->reset() || !$this->insert->bindValue(1, $id, \SQLITE3_INTEGER)
                || !$this->insert->bindValue(2, $record, \SQLITE3_BLOB)) {
                return false;
            }
            $result = $this->insert->execute();

            if ($result === false) {
                return false;
            }

            return $result->finalize();
        });
    }

    public static function base(string $section): int
    {
        $index = array_search($section, self::SECTIONS, true);
        if ($index === false) {
            throw new DatabaseFailure('Unknown snapshot section.');
        }

        return $index * self::RANGE;
    }

    public static function select(SQLite3 $db, int $base): SQLite3Stmt
    {
        // CASE prevents oversized values crossing the PHP boundary, including
        // when a caller reads only one section without full verification.
        $statement = DatabaseFailure::checked(static fn() => $db->prepare(
            'SELECT id, CASE WHEN ' . self::VALID . ' THEN payload END FROM records WHERE id BETWEEN ? AND ? ORDER BY id',
        ));
        if ($statement === false) {
            throw new DatabaseFailure('Cannot prepare snapshot read.');
        }
        DatabaseFailure::checked(static fn() => $statement->bindValue(1, $base + 1, \SQLITE3_INTEGER)
            && $statement->bindValue(2, $base + self::RANGE, \SQLITE3_INTEGER));

        return $statement;
    }

    public static function verify(SQLite3 $db): void
    {
        DatabaseFailure::checked(static function () use ($db): bool {
            $last = \count(self::SECTIONS) * self::RANGE;
            if ($db->querySingle('SELECT 1 FROM records WHERE id < 1 OR id > ' . $last . ' LIMIT 1') !== null) {
                return false;
            }
            foreach (self::SECTIONS as $section) {
                if (!self::validRange($db, self::base($section))) {
                    return false;
                }
            }

            return $db->querySingle('PRAGMA integrity_check(1)') === 'ok'
                && $db->querySingle('PRAGMA foreign_key_check') === null;
        });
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

        return $result !== false && $result->fetchArray(\SQLITE3_NUM) === [1];
    }
}
