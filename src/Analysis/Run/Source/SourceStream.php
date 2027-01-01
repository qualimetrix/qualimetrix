<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Source;

use Closure;
use Qualimetrix\Core\FileTarget\NativeCall;
use Qualimetrix\Core\Path\AbsolutePath;

/**
 * @phpstan-import-type Sample from SourceStat
 *
 * @phpstan-type Digest array{length: int, digest: string, generated: bool}
 */
final class SourceStream
{
    /**
     * @param (Closure(resource): (string|false))|null $readStream
     * @param Sample|null $stable
     *
     * @param-out Sample|null $stable
     */
    public static function read(string $path, AbsolutePath $lexicalPath, ?Closure $readStream, ?array &$stable): string|false
    {
        return self::consume($path, $lexicalPath, $readStream ?? stream_get_contents(...), $stable);
    }

    /**
     * @param Sample|null $stable
     *
     * @param-out Sample|null $stable
     *
     * @return Digest|false
     */
    public static function digest(string $path, AbsolutePath $lexicalPath, int $length, ?array &$stable): array|false
    {
        return self::consume($path, $lexicalPath, static function ($stream) use ($length): array|false {
            $header = stream_get_contents($stream, min($length, GeneratedHeader::BYTES));
            if ($header === false) {
                return false;
            }
            $hash = hash_init('sha256');
            hash_update($hash, $header);
            $count = \strlen($header);
            $count += hash_update_stream($hash, $stream, $length - $count);
            // Probe EOF even on an exact chunk boundary, without following a growing file.
            if ($count !== $length || fread($stream, 1) !== '') {
                return false;
            }

            return ['length' => $count, 'digest' => hash_final($hash), 'generated' => GeneratedHeader::matches($header)];
        }, $stable);
    }

    /**
     * @template T of string|Digest
     *
     * @param Closure(resource): (T|false) $read
     * @param Sample|null $stable
     *
     * @param-out Sample|null $stable
     *
     * @return T|false
     */
    private static function consume(string $path, AbsolutePath $lexicalPath, Closure $read, ?array &$stable): string|array|false
    {
        $stable = null;
        clearstatcache(true);
        $stream = @fopen($path, 'rb');
        if ($stream === false) {
            return false;
        }

        try {
            $before = SourceStat::opened($stream, $path, $lexicalPath->value());
            if ($before === false) {
                return false;
            }

            [$result, $warning] = NativeCall::attempt(static fn() => $read($stream));
            if ($result === false || $warning !== null || $before === null) {
                return $result;
            }

            if (self::complete($stream, $result, $before['size']) && $before === SourceStat::opened($stream, $path, $lexicalPath->value())) {
                $stable = $before;
            }

            return $result;
        } finally {
            fclose($stream);
        }
    }

    /**
     * @param resource $stream
     * @param string|Digest $result
     */
    private static function complete($stream, string|array $result, int $size): bool
    {
        return feof($stream) && (\is_string($result) ? \strlen($result) : $result['length']) === $size;
    }

    /**
     * @param Sample $expected
     *
     * @return array{?string, bool} Read bytes and whether the descriptor stayed bound to the sample.
     */
    public static function header(string $path, array $expected, int $length): array
    {
        [$stream, $warning] = NativeCall::attempt(static fn() => fopen($path, 'rb'));
        if ($stream === false) {
            return [null, false];
        }
        try {
            $before = SourceStat::opened($stream, $path, $expected['canonicalPath']);
            if ($before === false) {
                return [null, false];
            }
            [$header, $readWarning] = NativeCall::attempt(static fn() => $length > 0 ? fread($stream, $length) : '');
            if ($header === false) {
                return [null, false];
            }
            $stable = $warning === null && $readWarning === null && $before === $expected
                && self::completeHeader($stream, $header, $path, $expected);

            return [$header, $stable];
        } finally {
            fclose($stream);
        }
    }

    /**
     * @param resource $stream
     * @param Sample $expected
     */
    private static function completeHeader($stream, string $header, string $path, array $expected): bool
    {
        $size = $expected['size'];
        if (\strlen($header) !== min($size, GeneratedHeader::BYTES)) {
            return false;
        }
        if ($size <= GeneratedHeader::BYTES) {
            [$end, $warning] = NativeCall::attempt(static fn() => fread($stream, 1));
            if ($warning !== null || $end !== '' || !feof($stream)) {
                return false;
            }
        }

        return SourceStat::opened($stream, $path, $expected['canonicalPath']) === $expected;
    }
}
