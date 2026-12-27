<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Offender;

use Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Definition\HealthDimension;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Metadata\HealthDimensionCatalog;

/**
 * Builds a human-readable reason string from health dimension scores.
 */
final readonly class HealthReasonBuilder
{
    public function __construct(
        private HealthDimensionCatalog $dimensions = new HealthDimensionCatalog(),
    ) {}

    /**
     * Ranking compares scores to catalog warnings, including equality.
     * Findings use strict comparisons, configured directions and class overrides.
     *
     * @param array<string, float> $dimensionScores Dimension name => score (e.g., ['complexity' => 35.2])
     */
    public function buildReason(array $dimensionScores, OffenderThresholds $thresholds): string
    {
        $ranked = [];

        foreach ($dimensionScores as $dim => $score) {
            $dimension = HealthDimension::tryFrom('health.' . $dim);
            if ($dimension === null || $dimension === HealthDimension::Overall || $thresholds->definition($dimension) === null) {
                continue;
            }
            [$warnThreshold] = $thresholds->pair($dimension);
            if ($score <= $warnThreshold) {
                $ranked[$dim] = $score - $warnThreshold;
            }
        }

        asort($ranked, \SORT_NUMERIC);

        return $this->dimensions->rankingReason(\array_slice(array_keys($ranked), 0, 2));
    }
}
