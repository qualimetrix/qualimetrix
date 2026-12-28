<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Format;

use Generator;
use UnexpectedValueException;

/** The terminal remains separately readable by history, even without the SQLite extension. */
final class ImageFrame
{
    private const string MAGIC = "QMX-SQLITE\x03";

    public static function header(int $length): string
    {
        if ($length < 1 || $length > Document::MAX_BYTES - \strlen(self::MAGIC) - 5) {
            throw new UnexpectedValueException('Invalid snapshot image length.');
        }

        return self::MAGIC . pack('N', $length);
    }

    public static function checkSize(int $length, string $terminal): void
    {
        if ($length + \strlen(self::header($length)) + 1 + \strlen($terminal) > Document::MAX_BYTES) {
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
        $bytes = 0;
        $buffer = '';
        foreach ($chunks as $chunk) {
            $bytes += \strlen($chunk);
            if ($bytes > Document::MAX_BYTES || \strlen($chunk) > RecordLine::MAX_BYTES || $chunk === '') {
                throw new UnexpectedValueException('Invalid snapshot image chunk.');
            }
            $buffer .= $chunk;
            if ($remaining === null) {
                if (\strlen($buffer) < $size) {
                    continue;
                }
                $header = substr($buffer, 0, $size);
                $length = unpack('Nlength', $header, \strlen(self::MAGIC));
                if ($length === false || self::header($length['length']) !== $header) {
                    throw new UnexpectedValueException('Unsupported snapshot image header.');
                }
                $remaining = $length['length'];
                hash_update($hash, $header);
                $buffer = substr($buffer, $size);
            }
            if ($remaining > 0 && $buffer !== '') {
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
        if ($remaining !== 0 || !str_starts_with($buffer, "\n")) {
            throw new UnexpectedValueException('Incomplete snapshot image.');
        }
        hash_update($hash, "\n");
        $terminal = substr($buffer, 1);
        Publication::read($terminal, hash_final($hash));

        return $terminal;
    }
}
