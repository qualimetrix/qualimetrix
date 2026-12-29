<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Query\Metrics;

use InvalidArgumentException;

/** Comparisons are over finite stored values, including integers beyond binary64 precision. */
final class RecordedNumber
{
    public static function minimum(?string $literal): int|float|null
    {
        if ($literal === null) {
            return null;
        }
        if (preg_match('/\A[+-]?([0-9]+(?:\.[0-9]+)?)(?:[eE][+-]?[0-9]+)?\z/', $literal, $parts) !== 1) {
            throw new InvalidArgumentException('Expected a finite decimal number for --min.');
        }
        if (strpbrk($literal, '.eE') === false) {
            $digits = ltrim($parts[1], '0');
            $integer = (int) $literal;
            if (ltrim((string) $integer, '-0') !== $digits) {
                throw new InvalidArgumentException('Integer outside the supported range for --min.');
            }

            return $integer;
        }
        $number = (float) $literal;
        if (!is_finite($number) || ($number === 0.0 && trim($parts[1], '0.') !== '')) {
            throw new InvalidArgumentException('Number outside the supported range for --min.');
        }

        return $number;
    }

    public static function compare(int|float $left, int|float $right): int
    {
        if (\is_int($left) && \is_float($right)) {
            return self::mixedOrder($left, $right);
        }
        if (\is_float($left) && \is_int($right)) {
            return -self::mixedOrder($right, $left);
        }

        return $left <=> $right;
    }

    private static function mixedOrder(int $integer, float $number): int
    {
        // The positive bound itself is representable as a float, but not as an integer.
        if ($number >= -(float) \PHP_INT_MIN) {
            return -1;
        }
        if ($number < (float) \PHP_INT_MIN) {
            return 1;
        }
        $whole = (int) $number;

        return $integer === $whole ? (float) $whole <=> $number : $integer <=> $whole;
    }
}
