<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Finding\Contract\Rule;

use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\BandDirection;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\ThresholdBoundary;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\ThresholdPair;
use Qualimetrix\Analysis\Finding\Contract\Severity;

/** Queries over an enabled option's metric-owned numeric band. */
trait ThresholdOptionQueries
{
    abstract protected function thresholdPair(): ThresholdPair;

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function getSeverity(int|float $value): ?Severity
    {
        return $this->thresholdPair()->severity($value);
    }

    public function warningBoundary(): int|float
    {
        return $this->thresholdPair()->warning;
    }

    /** @return list<ThresholdBoundary> */
    public function boundaries(): array
    {
        $pair = $this->thresholdPair();

        return match ($pair->direction) {
            BandDirection::Rising => ThresholdBoundary::whereHigherIsWorse($pair->warning, $pair->error),
            BandDirection::Falling => ThresholdBoundary::whereLowerIsWorse($pair->warning, $pair->error),
        };
    }
}
