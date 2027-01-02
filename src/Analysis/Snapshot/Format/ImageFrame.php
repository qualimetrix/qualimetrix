<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Format;

use Generator;
use HashContext;
use UnexpectedValueException;

/** The terminal remains separately readable by history, even without the SQLite extension. */
final class ImageFrame
{
    public const int MAX_BYTES = 536_870_912;
    private const string MAGIC = "QMX-SQLITE\x04";
    public const int TAIL_BYTES = RecordLine::MAX_BYTES + 16;

    public static function footer(int $length): string
    {
        if ($length < 1 || $length > self::MAX_BYTES - \strlen(self::MAGIC) - 5) {
            throw new UnexpectedValueException('Invalid snapshot image length.');
        }

        return self::MAGIC . pack('N', $length) . "\n";
    }

    public static function checkSize(int $length, string $terminal): void
    {
        if (\strlen($terminal) > RecordLine::MAX_BYTES || $length + \strlen(self::footer($length)) + \strlen($terminal) > self::MAX_BYTES) {
            throw new UnexpectedValueException('Snapshot exceeds the byte limit.');
        }
    }

    /**
     * The caller must exhaust the image before opening it. The generator returns the checked terminal.
     *
     * @param iterable<string> $chunks
     * @param 'strict'|'query' $mode
     *
     * @return Generator<int, string, void, string>
     */
    public static function extract(iterable $chunks, string $mode = 'strict'): Generator
    {
        $hash = $mode === 'query' ? null : hash_init('sha256');
        $size = 0;
        $buffer = '';
        foreach (self::bounded($chunks) as $chunk) {
            $buffer .= $chunk;
            $size += \strlen($chunk);
            if (\strlen($buffer) >= 2 * self::TAIL_BYTES) {
                $piece = substr($buffer, 0, -self::TAIL_BYTES);
                $buffer = substr($buffer, -self::TAIL_BYTES);
                self::updateDigest($hash, $piece);
                yield $piece;
            }
        }

        [$terminal, $length] = self::inspect($size, substr($buffer, -self::TAIL_BYTES));
        $piece = substr($buffer, 0, $length - $size + \strlen($buffer));
        self::updateDigest($hash, $piece . self::footer($length));
        Publication::read($terminal, $hash === null ? null : hash_final($hash));
        if ($piece !== '') {
            yield $piece;
        }

        return $terminal;
    }

    private static function updateDigest(?HashContext $hash, string $bytes): void
    {
        if ($hash !== null) {
            hash_update($hash, $bytes);
        }
    }

    /** @return array{string, int} */
    public static function inspect(int $size, string $tail): array
    {
        $lf = strrpos(substr($tail, 0, -1), "\n");
        $width = \strlen(self::MAGIC) + 5;
        if ($lf === false || $lf + 1 < $width || \strlen($tail) > min($size, self::TAIL_BYTES)) {
            throw new UnexpectedValueException('Incomplete snapshot image.');
        }
        $terminal = substr($tail, $lf + 1);
        $length = $size - $width - \strlen($terminal);
        self::checkSize($length, $terminal);
        if (substr($tail, $lf + 1 - $width, $width) !== self::footer($length)) {
            throw new UnexpectedValueException('Invalid snapshot image footer.');
        }

        return [$terminal, $length];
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
