<?php

declare(strict_types=1);

namespace Qualimetrix\Reporting\Contract\Report;

use Qualimetrix\Reporting\DrillDown\OutOfScopeFindings;
use Qualimetrix\Reporting\FindingProjection\Contract\ChangedSites;
use Qualimetrix\Reporting\FindingProjection\SuppressionComposition;

/** Evidence retained by the report's suppression, Git and drill-down selections. */
final readonly class ReportSelection
{
    public function __construct(
        public ?SuppressionComposition $suppressionComposition = null,
        public ?OutOfScopeFindings $outOfScope = null,
        public ChangedSites $changedSites = new ChangedSites(),
    ) {}
}
