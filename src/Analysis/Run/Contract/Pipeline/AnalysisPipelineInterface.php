<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Contract\Pipeline;

use Qualimetrix\Analysis\Run\Contract\Configuration\RunConfiguration;
use Qualimetrix\Analysis\Run\Contract\Movement\MovementRequest;

/**
 * Main entry point for code analysis.
 *
 * Coordinates the analysis pipeline:
 * 1. Discovery - Find PHP files to analyze
 * 2. Collection - Parse files and collect metrics (parallel or sequential)
 * 3. Build dependency graph
 * 4. Aggregation - Aggregate metrics at class/namespace/project level
 * 5. Global collectors - Compute cross-file metrics (coupling, distance, etc.)
 * 6. Rule execution - Run rules against collected metrics
 * 7. Return analysis result
 */
interface AnalysisPipelineInterface
{
    /**
     * Optional metrics permit declaration collection only when the selected
     * rules and formulas can run without numeric measurements.
     */
    public function analyze(RunConfiguration $configuration, MetricRequirement $requirement = MetricRequirement::Required, ?MovementRequest $movement = null, ?string $explainSubject = null): AnalysisResult;
}
