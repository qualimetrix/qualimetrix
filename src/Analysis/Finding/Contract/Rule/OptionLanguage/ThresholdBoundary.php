<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage;

use Qualimetrix\Analysis\Finding\Contract\Rule\Override\OverrideAxis;
use Qualimetrix\Core\Observation\WorseDirection;

/**
 * One number a rule judged a subject against, named by the axis under which a
 * `@qmx-threshold` writes it.
 *
 * The axis is an address, not a severity: `design.data-class` puts WOC under
 * `warning` and WMC under `error`, and both must hold for one finding.
 */
final readonly class ThresholdBoundary
{
    private function __construct(
        public OverrideAxis $axis,
        public int|float $value,
        public WorseDirection $worse,
    ) {}

    /**
     * Boundaries that larger values pass.
     *
     * @return list<self>
     */
    public static function whereHigherIsWorse(int|float|null $warning, int|float|null $error = null): array
    {
        return self::written($warning, $error, WorseDirection::Higher);
    }

    /**
     * Boundaries that smaller values pass.
     *
     * @return list<self>
     */
    public static function whereLowerIsWorse(int|float|null $warning, int|float|null $error = null): array
    {
        return self::written($warning, $error, WorseDirection::Lower);
    }

    /** Negative when this boundary reports more values than the other, positive when it reports fewer. */
    public function compareStrictness(self $other): int
    {
        return $this->worse === WorseDirection::Higher
            ? $this->value <=> $other->value
            : $other->value <=> $this->value;
    }

    /** Whether every value that passes the other boundary passes this one too. */
    public function isNoLooserThan(int|float $other): bool
    {
        return $this->worse === WorseDirection::Higher ? $this->value <= $other : $this->value >= $other;
    }

    /** Whether a measured value passes this boundary, by the comparison {@see ThresholdPair::severity()} makes. */
    public function isPassedBy(int|float $value): bool
    {
        return $this->worse === WorseDirection::Higher ? $value >= $this->value : $value < $this->value;
    }

    /** @return list<self> */
    private static function written(int|float|null $warning, int|float|null $error, WorseDirection $worse): array
    {
        $boundaries = [];
        if ($warning !== null) {
            $boundaries[] = new self(OverrideAxis::Warning, $warning, $worse);
        }
        if ($error !== null) {
            $boundaries[] = new self(OverrideAxis::Error, $error, $worse);
        }

        return $boundaries;
    }
}
