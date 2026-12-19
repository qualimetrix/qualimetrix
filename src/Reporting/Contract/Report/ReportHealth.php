<?php

declare(strict_types=1);

namespace Qualimetrix\Reporting\Contract\Report;

use Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Summary\HealthSummary;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\NamespaceTree;
use Qualimetrix\Analysis\Evidence\Prioritization\Impact\RankedIssue;

/** Health, debt and impact enrichment published as one report value. */
final readonly class ReportHealth
{
    /**
     * @param list<RankedIssue> $topIssues
     */
    public function __construct(
        public HealthSummary $summary = new HealthSummary([], [], []),
        public int $techDebtMinutes = 0,
        public ?float $debtPer1kLoc = null,
        public array $topIssues = [],
        public ?NamespaceTree $namespaceTree = null,
        public ?string $metricsNotCollectedReason = null,
    ) {}
}
