<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\SQLite;

use Closure;
use SQLite3;
use Throwable;

final class DatabaseSchema
{
    private const string TABLE = 'CREATE TABLE records (id INTEGER PRIMARY KEY, payload BLOB NOT NULL)';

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
        $db = DatabaseFailure::checked(static fn() => new SQLite3($path, $flags));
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
        });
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

            return $db->exec('BEGIN IMMEDIATE; PRAGMA user_version=1; ' . self::TABLE);
        });
    }

    /**
     * @template T
     *
     * @param Closure(SQLite3): T $accept
     *
     * @return T
     */
    public static function open(string $path, Closure $accept): mixed
    {
        self::checkHeader($path, self::fileSize($path));

        return self::connect($path, \SQLITE3_OPEN_READONLY, $accept);
    }

    private static function inspect(SQLite3 $db): void
    {
        $version = DatabaseFailure::checked(static fn() => $db->querySingle('PRAGMA user_version'));
        $schema = DatabaseFailure::checked(static fn() => $db->querySingle('SELECT type, name, tbl_name, rootpage, sql FROM sqlite_master', true));
        if ($version !== 1 || $schema !== [
            'type' => 'table',
            'name' => 'records',
            'tbl_name' => 'records',
            'rootpage' => 2,
            'sql' => self::TABLE,
        ]) {
            throw new DatabaseFailure('Unsupported snapshot SQLite schema or version.');
        }
    }

    private static function fileSize(string $path): int
    {
        if (!\extension_loaded('sqlite3') || !class_exists(SQLite3::class, false)) {
            throw new DatabaseFailure('Enable ext-sqlite3 in PHP CLI for snapshots.');
        }
        if (SQLite3::version()['versionNumber'] < 3_031_000) {
            throw new DatabaseFailure('Snapshot storage requires SQLite 3.31.0 or later.');
        }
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
            throw new DatabaseFailure('Invalid snapshot image size.');
        }
        $page = DatabaseFailure::checked(static fn() => file_get_contents($path, false, null, 0, 4096));
        if ($page === false || \strlen($page) !== 4096
            || !str_starts_with($page, "SQLite format 3\0\x10\0\x01\x01\0")
            || substr($page, 28, 4) !== pack('N', intdiv($size, 4096))
            || substr($page, 56, 4) !== pack('N', 1)) {
            throw new DatabaseFailure('Invalid snapshot image header.');
        }
        self::checkSchemaPage($page);
    }

    private static function checkSchemaPage(string $page): void
    {
        // ext-sqlite3 exposes no sqlite3_limit(). Bound schema parsing before
        // opening: one table leaf, one inline cell with a one-byte payload size.
        $offset = \ord($page[108]) * 256 + \ord($page[109]);
        if ($page[100] !== "\x0d" || substr($page, 103, 2) !== "\0\x01"
            || $offset < 110 || $offset >= 4096 || \ord($page[$offset]) >= 128) {
            throw new DatabaseFailure('Unsupported snapshot schema page.');
        }
    }
}
