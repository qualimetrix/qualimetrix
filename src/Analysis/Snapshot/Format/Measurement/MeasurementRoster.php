<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Format\Measurement;

use Closure;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceOutcome;
use Qualimetrix\Analysis\Run\Contract\Observation\RosterRecords;
use Qualimetrix\Analysis\Run\Contract\Observation\SourceRecord;
use UnexpectedValueException;

/**
 * Reconcile the private source population before trusting measured sites.
 *
 * @phpstan-import-type Projection from RosterRecords
 */
final class MeasurementRoster
{
    /**
     * @param Closure():list<mixed> $next
     *
     * @return list<SourceOutcome>
     */
    public static function sources(mixed $count, int $maxEntries, Closure $next): array
    {
        if (!\is_int($count) || $count < 0 || $count > $maxEntries) {
            throw new UnexpectedValueException('Invalid snapshot source count.');
        }
        $sources = [];
        for ($i = 0; $i < $count; ++$i) {
            $sources[] = SourceRecord::decode($next());
        }

        return $sources;
    }

    /**
     * @param iterable<list<mixed>> $rows
     * @param list<SourceOutcome> $sources
     * @param list<mixed> $scope
     * @param Closure(int):void $checkpoint
     *
     * @return Projection
     */
    public static function decode(iterable $rows, array $sources, array $scope, int $entries, int $bytes, Closure $checkpoint): array
    {
        $checkpoint(2 * 80 * \count($sources));
        $roster = RosterRecords::decode($rows, $sources, $entries, $bytes);
        $checkpoint(32 * \count($roster['roots']));
        if ([$scope[1], $scope[5]] !== [array_column($roster['roots'], 0), $roster['selection']['policy']]) {
            throw new UnexpectedValueException('Snapshot scope contradicts the measured selection.');
        }

        return $roster;
    }
}
