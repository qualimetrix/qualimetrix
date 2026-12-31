<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Baseline\Ceiling;

use Qualimetrix\Analysis\Policy\Baseline\Contract\RunCoverage;

/** Why a recorded group cannot be compared with this invocation. */
enum IncomparabilityReason: string
{
    case AnalysisIncomplete = 'analysis-incomplete';
    case ProducerNotMeasured = 'producer-not-measured';
    case OutsideSelection = 'outside-selection';
    case ConfiguredValueUnjudged = 'configured-value-unjudged';
    case OutsideCoverage = 'outside-coverage';
    case PathsDiffer = 'paths-differ';
    case ExclusionsDiffer = 'exclusions-differ';
    case MetadataUnknown = 'metadata-unknown';
    case MagnitudeUnavailable = 'magnitude-unavailable';

    public static function measurementGap(?string $reason, RunCoverage $coverage): ?self
    {
        $gap = $coverage->measurementGap($reason);
        return $gap === null ? null : self::from($gap);
    }
}
