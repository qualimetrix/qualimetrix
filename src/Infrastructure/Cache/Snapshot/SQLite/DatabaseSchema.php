<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\SQLite;

use Closure;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\ImageEnvelope;
use SQLite3;
use Throwable;
use UnexpectedValueException;

final class DatabaseSchema
{
    private const array SCHEMA = [
        ['table', 'records', 'records', 'CREATE TABLE records (id INTEGER PRIMARY KEY, payload BLOB NOT NULL)'],
        ['table', 'definitions', 'definitions', 'CREATE TABLE definitions (id INTEGER PRIMARY KEY, level BLOB NOT NULL, key BLOB NOT NULL, payload BLOB NOT NULL)'],
        ['index', 'metric_keys', 'definitions', 'CREATE UNIQUE INDEX metric_keys ON definitions(level, key)'],
        ['table', 'subjects', 'subjects', 'CREATE TABLE subjects (id INTEGER PRIMARY KEY, canonical BLOB NOT NULL, kind BLOB NOT NULL, logical_id INTEGER REFERENCES subjects(id), payload BLOB NOT NULL)'],
        ['index', 'identities', 'subjects', 'CREATE UNIQUE INDEX identities ON subjects(canonical)'],
        ['table', 'measurements', 'measurements', 'CREATE TABLE measurements (subject INTEGER REFERENCES subjects(id), definition INTEGER REFERENCES definitions(id), type INTEGER NOT NULL, number, bits BLOB, quality INTEGER NOT NULL, PRIMARY KEY(subject, definition)) WITHOUT ROWID'],
        ['index', 'ranking', 'measurements', 'CREATE INDEX ranking ON measurements(definition, number DESC, subject)'],
    ];

    // Reserve seventeen 4 KiB pages for the terminal and envelope.
    private const int MAX_PAGES = 131_055;

    /**
     * @template T
     *
     * @param Closure(SQLite3): T $accept
     *
     * @return T
     */
    private static function connect(string $path, int $flags, Closure $accept): mixed
    {
        $db = DatabaseFailure::checked(static fn() => new SQLite3($path, $flags), isWriting: $flags === \SQLITE3_OPEN_READWRITE);
        try {
            self::configure($db, $flags);
            if ($flags === \SQLITE3_OPEN_READONLY) {
                self::inspect($db);
            } else {
                self::initialize($db);
            }

            return $accept($db);
        } catch (Throwable $failure) {
            // A retained exception can keep the connection alive through its trace arguments.
            try {
                DatabaseFailure::checked($db->close(...));
            } catch (Throwable) {
                throw $failure;
            }
            throw $failure;
        }
    }

    private static function configure(SQLite3 $db, int $flags): void
    {
        DatabaseFailure::checked(static function () use ($db, $flags): bool {
            $db->enableExceptions(true);
            $db->exec('PRAGMA trusted_schema=OFF; PRAGMA temp_store=MEMORY; PRAGMA mmap_size=0; PRAGMA cache_size=-2048');
            $db->exec('PRAGMA foreign_keys=ON');
            $readOnly = $flags === \SQLITE3_OPEN_READONLY;
            if ($readOnly) {
                $db->exec('PRAGMA query_only=ON');
            }

            if ($db->querySingle('PRAGMA trusted_schema') !== 0) {
                throw new DatabaseFailure('Snapshot storage requires SQLite with trusted_schema disabled.');
            }

            return $db->querySingle('PRAGMA foreign_keys') === 1
                && $db->querySingle('PRAGMA query_only') === (int) $readOnly;
        }, isWriting: $flags === \SQLITE3_OPEN_READWRITE);
    }

    /**
     * @template T
     *
     * @param Closure(SQLite3): T $accept
     *
     * @return T
     */
    public static function create(string $path, Closure $accept): mixed
    {
        if (self::fileSize($path) !== 0) {
            throw new DatabaseFailure('Expected an empty snapshot image.');
        }
        return self::connect($path, \SQLITE3_OPEN_READWRITE, $accept);
    }

    private static function initialize(SQLite3 $db): void
    {
        DatabaseFailure::checked(static function () use ($db): bool {
            $db->exec('PRAGMA page_size=4096; PRAGMA auto_vacuum=NONE');
            if ($db->querySingle('PRAGMA page_size') !== 4096
                || $db->querySingle('PRAGMA max_page_count=' . self::MAX_PAGES) !== self::MAX_PAGES
                || $db->querySingle('PRAGMA journal_mode=DELETE') !== 'delete') {
                return false;
            }

            return $db->exec('BEGIN IMMEDIATE; PRAGMA user_version=2; ' . implode('; ', array_column(self::SCHEMA, 3)));
        }, isWriting: true);
    }

    /**
     * @template T
     *
     * @param Closure(SQLite3): T $accept
     *
     * @return T
     */
    public static function open(string $path, Closure $accept, ?int $payloadLength = null): mixed
    {
        $size = self::fileSize($path);
        if ($payloadLength !== null && ($size <= $payloadLength || $size > $payloadLength + ImageEnvelope::TAIL_BYTES)) {
            throw new UnexpectedValueException('Invalid linked snapshot image size.');
        }
        self::checkHeader($path, $payloadLength ?? $size);

        return self::connect($path, \SQLITE3_OPEN_READONLY, $accept);
    }

    private static function inspect(SQLite3 $db): void
    {
        $version = DatabaseFailure::checked(static fn() => $db->querySingle('PRAGMA user_version'));
        if ($version !== 2) {
            throw new UnexpectedValueException('Unsupported snapshot SQLite schema or version.');
        }
        $rows = DatabaseFailure::checked(static fn() => $db->query('SELECT type, name, tbl_name, sql, rootpage FROM sqlite_master ORDER BY rowid'));
        if ($rows === false) {
            throw new DatabaseFailure('Cannot read snapshot schema.');
        }
        try {
            $next = DatabaseFailure::fetcher($rows);
            foreach (self::SCHEMA as $index => $expected) {
                if (DatabaseFailure::checked($next) !== [...$expected, $index + 2]) {
                    throw new UnexpectedValueException('Invalid snapshot schema entry.');
                }
            }

            if (DatabaseFailure::checked($next) !== null) {
                throw new UnexpectedValueException('Unexpected snapshot schema entry.');
            }
        } finally {
            DatabaseFailure::checked($rows->finalize(...));
        }
    }

    public static function requireSQLite(): void
    {
        if (!\extension_loaded('sqlite3') || !class_exists(SQLite3::class, false)) {
            throw new DatabaseFailure('Enable ext-sqlite3 in PHP CLI for snapshots.');
        }
        if (SQLite3::version()['versionNumber'] < 3_031_000) {
            throw new DatabaseFailure('Enable ext-sqlite3 with SQLite 3.31.0 or later in PHP CLI for snapshots.');
        }
    }

    private static function fileSize(string $path): int
    {
        self::requireSQLite();
        clearstatcache(true, $path);
        $stat = DatabaseFailure::checked(static fn() => lstat($path));
        if ($stat === false || ($stat['mode'] & 0170000) !== 0100000) {
            throw new DatabaseFailure('Expected a private SQLite image.');
        }

        return $stat['size'];
    }

    private static function checkHeader(string $path, int $size): void
    {
        if ($size < 8192 || $size > self::MAX_PAGES * 4096 || $size % 4096 !== 0) {
            throw new UnexpectedValueException('Invalid snapshot image size.');
        }
        $page = DatabaseFailure::checked(static fn() => file_get_contents($path, false, null, 0, 4096));
        if ($page === false || \strlen($page) !== 4096) {
            throw new DatabaseFailure('Cannot read snapshot image header.');
        }
        self::checkPageCount($page, $size);
        if (!str_starts_with($page, "SQLite format 3\0\x10\0\x01\x01\0")
            || substr($page, 56, 4) !== pack('N', 1)) {
            throw new UnexpectedValueException('Invalid snapshot image header.');
        }
        self::checkSchemaPage($page);
    }

    private static function checkPageCount(string $page, int $size): void
    {
        // SQLite ignores the page count when these counters differ and could read the footer as pages.
        if (substr($page, 24, 4) !== substr($page, 92, 4)
            || substr($page, 28, 4) !== pack('N', intdiv($size, 4096))) {
            throw new UnexpectedValueException('Invalid snapshot image header.');
        }
    }

    private static function checkSchemaPage(string $page): void
    {
        // ext-sqlite3 exposes no sqlite3_limit(). Check the entire catalog
        // before opening: one table leaf with packed, inline schema records.
        $count = \count(self::SCHEMA);
        $end = 4096;
        foreach (self::SCHEMA as $index => $entry) {
            $cell = self::schemaCell($index, $entry);
            $end -= \strlen($cell);
            if (substr($page, 108 + 2 * $index, 2) !== pack('n', $end)
                || substr($page, $end, \strlen($cell)) !== $cell) {
                throw new UnexpectedValueException('Invalid snapshot schema cell.');
            }
        }
        if (substr($page, 100, 8) !== pack('CnnnC', 13, 0, $count, $end, 0)) {
            throw new UnexpectedValueException('Unsupported snapshot schema page.');
        }
    }

    /** @param array{string,string,string,string} $entry */
    private static function schemaCell(int $index, array $entry): string
    {
        [$type, $name, $table, $sql] = $entry;
        // SQLite record serial types: 13 + twice the UTF-8 byte length for
        // text, 1 for the one-byte root page. Only the SQL can need two bytes.
        $types = pack('CCCC', 13 + 2 * \strlen($type), 13 + 2 * \strlen($name), 13 + 2 * \strlen($table), 1)
            . self::varint(13 + 2 * \strlen($sql));
        $record = \chr(1 + \strlen($types)) . $types . $type . $name . $table . \chr($index + 2) . $sql;

        return self::varint(\strlen($record)) . \chr($index + 1) . $record;
    }

    private static function varint(int $value): string
    {
        return $value < 128 ? \chr($value) : pack('CC', 128 | ($value >> 7), $value & 127);
    }
}
