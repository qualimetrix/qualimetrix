<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Baseline\RunCoverage;

/** Why this run cannot use an absent finding to judge a baseline identity. */
enum RunCoverageGap: string
{
    case NotMeasured = 'producer-not-measured';
    case OutsideSelection = 'outside-selection';
}
