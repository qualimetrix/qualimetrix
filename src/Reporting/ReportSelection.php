<?php

declare(strict_types=1);

namespace Qualimetrix\Reporting;

use Qualimetrix\Reporting\DrillDown\OutOfScopeFindings;
use Qualimetrix\Reporting\FindingProjection\Contract\ChangedSites;
use Qualimetrix\Reporting\FindingProjection\SuppressionComposition;

/** Evidence retained by the report's suppression, Git and drill-down selections. */
final readonly class ReportSelection
{
    /** @param ?array{withinAccepted: int, worsened: int, stale: int, unmeasured: int, outsideCoverage: int, notCompared: int, inert: int, reasons: array<string, int>} $baseline */
    public function __construct(
        public ?SuppressionComposition $suppressionComposition = null,
        public ?OutOfScopeFindings $outOfScope = null,
        public ChangedSites $changedSites = new ChangedSites(),
        public ?array $baseline = null,
    ) {}

    /** @return ?array<string, int|object> */
    public function baselineDocument(): ?array
    {
        return $this->baseline === null ? null : [...$this->baseline, 'reasons' => (object) $this->baseline['reasons']];
    }

    /** @return list<string> */
    public function baselineLines(): array
    {
        return $this->baseline === null ? [] : [\sprintf('Baseline: %d entries within accepted levels.', $this->baseline['withinAccepted'])];
    }
}
