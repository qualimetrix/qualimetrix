<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Format\Measurement;

use UnexpectedValueException;

/**
 * The searchable number can lose the sign of zero. The binary value cannot.
 *
 * @phpstan-type NumericRow array{int,int,int|float,int}
 * @phpstan-type Stored array{int,int,int,int|float|null,?string,int}
 */
final class MeasurementValue
{
    /**
     * @param NumericRow $row
     *
     * @return Stored
     */
    public static function encode(array $row): array
    {
        [$subject, $definition, $value, $quality] = $row;
        if (\is_int($value)) {
            return [$subject, $definition, 0, $value, null, $quality];
        }
        if (is_finite($value)) {
            return [$subject, $definition, 1, $value, pack('E', $value), $quality];
        }

        return [$subject, $definition, is_nan($value) ? 2 : ($value > 0 ? 3 : 4), null, null, $quality];
    }

    /**
     * @param Stored $row
     *
     * @return NumericRow
     */
    public static function decode(array $row): array
    {
        [$subject, $definition, $type, $number, $bits, $quality] = $row;
        $value = match ($type) {
            0 => \is_int($number) && $bits === null ? $number : throw new UnexpectedValueException('Invalid integer.'),
            1 => self::floating($bits, $number),
            default => self::nonfinite($type, $number, $bits),
        };

        return [$subject, $definition, $value, $quality];
    }

    private static function nonfinite(int $type, int|float|null $number, ?string $bits): float
    {
        if ($number !== null || $bits !== null) {
            throw new UnexpectedValueException('Unexpected numeric payload.');
        }

        return match ($type) {
            2 => \NAN,
            3 => \INF,
            4 => -\INF,
            default => throw new UnexpectedValueException('Invalid numeric category.'),
        };
    }

    private static function floating(?string $bits, int|float|null $number): float
    {
        if ($bits === null || \strlen($bits) !== 8 || !\is_float($number)) {
            throw new UnexpectedValueException('Invalid floating-point payload.');
        }
        $decoded = unpack('Evalue', $bits);
        if ($decoded === false || !is_finite($number) || $decoded['value'] !== $number) {
            throw new UnexpectedValueException('Inconsistent numeric index.');
        }

        return $decoded['value'];
    }
}
