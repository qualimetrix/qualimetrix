<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Format;

use JsonException;
use UnexpectedValueException;

/** Positional JSON Lines. A leading NUL escapes byte strings outside ordinary UTF-8. */
final class RecordLine
{
    public const int MAX_BYTES = 65_536;
    private const int MAX_DEPTH = 16;

    /** @param list<mixed> $record */
    public static function encode(array $record): string
    {
        $line = json_encode(self::pack($record, 1), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE, self::MAX_DEPTH) . "\n";
        if (\strlen($line) > self::MAX_BYTES) {
            throw new UnexpectedValueException('Snapshot record exceeds the line limit.');
        }

        return $line;
    }

    /** @return list<mixed> */
    public static function decode(string $line): array
    {
        if (\strlen($line) > self::MAX_BYTES || !str_ends_with($line, "\n")) {
            throw new UnexpectedValueException('Invalid snapshot record length or terminator.');
        }
        try {
            $record = json_decode($line, false, self::MAX_DEPTH + 1, \JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new UnexpectedValueException('Malformed snapshot record.', 0, $error);
        }
        if (!\is_array($record) || str_contains(substr($line, 0, -1), "\n")) {
            throw new UnexpectedValueException('Expected one snapshot tuple.');
        }

        return self::unpack($record);
    }

    /**
     * @param array<mixed> $values
     *
     * @return list<mixed>
     */
    private static function pack(array $values, int $depth): array
    {
        if ($depth > self::MAX_DEPTH || !array_is_list($values)) {
            throw new UnexpectedValueException('Expected a bounded snapshot tuple.');
        }
        $tuple = [];
        foreach ($values as $value) {
            $tuple[] = match (true) {
                \is_array($value) => self::pack($value, $depth + 1),
                \is_string($value) => self::escape($value),
                \is_int($value), \is_bool($value), $value === null => $value,
                default => throw new UnexpectedValueException('Unsupported snapshot value.'),
            };
        }

        return $tuple;
    }

    /**
     * @param array<mixed> $values
     *
     * @return list<mixed>
     */
    private static function unpack(array $values): array
    {
        $tuple = [];
        foreach ($values as $value) {
            $tuple[] = match (true) {
                \is_array($value) => self::unpack($value),
                \is_string($value) && str_starts_with($value, "\0") => self::bytes(substr($value, 1)),
                \is_string($value), \is_int($value), \is_bool($value), $value === null => $value,
                default => throw new UnexpectedValueException('Unsupported snapshot value.'),
            };
        }

        return $tuple;
    }

    private static function escape(string $bytes): string
    {
        return str_starts_with($bytes, "\0") || preg_match('//u', $bytes) !== 1 ? "\0" . base64_encode($bytes) : $bytes;
    }

    private static function bytes(string $encoded): string
    {
        $bytes = base64_decode($encoded, true);
        if ($bytes === false || self::escape($bytes) !== "\0" . $encoded) {
            throw new UnexpectedValueException('Invalid snapshot byte escape.');
        }

        return $bytes;
    }
}
