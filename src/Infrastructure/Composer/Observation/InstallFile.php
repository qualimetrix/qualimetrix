<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Composer\Observation;

use Qualimetrix\Core\FileTarget\NativeCall;
use Qualimetrix\Infrastructure\Composer\Declaration\Observation\DeclarationObservationUnavailable;

final class InstallFile
{
    /** @return array<int|string, int>|false */
    public static function inspect(string $path): array|false
    {
        [$stat, $warning] = NativeCall::attempt(static fn() => stat($path));

        return $warning === null ? $stat : false;
    }

    /** @param array<int|string, int> $before */
    public static function readExactly(string $path, array $before, int $size): string
    {
        [$handle, $warning] = NativeCall::attempt(static fn() => fopen($path, 'rb'));
        if ($handle === false) {
            throw new DeclarationObservationUnavailable();
        }

        try {
            if ($warning !== null || !self::held($handle, $before)) {
                throw new DeclarationObservationUnavailable();
            }
            $bytes = self::contents($handle, $size);
            if (!self::held($handle, $before) || !self::unchanged($path, $before)) {
                throw new DeclarationObservationUnavailable();
            }

            return $bytes;
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param resource $handle
     * @param array<int|string, int> $before
     *
     * @phpstan-impure
     */
    private static function held($handle, array $before): bool
    {
        [$after, $warning] = NativeCall::attempt(static fn() => fstat($handle));

        return $warning === null && self::same($before, $after);
    }

    /** @param resource $handle */
    private static function contents($handle, int $size): string
    {
        [$bytes, $error] = NativeCall::attempt(static fn() => stream_get_contents($handle, $size));
        if ($error !== null || $bytes === false || \strlen($bytes) !== $size) {
            throw new DeclarationObservationUnavailable();
        }
        [$extra, $warning] = NativeCall::attempt(static fn() => fread($handle, 1));
        if ($warning !== null || $extra !== '' || !feof($handle)) {
            throw new DeclarationObservationUnavailable();
        }

        return $bytes;
    }

    /** @param array<int|string, int> $before */
    public static function unchanged(string $path, array $before): bool
    {
        clearstatcache(false, $path);

        return self::same($before, self::inspect($path));
    }

    /**
     * @param array<int|string, int> $before
     * @param array<int|string, int>|false $after
     */
    private static function same(array $before, array|false $after): bool
    {
        return $after !== false && self::identity($before) === self::identity($after);
    }

    /**
     * @param array<int|string, int> $stat
     *
     * @return list<int>
     */
    public static function identity(array $stat): array
    {
        return [$stat['dev'], $stat['ino'], $stat['mode'], $stat['size'], $stat['mtime'], $stat['ctime']];
    }
}
