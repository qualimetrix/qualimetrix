<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Format;

use Generator;
use UnexpectedValueException;

/** The terminal remains separately readable by history, even without the SQLite extension. */
final class ImageFrame
{
    public const int MAX_BYTES = 536_870_912;
    private const string MAGIC = "QMX-SQLITE\x03";

    public static function header(int $length): string
    {
        if ($length < 1 || $length > self::MAX_BYTES - \strlen(self::MAGIC) - 5) {
            throw new UnexpectedValueException('Invalid snapshot image length.');
        }

        return self::MAGIC . pack('N', $length);
    }

    public static function checkSize(int $length, string $terminal): void
    {
        if ($length + \strlen(self::header($length)) + 1 + \strlen($terminal) > self::MAX_BYTES) {
            throw new UnexpectedValueException('Snapshot exceeds the byte limit.');
        }
    }

    /**
     * The caller must exhaust the image before opening it. The generator returns the checked terminal.
     *
     * @param iterable<string> $chunks
     *
     * @return Generator<int, string, void, string>
     */
    public static function extract(iterable $chunks): Generator
    {
        $hash = hash_init('sha256');
        $size = \strlen(self::MAGIC) + 4;
        $remaining = null;
        $buffer = '';
        foreach (self::bounded($chunks) as $chunk) {
            $buffer .= $chunk;
            if ($remaining === null && \strlen($buffer) >= $size) {
                $header = substr($buffer, 0, $size);
                $remaining = self::length($header);
                hash_update($hash, $header);
                $buffer = substr($buffer, $size);
            }
            if ($remaining !== null && $remaining > 0 && $buffer !== '') {
                $piece = substr($buffer, 0, $remaining);
                $remaining -= \strlen($piece);
                $buffer = substr($buffer, \strlen($piece));
                hash_update($hash, $piece);
                yield $piece;
            }
            if (\strlen($buffer) > RecordLine::MAX_BYTES + 1) {
                throw new UnexpectedValueException('Oversized snapshot terminal.');
            }
        }
        hash_update($hash, "\n");

        return self::terminal($remaining, $buffer, hash_final($hash));
    }

    private static function terminal(?int $remaining, string $buffer, string $digest): string
    {
        if ($remaining !== 0 || !str_starts_with($buffer, "\n")) {
            throw new UnexpectedValueException('Incomplete snapshot image.');
        }
        $terminal = substr($buffer, 1);
        Publication::read($terminal, $digest);

        return $terminal;
    }

    private static function length(string $header): int
    {
        $length = unpack('Nlength', $header, \strlen(self::MAGIC));
        if ($length === false || self::header($length['length']) !== $header) {
            throw new UnexpectedValueException('Unsupported snapshot image header.');
        }

        return $length['length'];
    }

    /**
     * @param iterable<string> $chunks
     *
     * @return iterable<string>
     */
    private static function bounded(iterable $chunks): iterable
    {
        $bytes = 0;
        foreach ($chunks as $chunk) {
            $bytes += \strlen($chunk);
            if ($bytes > self::MAX_BYTES || \strlen($chunk) > RecordLine::MAX_BYTES || $chunk === '') {
                throw new UnexpectedValueException('Invalid snapshot image chunk.');
            }
            yield $chunk;
        }
    }
}
