<?php

declare(strict_types=1);

namespace Qualimetrix\Reporting;

use InvalidArgumentException;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Evaluation\ComputedMetricEvaluationSummary;

use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricRepositoryInterface;

use Qualimetrix\Analysis\Evidence\Measurement\Contract\NamespaceTree;

use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Population\JudgedPopulation;
use Qualimetrix\Reporting\Contract\Report\Report;
use Qualimetrix\Reporting\Contract\Report\ReportProjectScope;
use Qualimetrix\Reporting\Coverage\ReportCoverage;
use Qualimetrix\Reporting\DrillDown\OutOfScopeFindings;
use Qualimetrix\Reporting\FindingProjection\Contract\ChangedSites;
use Qualimetrix\Reporting\FindingProjection\SuppressionComposition;

/**
 * Builder for creating Report instances.
 */
final class ReportBuilder
{
    /**
     * @var list<Finding>
     */
    private array $findings = [];

    private int $filesAnalyzed = 0;
    private int $filesSkipped = 0;
    private float $duration = 0.0;
    private ?MetricRepositoryInterface $metrics = null;
    private \Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex $fileNamespaces;
    private ?NamespaceTree $namespaceTree = null;
    private ?ReportCoverage $coverage = null;
    private ?SuppressionComposition $suppressionComposition = null;
    private ?OutOfScopeFindings $outOfScope = null;
    private ?ReportProjectScope $projectScope = null;

    /** @var list<array{message: string, source: list<array<string, mixed>>}> */
    private array $configurationDiagnostics = [];

    private ComputedMetricEvaluationSummary $computedMetricEvaluation;
    private JudgedPopulation $population;

    public function population(JudgedPopulation $population): self
    {
        $this->population = $population;
        return $this;
    }

    public function computedMetricEvaluation(ComputedMetricEvaluationSummary $summary): self
    {
        $this->computedMetricEvaluation = $summary;

        return $this;
    }

    public function fileNamespaces(\Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex $fileNamespaces): self
    {
        $this->fileNamespaces = $fileNamespaces;

        return $this;
    }

    /**
     * Creates a new builder instance.
     */
    public static function create(): self
    {
        return new self();
    }

    /**
     * Adds a single finding.
     */
    public function addFinding(Finding $finding): self
    {
        $this->findings[] = $finding;

        return $this;
    }

    /**
     * Adds multiple findings.
     *
     * @param iterable<Finding> $findings
     */
    public function addFindings(iterable $findings): self
    {
        foreach ($findings as $finding) {
            $this->findings[] = $finding;
        }

        return $this;
    }

    /**
     * Sets the number of analyzed files.
     *
     * @throws InvalidArgumentException if count is negative
     */
    public function filesAnalyzed(int $count): self
    {
        if ($count < 0) {
            throw new InvalidArgumentException('Files analyzed count must be non-negative');
        }

        $this->filesAnalyzed = $count;

        return $this;
    }

    /**
     * Sets the number of skipped files.
     *
     * @throws InvalidArgumentException if count is negative
     */
    public function filesSkipped(int $count): self
    {
        if ($count < 0) {
            throw new InvalidArgumentException('Files skipped count must be non-negative');
        }

        $this->filesSkipped = $count;

        return $this;
    }

    /**
     * Sets the analysis duration in seconds.
     *
     * @throws InvalidArgumentException if duration is negative
     */
    public function duration(float $seconds): self
    {
        if ($seconds < 0.0) {
            throw new InvalidArgumentException('Duration must be non-negative');
        }

        $this->duration = $seconds;

        return $this;
    }

    /**
     * Sets the metric repository for raw metric export.
     */
    public function metrics(MetricRepositoryInterface $metrics): self
    {
        $this->metrics = $metrics;

        return $this;
    }

    /**
     * Sets the canonical namespace tree from the analysis pipeline.
     */
    public function namespaceTree(?NamespaceTree $tree): self
    {
        $this->namespaceTree = $tree;

        return $this;
    }

    public function coverage(ReportCoverage $coverage): self
    {
        $this->coverage = $coverage;

        return $this;
    }

    /**
     * Attaches what the `suppressed` format publishes. Left unset on every
     * ordinary run — see {@see ReportSelection::$suppressionComposition}.
     */
    public function suppressionComposition(SuppressionComposition $composition): self
    {
        $this->suppressionComposition = $composition;

        return $this;
    }

    /**
     * Records what a drill-down selection left out of the findings added here —
     * see {@see ReportSelection::$outOfScope}.
     */
    public function outOfScope(OutOfScopeFindings $outOfScope): self
    {
        $this->outOfScope = $outOfScope;

        return $this;
    }

    /** Records how the run's paths stood against the project — see {@see ReportProjectScope}. */
    public function projectScope(ReportProjectScope $projectScope): self
    {
        $this->projectScope = $projectScope;

        return $this;
    }

    /**
     * Records the warnings about the accepted configuration — see
     * {@see Report::$configurationDiagnostics}.
     *
     * @param list<array{message: string, source: list<array<string, mixed>>}> $diagnostics
     */
    public function configurationDiagnostics(array $diagnostics): self
    {
        $this->configurationDiagnostics = $diagnostics;

        return $this;
    }

    /**
     * Builds the Report instance.
     *
     * @param ?array{withinAccepted: int, worsened: int, stale: int, unmeasured: int, outsideCoverage: int, notCompared: int, inert: int, reasons: array<string, int>} $baseline
     */
    public function build(?string $metricsNotCollectedReason = null, ChangedSites $changedSites = new ChangedSites(), ?array $baseline = null): Report
    {
        return new Report(
            fileNamespaces: $this->fileNamespaces ?? \Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex::fromRepository($this->metrics),
            findings: $this->findings,
            filesAnalyzed: $this->filesAnalyzed,
            filesSkipped: $this->filesSkipped,
            duration: $this->duration,
            metrics: $metricsNotCollectedReason === null ? $this->metrics : null,
            coverage: $this->coverage,
            selection: new ReportSelection($this->suppressionComposition, $this->outOfScope, $changedSites, $baseline),
            projectScope: $this->projectScope,
            configurationDiagnostics: $this->configurationDiagnostics,
            computedMetricEvaluation: $this->computedMetricEvaluation ?? new ComputedMetricEvaluationSummary(),
            population: $this->population ?? JudgedPopulation::empty(),
            health: new \Qualimetrix\Reporting\Contract\Report\ReportHealth(
                namespaceTree: $this->namespaceTree,
                metricsNotCollectedReason: $metricsNotCollectedReason,
            ),
        );
    }
}
