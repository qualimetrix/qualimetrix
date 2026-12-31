<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Baseline\Explanation;

use Qualimetrix\Analysis\Policy\Baseline\Contract\CurrentMeasurement;

final class CurrentReading
{
    public static function describeCurrent(CurrentMeasurement $now, string $channel): string
    {

        return match ($now->state) {
            CurrentMeasurement::NOTHING_REPORTED => 'nothing reported',
            CurrentMeasurement::NOT_MEASURED => 'unmeasured (' . self::describeReason($now->reason) . ')',
            CurrentMeasurement::OUTSIDE_COVERAGE => "outside this run's coverage (" . self::describeReason($now->reason) . ')',
            CurrentMeasurement::LEVEL_NOT_REPORTED => \sprintf(
                'channel %s reports at %s — not at %s',
                $channel,
                implode(', ', $now->declaredLevels),
                $now->subjectLevel,
            ),
            CurrentMeasurement::NOT_COMPARED => self::describeMeasurement($now) . ' — not compared: ' . self::describeReason($now->reason),
            default => self::describeMeasurement($now),
        };
    }

    private static function describeMeasurement(CurrentMeasurement $now): string
    {
        if ($now->membersWithoutMagnitude > 0) {
            return \sprintf('%d findings, %d without a finite magnitude', $now->count, $now->membersWithoutMagnitude);
        }
        if ($now->shape === 'magnitude') {
            return implode(', ', array_map(self::formatNumber(...), $now->magnitudes ?? []));
        }
        $unit = $now->shape === 'occurrence' ? 'occurrence' : 'finding';

        return $now->count . ' ' . $unit . ($now->count === 1 ? '' : 's');
    }

    public static function describeReason(?string $reason): string
    {
        $descriptions = [
            'producer-not-measured' => 'this invocation did not measure this channel at this subject level',
            'configured-value-unjudged' => 'the audit ran but could not judge this configured value',
            'analysis-incomplete' => 'analysis is incomplete',
            'paths-differ' => "this run's coverage differs from the recorded one",
            'exclusions-differ' => 'discovery exclusions differ from the recorded ones',
            'metadata-unknown' => 'project metadata is unknown',
            'magnitude-unavailable' => 'the group has members without a finite magnitude',
            'channel-not-declared' => 'the channel is not declared in this configuration',
        ];

        return $descriptions[$reason ?? ''] ?? $reason ?? 'the subject was not analyzed';
    }

    public static function formatNumber(int|float $value): string
    {
        if (\is_int($value)) {
            return (string) $value;
        }

        // Trimming fractional zeros stops at the decimal point, leaving the integer part intact.
        return rtrim(rtrim(\sprintf('%.6F', $value), '0'), '.');
    }
}
