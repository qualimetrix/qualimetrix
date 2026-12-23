<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Composer\Observation;

use Closure;
use Qualimetrix\Core\FileTarget\FileIdentity;
use Qualimetrix\Core\FileTarget\NativeCall;
use Qualimetrix\Infrastructure\Composer\Declaration\Observation\DeclarationObservationUnavailable;

final class InstallFile
{
    private const int CHUNK_BYTES = 65536;

    /**
     * @param (Closure(int, int): void)|null $protect
     *
     * @return array<int|string, int>|false
     */
    public static function inspect(string $path, ?Closure $protect = null): array|false
    {
        [$stat, $warning] = NativeCall::attempt(static fn() => stat($path));

        if ($protect !== null && ($identity = FileIdentity::ofRegularFile($stat)) !== null) {
            $protect($identity->device, $identity->inode);
        }

        return $warning === null ? $stat : false;
    }

    /** @param array<int|string, int> $before */
    public static function readExactly(string $path, array $before, int $size): string
    {
        return self::verified($path, $before, static fn($handle): string => self::contents($handle, $size));
    }

    /** @param array<int|string, int> $before */
    public static function digestExactly(string $path, array $before): string
    {
        return self::verified($path, $before, static function ($handle) use ($before): string {
            $context = hash_init('sha256');
            $remaining = $before['size'];
            while ($remaining > 0) {
                $length = min($remaining, self::CHUNK_BYTES);
                hash_update($context, self::contents($handle, $length));
                $remaining -= $length;
            }

            return hash_final($context);
        });
    }

    /**
     * @param array<int|string, int> $before
     * @param Closure(resource): string $consume
     */
    private static function verified(string $path, array $before, Closure $consume): string
    {
        [$handle, $warning] = NativeCall::attempt(static fn() => fopen($path, 'rb'));
        if ($handle === false) {
            throw new DeclarationObservationUnavailable();
        }

        try {
            if ($warning !== null || !self::held($handle, $before)) {
                throw new DeclarationObservationUnavailable();
            }
            $result = $consume($handle);
            self::requireEnd($handle);
            if (!self::held($handle, $before) || !self::unchanged($path, $before)) {
                throw new DeclarationObservationUnavailable();
            }

            return $result;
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

        return $bytes;
    }

    /** @param resource $handle */
    private static function requireEnd($handle): void
    {
        [$extra, $warning] = NativeCall::attempt(static fn() => fread($handle, 1));
        if ($warning !== null || $extra !== '' || !feof($handle)) {
            throw new DeclarationObservationUnavailable();
        }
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
