<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Source;

use Closure;
use Qualimetrix\Core\FileTarget\NativeCall;
use Qualimetrix\Core\Path\AbsolutePath;

/** @phpstan-import-type Sample from SourceStat */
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

            $read = $readStream ?? stream_get_contents(...);
            [$bytes, $warning] = NativeCall::attempt(static fn(): string|false => $read($stream));
            if ($bytes === false || $warning !== null || $before === null) {
                return $bytes;
            }

            if (self::complete($stream, $bytes, $before['size']) && $before === SourceStat::opened($stream, $path, $lexicalPath->value())) {
                $stable = $before;
            }

            return $bytes;
        } finally {
            fclose($stream);
        }
    }

    /** @param resource $stream */
    private static function complete($stream, string $bytes, int $size): bool
    {
        return feof($stream) && \strlen($bytes) === $size;
    }
}
