<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\SQLite\Measurements;

final class Scalar
{
    /** @return array{int,int|float|null,?string}|null */
    public static function decode(mixed $type, mixed $number, mixed $bits): ?array
    {
        if ($bits !== null) {
            return $type === 1 ? self::finite($number, $bits) : null;
        }
        if ($type === 0 && \is_int($number)) {
            return [0, $number, null];
        }
        if ($number === null && \in_array($type, [2, 3, 4], true)) {
            return [$type, null, null];
        }

        return null;
    }

    /** @return array{int,float,string}|null */
    private static function finite(mixed $number, mixed $bits): ?array
    {
        if (!\is_float($number) || !is_finite($number) || !\is_string($bits) || \strlen($bits) !== 8) {
            return null;
        }
        // SQLite equality admits either sign of zero. Restore the sign from the original bits.
        $exact = unpack('E', $bits);

        return $exact !== false && $exact[1] === $number ? [1, $exact[1], $bits] : null;
    }
}
