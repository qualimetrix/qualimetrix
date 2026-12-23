<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Publication;

use Closure;
use Qualimetrix\Core\FileTarget\NativeCall;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootFailure;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootRefusal;

/** Read the borrowed descriptor from its current position through physical EOF. */
final class PayloadDigest
{
    /**
     * @param resource $handle
     * @param Closure(): void $guard
     */
    public static function verify(mixed $handle, int $length, string $expected, Closure $guard): void
    {
        $digest = hash_init('sha256');
        while ($length > 0) {
            $guard();
            $bytes = self::read($handle, min(65_536, $length));
            if ($bytes === '') {
                throw new RootFailure(RootRefusal::Unavailable);
            }
            hash_update($digest, $bytes);
            $length -= \strlen($bytes);
        }
        $guard();
        if (self::read($handle, 1) !== '') {
            throw new RootFailure(RootRefusal::Invalid);
        }
        [$end, $warning] = NativeCall::attempt(static fn() => feof($handle));
        if (!$end || $warning !== null) {
            throw new RootFailure(RootRefusal::Unavailable);
        }
        if (hash_final($digest) !== $expected) {
            throw new RootFailure(RootRefusal::Invalid);
        }
    }

    /**
     * @param resource $handle
     * @param positive-int $maximum
     */
    private static function read(mixed $handle, int $maximum): string
    {
        [$bytes, $warning] = NativeCall::attempt(static fn() => fread($handle, $maximum));
        if ($bytes === false || $warning !== null || \strlen($bytes) > $maximum) {
            throw new RootFailure(RootRefusal::Unavailable);
        }

        return $bytes;
    }
}
