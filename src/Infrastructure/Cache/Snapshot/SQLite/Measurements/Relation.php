<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\SQLite\Measurements;

enum Relation: string
{
    case Definitions = 'definitions';
    case Subjects = 'subjects';
    case Values = 'values';

    public function insert(): string
    {
        return match ($this) {
            self::Definitions => 'INSERT INTO definitions VALUES (?, ?, ?, ?)',
            self::Subjects => 'INSERT INTO subjects VALUES (?, ?, ?, ?, ?)',
            self::Values => 'INSERT INTO measurements VALUES (?, ?, ?, ?, ?, ?)',
        };
    }

    public function select(): string
    {
        // A wrong storage class must never transfer unbounded bytes or turn into a valid NULL.
        return match ($this) {
            self::Definitions => 'SELECT id, ' . self::blob('level') . ', ' . self::blob('key') . ', '
                . self::blob('payload') . ' FROM definitions ORDER BY id',
            self::Subjects => self::subjectProjection() . ' ORDER BY id',
            self::Values => self::valueProjection() . ' ORDER BY subject, definition',
        };
    }

    public static function selectSubjects(int|string|null $key): string
    {
        $where = match (true) {
            \is_string($key) => 'canonical = ?',
            \is_int($key) => 'id = ?',
            default => "kind IN (CAST('class' AS BLOB), CAST('logical' AS BLOB))",
        };

        return self::subjectProjection() . ' WHERE ' . $where . ' ORDER BY id';
    }

    private static function subjectProjection(): string
    {
        return 'SELECT id, ' . self::blob('canonical') . ', ' . self::blob('kind')
            . ", CASE WHEN typeof(logical_id) IN ('integer','null') THEN logical_id ELSE -1 END, "
            . self::blob('payload') . ' FROM subjects';
    }

    public static function valueProjection(): string
    {
        return <<<'SQL'
            SELECT CASE WHEN typeof(subject)='integer' THEN subject END,
                   CASE WHEN typeof(definition)='integer' THEN definition END,
                   CASE WHEN typeof(type)='integer' THEN type END,
                   CASE WHEN typeof(number) IN ('integer','real','null') THEN number ELSE 'invalid' END,
                   CASE WHEN bits IS NULL OR (typeof(bits)='blob' AND length(bits)=8) THEN bits ELSE -1 END,
                   CASE WHEN typeof(quality)='integer' THEN quality END
            FROM measurements
            SQL;
    }

    private static function blob(string $field): string
    {
        return "CASE WHEN typeof($field)='blob' AND length($field)<=65536 THEN $field END";
    }
}
