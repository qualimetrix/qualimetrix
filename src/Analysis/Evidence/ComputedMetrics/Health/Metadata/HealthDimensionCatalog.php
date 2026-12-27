<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Metadata;

/**
 * How a health dimension is worded.
 *
 * The score bands a number is read through and the phrases a report uses for a
 * dimension in trouble. Which metrics a dimension is made of, and under which
 * keys they are published, is {@see HealthDecompositionCatalog}: one question is
 * about evidence and the other about wording, and they share no data.
 */
final class HealthDimensionCatalog
{
    public function getScoreLabel(float $score, float $warning, float $error): string
    {
        $range = 100 - $warning;

        return match (true) {
            $score > $warning + $range * 0.6 => 'Excellent',
            $score > $warning + $range * 0.3 => 'Good',
            $score > $warning => 'Fair',
            $score > $error => 'Poor',
            default => 'Critical',
        };
    }

    /** @param list<string> $dimensions */
    public function rankingReason(array $dimensions): string
    {
        return $dimensions === [] ? '' : 'Ranking (at or below catalog warning): ' . implode(', ', $dimensions);
    }
}
