<?php

declare(strict_types=1);

namespace Qualimetrix\Governance\ModularOwnership;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** These paths protect against accidental moves and deletions. They cannot establish declaration identity or execution order. */
final class HistoricalSourcePathsTest extends TestCase
{
    private const PHASE_PARTICIPANTS = [
        'src/Infrastructure/Composer/ComposerManifestReader.php',
        'src/Analysis/Evidence/Measurement/Contract/ProjectNamespaceSourceControlInterface.php',
        'src/Analysis/Configuration/Pipeline/Stage',
        'src/Analysis/Policy/Architecture/Contract/ArchitecturePolicyConfiguratorInterface.php',
        'src/Analysis/Run/Contract/Discovery/ProjectFilesInterface.php',
        'src/Analysis/Run/Contract/Collection/CollectionOrchestratorInterface.php',
        'src/Analysis/Evidence/Measurement/Contract/MetricCollectorInterface.php',
        'src/Analysis/Evidence/Design/TypeCoverage/TypeCoveragePercentCollector.php',
        'src/Analysis/Evidence/Maintainability/MaintainabilityIndexCollector.php',
        'src/Analysis/Evidence/DependencyModel/DependencyGraphBuilder.php',
        'src/Analysis/Policy/Architecture/Contract/LayerPolicyPreparationInterface.php',
        'src/Analysis/Evidence/Measurement/Aggregation',
        'src/Analysis/Evidence/Cohesion/CohesionCompositionCollector.php',
        'src/Analysis/Evidence/Coupling/CouplingCollector.php',
        'src/Analysis/Evidence/Coupling/AbstractnessCollector.php',
        'src/Analysis/Evidence/Coupling/ClassRank/ClassRankCollector.php',
        'src/Analysis/Evidence/Coupling/Distance/DistanceCollector.php',
        'src/Analysis/Evidence/Design/Inheritance/DitGlobalCollector.php',
        'src/Analysis/Evidence/Design/Inheritance/NocCollector.php',
        'src/Analysis/Evidence/Measurement/Aggregation/MeasurementAggregationService.php',
        'src/Analysis/Evidence/ComputedMetrics/Evaluation/ComputedMetricEvaluator.php',
        'src/Analysis/Evidence/CircularDependency/Contract/CircularDependencyPreparationInterface.php',
        'src/Analysis/Run/Contract/FileSetInspectionParticipantInterface.php',
        'src/Analysis/Finding/RuleExecution.php',
        'src/Reporting/FindingProjection/FindingProjector.php',
        'src/Reporting/Health/SummaryEnricher.php',
        'src/Reporting/Contract/Formatting/FormatterInterface.php',
    ];

    private const REPORTING_HEALTH = [
        'src/Reporting/Health/HealthHintProjector.php',
        'src/Reporting/Health/HealthScoreResolver.php',
        'src/Reporting/Health/SummaryEnricher.php',
    ];

    private const RETIRED_ENRICHMENT = [
        'src/Core/ComputedMetric/ComputedMetricDefinitionHolder.php',
        'src/Analysis/Run/Enrichment/TransitionalMetricEnricher.php',
        'src/Analysis/Run/Enrichment/TransitionalEnrichmentResult.php',
        'src/Reporting/Health/MetricHintProvider.php',
        'src/Reporting/Health/HealthReasonBuilder.php',
    ];

    #[Test]
    public function itKeepsThePhaseParticipantSourcesInPlace(): void
    {
        foreach (self::PHASE_PARTICIPANTS as $path) {
            $source = \dirname(__DIR__, 2) . '/' . $path;
            self::assertTrue(is_file($source) || is_dir($source), 'Missing phase participant source: ' . $path);
        }
    }

    #[Test]
    public function itKeepsHealthEnrichmentInReportingWithoutRestoringRetiredSources(): void
    {
        $root = \dirname(__DIR__, 2);
        foreach (self::REPORTING_HEALTH as $path) {
            self::assertFileExists($root . '/' . $path);
        }
        foreach (self::RETIRED_ENRICHMENT as $path) {
            self::assertFileDoesNotExist($root . '/' . $path);
        }
    }
}
