<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Format\Measurement\Lookup;

use UnexpectedValueException;

final class MetricNumber
{
    /**
     * @param array{int|float,int}|null $record
     *
     * @return array{value:int|float|null,status:string,quality:string}
     */
    public static function describe(?array $record): array
    {
        [$value, $code] = $record ?? [null, 0];
        $status = match (true) {
            $value === null => 'missing',
            is_finite($value) => 'finite',
            is_nan($value) => 'nan',
            $value > 0 => 'positive-infinity',
            default => 'negative-infinity',
        };
        $quality = match ($code) {
            0 => 'unknown',
            1 => 'exact',
            2 => 'lower-bound',
            3 => 'saturated',
            default => throw new UnexpectedValueException('Invalid measurement quality.'),
        };

        return ['value' => $status === 'finite' ? $value : null, 'status' => $status, 'quality' => $quality];
    }
}
