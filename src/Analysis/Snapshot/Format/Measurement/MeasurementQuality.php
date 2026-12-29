<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Format\Measurement;

use Qualimetrix\Analysis\Run\Contract\Observation\Measurement\MeasurementRecords;
use UnexpectedValueException;

/** Independent readback of owner evidence for the current subject only. */
final class MeasurementQuality
{
    // Part of the image semantics. The catalog test compares it with the producer's limit.
    private const int NPATH_LIMIT = 1_000_000_000;

    private ?int $depthQuality = null;
    private ?int $unresolved = null;

    /** @param list<mixed> $metadata */
    public static function definition(string $level, string $key, array $metadata): bool
    {
        $expected = match ($key) {
            MeasurementRecords::DEPTH, MeasurementRecords::UNRESOLVED => 'class',
            MeasurementRecords::PATHS => 'callable',
            default => null,
        };

        return $expected === null || ($expected === $level && $metadata === ['declaration', 'measured', null, null]);
    }

    public function depth(int|float $value, int $quality): bool
    {
        $this->depthQuality = $quality;

        return \is_int($value) && match ($quality) {
            1 => $value >= 0,
            2 => $value > 0,
            default => false,
        };
    }

    public function unresolved(int|float $value, int $quality): bool
    {
        if ($quality !== 0 || !\in_array($value, [0, 1], true)) {
            return false;
        }
        $this->unresolved = $value;

        return true;
    }

    public static function paths(int|float $value, int $quality): bool
    {
        return \is_int($value) && match ($quality) {
            1 => $value >= 1 && $value < self::NPATH_LIMIT,
            3 => $value === self::NPATH_LIMIT,
            default => false,
        };
    }

    public function finishSubject(): void
    {
        // A loop has a flag but no depth. Non-class declarations can lack both.
        $valid = match ($this->unresolved) {
            0 => $this->depthQuality === 1,
            1 => $this->depthQuality === null || $this->depthQuality === 2,
            default => $this->depthQuality === null,
        };
        if (!$valid) {
            throw new UnexpectedValueException('Invalid measurement quality.');
        }
        $this->depthQuality = null;
        $this->unresolved = null;
    }
}
