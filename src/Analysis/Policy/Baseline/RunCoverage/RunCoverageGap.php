<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Baseline\RunCoverage;

/** Why this run cannot use an absent finding to judge a baseline identity. */
enum RunCoverageGap
{
    case NotMeasured;
    case OutsideSelection;
    case NotMeasuredOutsideSelection;

    /** A filter takes precedence in execution reports, but cannot widen cleanup. */
    public function reason(): string
    {
        return match ($this) {
            self::NotMeasured, self::NotMeasuredOutsideSelection => 'producer-not-measured',
            self::OutsideSelection => 'outside-selection',
        };
    }

    public function outsideSelection(): bool
    {
        return $this !== self::NotMeasured;
    }
}
