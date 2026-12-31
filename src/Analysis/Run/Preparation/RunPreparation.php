<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Preparation;

use LogicException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphBuilderInterface;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\SubjectCoverageFacts;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Finding\Contract\RuleExecutionInterface;
use Qualimetrix\Analysis\Finding\Contract\RulePublicationInterface;
use Qualimetrix\Analysis\Run\Contract\Collection\CollectionMode;
use Qualimetrix\Analysis\Run\Contract\Collection\CollectionOrchestratorInterface;
use Qualimetrix\Analysis\Run\Contract\Collection\FileProcessingFailureKind;
use Qualimetrix\Analysis\Run\Contract\Collection\FileProcessingResult;
use Qualimetrix\Analysis\Run\Contract\Configuration\RunConfiguration;
use Qualimetrix\Analysis\Run\Contract\Discovery\ProjectFilesInterface;
use Qualimetrix\Analysis\Run\Contract\Movement\MovementRequest;
use Qualimetrix\Analysis\Run\ExcludeBinding\UnmatchedExcludeAudit;
use Qualimetrix\Analysis\Run\InlineDirectiveRun;
use Qualimetrix\Analysis\Run\Measurement\RunMeasurement;
use Qualimetrix\Analysis\Run\Movement\MovementComparison;
use Qualimetrix\Analysis\Run\Observation\ObservedPreparation;
use Qualimetrix\Analysis\Run\RuleProducerPreparation;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\PathFactory;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Profiler\Contract\ProfilerInterface;
use Qualimetrix\Core\Symbol\ClassNameSpelling;
use Qualimetrix\Core\Symbol\MixedSpelling;
use Qualimetrix\Core\Symbol\TraitComposition\Contract\TraitCompositionFailure;
use SplFileInfo;
use Throwable;

/**
 * Prepares one measured execution context shared by normal reporting and directive audit.
 *
 * @phpstan-import-type AssignmentFacts from ObservedPreparation
 *
 * @qmx-threshold coupling.cbo 34 -- Preparation combines discovery, collection retry, measured graph and one rule context. The execution and measurement subjects were separated; further splitting these connected inputs would move the same dependency set to another coordinator.
 * @qmx-threshold coupling.instability 0.939395 -- The preparation coordinator calls the participants needed for one measured context after measurement and publication were separated; its outward protocol retains a finite instability boundary.
 */
final class RunPreparation
{
    private readonly DependencyGraphBuilderInterface $graphBuilder;

    /**
     * @qmx-threshold code-smell.constructor-overinjection 12 -- Preparation participants must share this run and its measured context; report and audit publication are owned by the outer pipeline.
     */
    public function __construct(
        private readonly ProjectFilesInterface $projectFiles,
        private readonly UnmatchedExcludeAudit $unmatchedExcludeAudit,
        private readonly CollectionOrchestratorInterface $collectionOrchestrator,
        private readonly RuleExecutionInterface $ruleExecutor,
        private readonly RulePublicationInterface $rulePublication,
        private readonly RuleProducerPreparation $ruleProducerPreparation,
        private readonly InlineDirectiveRun $inlineDirectiveRun,
        private readonly RunMeasurement $runMeasurement,
        DependencyGraphBuilderInterface $graphBuilder,
        private readonly ProfilerInterface $profiler,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
        $this->graphBuilder = $graphBuilder;
    }

    /**
     * Everything both entry points need, run once: the discovered files
     * measured, the capabilities that produce rules prepared, and the rules
     * executed once over the context that came out of it.
     *
     * The step is shared rather than repeated because the audit's whole method
     * is to re-execute rules **on the run's own context**: a second collection
     * would measure a second world, and a difference between two worlds says
     * nothing about a directive.
     *
     * @return array{PreparedRun, \Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeMeasurement}
     */
    public function prepare(RunConfiguration $configuration, CollectionMode $mode = CollectionMode::Full, ?MovementRequest $movement = null, bool $shouldObserveSources = false, ?string $explainSubject = null): array
    {
        return $this->run(
            $configuration,
            $mode,
            $movement,
            $shouldObserveSources ? new SelectionReconciliation($configuration) : null,
            null,
            $explainSubject,
        );
    }

    /**
     * Success leaves the accepted interval open for the caller's final reference reads.
     * Null means no work started. The caller must finish or abort after a successful return.
     *
     * @return array{PreparedRun, \Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeMeasurement}|null
     */
    public function prepareObserved(RunConfiguration $configuration, CollectionMode $mode, ObservedPreparation $observation): ?array
    {
        $result = $this->prepareForTransfer($configuration, $mode, $observation);
        $observation->retire();

        return $result;
    }

    /**
     * The pipeline keeps the generation until the caller closes its transfer.
     *
     * @return array{PreparedRun, \Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeMeasurement}|null
     */
    public function prepareForTransfer(RunConfiguration $configuration, CollectionMode $mode, ObservedPreparation $observation): ?array
    {
        if ($configuration->sourceVersions !== []) {
            throw new LogicException('Declaration observation excludes versioned source requests.');
        }
        if (!$observation->begin($this->graphBuilder)) {
            return null;
        }

        try {
            return $this->run($configuration, $mode, null, new SelectionReconciliation($configuration, $observation), $observation);
        } catch (Throwable $failure) {
            $observation->abort();

            throw $failure;
        }
    }

    /** @return array{PreparedRun, \Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeMeasurement} */
    private function run(RunConfiguration $configuration, CollectionMode $mode, ?MovementRequest $movement, ?SelectionReconciliation $selection, ?ObservedPreparation $observation, ?string $explainSubject = null): array
    {
        $profiler = $this->profiler;
        $comparison = $this->requestedComparison($movement);

        $profiler->start('analysis', 'pipeline');
        try {
            $pathList = $configuration->paths;

            $this->logger->info('Starting analysis', [
                'paths' => array_map(static fn(AbsolutePath $p): string => $p->value(), $pathList),
            ]);

            $populationPublication = $this->rulePublication->publication();
            $roots = $this->ruleProducerPreparation->requiredRoots($populationPublication, $configuration);
            [$discovery, $selection, $attempts] = $this->discover($configuration, $movement, $selection, $roots?->discovery($this->projectFiles) ?? $this->projectFiles);
            $roots?->selected($discovery);
            $discoveryPopulation = $this->unmatchedExcludeAudit->population(
                $discovery->measuredScope->judgement(),
                $populationPublication,
            );
            $collection = $this->collectWithTraitRetry($discovery->discoveredFiles->eligibleFiles, $discovery->publishedByInput, $configuration, $mode, $comparison, new CollectionRequests($attempts, $roots), $observation);

            // Phase 5: Circular dependency preparation.
            $this->ruleProducerPreparation->prepareCircularDependencies(
                $collection->graphBuild->graph,
                $profiler,
            );

            // Phase 6: File-set inspection.
            $inspection = $this->ruleProducerPreparation->inspectFiles(
                $collection->sourceOutcomes['inputs'],
                $configuration->projectRoot,
                $discovery->publishedByInput,
                $configuration->sourceVersions,
                $collection->sourceOutcomes['matches'],
            );

            $evidence = $attempts?->finish($inspection['failures'], isset($observation->graphLimits) ? null : $this->logger, $observation);
            unset($attempts);
            $coverage = $discovery->coverage(
                analyzedFiles: $collection->sourceOutcomes['files'],
                collectionFailures: $collection->sourceOutcomes['failures'],
                inspectionFailures: $inspection['failures'],
            );
            $roots?->finish($coverage);
            unset($roots);
            $outcome = $movement === null ? null : $comparison?->finish($movement, $configuration, $discovery, $collection, $coverage);

            // Phase 6.5: hand this run's inline directives to their owning
            // capability, so the rule that reports on them reads prepared state
            // rather than receiving it through the shared analysis context.
            $this->inlineDirectiveRun->prepare(
                $collection->suppressions,
                $collection->thresholdOverrides,
                $collection->thresholdDiagnostics,
            );

            $context = new AnalysisContext(
                metrics: $collection->repository,
                dependencyGraph: $collection->graphBuild->graph,
                namespaceTree: $collection->measurements->namespaceTree,
                thresholdOverrides: $collection->thresholdOverrides,
                projectScope: $discovery->measuredScope->judgement(),
                collectionComplete: $coverage->isComplete(),
            );
            $unmatchedTypeWarning = $this->ruleProducerPreparation->unmatchedTypeWarning(
                $context->projectScope,
                $populationPublication,
                $observation,
            );
            [$ruleExecution, $assignment] = $this->executeRules($context, $unmatchedTypeWarning, $observation, $explainSubject);
        } catch (Throwable $failure) {
            $this->ruleProducerPreparation->discardArchitecture($observation);

            throw $failure;
        } finally {
            $comparison?->discard();
            $profiler->stop('analysis');
        }

        $subjectCoverage = SubjectCoverageFacts::fromMeasured(
            $discovery->measuredScope->judgement(),
            $coverage->analyzedFiles,
            $coverage->failurePaths(),
        )->withWithheldValues($ruleExecution->population->withheldValues());
        foreach ($this->ruleProducerPreparation->architectureGaps($ruleExecution->population) as $channel) {
            $subjectCoverage = $subjectCoverage->withChannelGap($channel);
        }

        return [new PreparedRun(
            measurements: $collection->measurements,
            suppressions: $collection->suppressions,
            thresholdOverrides: $collection->thresholdOverrides,
            context: $context,
            ruleExecution: $ruleExecution,
            coverage: $coverage,
            subjectCoverage: $subjectCoverage,
            excludeAudit: $this->unmatchedExcludeAudit->result(
                $discovery->measuredScope->judgement(),
                $configuration->projectRoot,
                $discoveryPopulation,
                $populationPublication,
            ),
            sourceEvidence: ['versions' => $inspection['matchedVersions'], 'movement' => $outcome],
            observations: $selection === null ? null : $collection->observations(
                $selection->finish($discovery, $evidence),
                $observation,
                $assignment,
            ),
        ), $discovery->measuredScope];
    }

    private function requestedComparison(?MovementRequest $movement): ?MovementComparison
    {
        if ($movement === null) {
            return null;
        }

        return $this->ruleProducerPreparation->movement
            ?? throw new LogicException('Movement comparison is not configured.');
    }

    /** @return array{DiscoveryResult, ?SelectionReconciliation, ?CollectionAttempts} */
    private function discover(RunConfiguration $configuration, ?MovementRequest $movement, ?SelectionReconciliation $selection, ProjectFilesInterface $files): array
    {
        $this->profiler->start('discovery', 'pipeline');
        $discoveredFiles = $selection === null ? $files->discover($configuration) : $selection->discover($files);
        $measuredScope = $configuration->projectScope->withDiscoveredFiles($discoveredFiles, $this->rulePublication->namespaceLimitHeads());
        if (($movement->changes ?? []) === []) {
            $discoveredFiles = $discoveredFiles->withoutReplay();
        }
        $eligiblePaths = [];
        $publishedByInput = [];
        foreach ($discoveredFiles->eligibleFiles as $file) {
            $input = PathFactory::fromCliArgument($file->getPathname(), $configuration->projectRoot);
            $published = PathFactory::published($input, $configuration->projectRoot);
            $eligiblePaths[] = $published;
            $publishedByInput[$input->value()] = $published;
        }
        $result = DiscoveryResult::fromDiscovery($configuration, $measuredScope, $discoveredFiles, $eligiblePaths, $publishedByInput);

        $this->profiler->stop('discovery');
        $this->logger->info('Discovered files', ['count' => $discoveredFiles->candidates->count]);
        if ($discoveredFiles->generatedExcludedFiles !== []) {
            $this->logger->info('Skipped @generated files', ['count' => \count($discoveredFiles->generatedExcludedFiles)]);
        }

        if ($selection?->canCollect($result) !== true) {
            return [$result, null, null];
        }

        return [$result, $selection, new CollectionAttempts($result)];
    }

    /**
     * @param list<SplFileInfo> $files
     * @param array<string, RelativePath> $publishedByInput
     */
    private function collectWithTraitRetry(array $files, array $publishedByInput, RunConfiguration $configuration, CollectionMode $mode, ?MovementComparison $comparison, CollectionRequests $requests, ?ObservedPreparation $observation): CollectionResult
    {
        $compositionFailures = [];
        while (true) {
            try {
                return $this->collectAttempt($files, $configuration, $mode, $compositionFailures, $comparison, $requests, $observation);
            } catch (TraitCompositionFailure $failure) {
                $comparison?->discard();
                $declaration = $failure->declaration;
                if ($declaration === null) {
                    throw $failure;
                }
                $remaining = array_values(array_filter(
                    $files,
                    static fn(SplFileInfo $file): bool => !$publishedByInput[PathFactory::fromCliArgument(
                        $file->getPathname(),
                        $configuration->projectRoot,
                    )->value()]->equals($declaration->file),
                ));
                if (\count($remaining) === \count($files)) {
                    throw $failure;
                }
                $requests->roster?->reject($declaration->file->value());
                $compositionFailures[] = FileProcessingResult::failure(
                    $declaration->file,
                    $declaration->logical->toString() . ': ' . $failure->getMessage(),
                    FileProcessingFailureKind::Parse,
                );
                // The exception chain can retain the repository through trace arguments.
                unset($failure);
                $this->ruleProducerPreparation->discardArchitecture($observation);
                $observation?->retryAfterTraitFailure();
                $files = $remaining;
            }
        }
    }

    /**
     * @param list<SplFileInfo> $files
     * @param list<FileProcessingResult> $compositionFailures
     */
    private function collectAttempt(array $files, RunConfiguration $configuration, CollectionMode $mode, array $compositionFailures, ?MovementComparison $comparison, CollectionRequests $requests, ?ObservedPreparation $observation): CollectionResult
    {
        $repository = $this->runMeasurement->startRepository();
        $phaseStartTime = hrtime(true);
        $this->logger->debug('Starting collection phase', ['files' => \count($files)]);

        $this->profiler->start('collection', 'pipeline');
        try {
            $collectionResult = $this->collectionOrchestrator->collect($files, $repository, $configuration->projectRoot, $mode, $configuration->sourceVersions, $requests->roster !== null, $requests->roots?->requestedSources() ?? []);
            $requests->roster?->record($collectionResult);
        } finally {
            $this->profiler->stop('collection');
        }

        $this->logPhaseCompleted('Collection', $phaseStartTime, [
            'processed' => $collectionResult->filesAnalyzed,
            'errors' => $collectionResult->filesSkipped,
            'dependencies' => \count($collectionResult->dependencies),
        ]);

        $this->logger->debug('Building dependency graph', [
            'dependencies' => \count($collectionResult->dependencies),
        ]);
        $comparison?->begin($collectionResult);
        $this->profiler->start('dependency', 'pipeline');
        $graphBuild = $requests->roster?->tryObservedBuild($this->graphBuilder, $collectionResult, $observation)
            ?? $this->graphBuilder->build($collectionResult->dependencies, $collectionResult->classLikeDeclarations);
        $graph = $graphBuild->graph;
        $this->profiler->stop('dependency');
        $this->reportMixedSpellings([...$repository->mixedSpellings(), ...$graphBuild->mixedSpellings]);

        $binding = $this->ruleProducerPreparation->prepareArchitecture($graph, $this->profiler, $comparison, $observation);
        if ($binding !== null) {
            $requests->roots?->accept($binding, $collectionResult);
        }

        $filesAnalyzed = $collectionResult->filesAnalyzed;
        $sourceOutcomes = $collectionResult->sourceOutcomes($compositionFailures);
        $suppressions = $collectionResult->suppressions;
        $thresholdOverrides = $collectionResult->thresholdOverrides;
        $thresholdDiagnostics = $collectionResult->thresholdDiagnostics;
        unset($collectionResult);

        $measurements = $this->runMeasurement->complete($repository, $graph, $filesAnalyzed, $mode);

        return new CollectionResult(
            repository: $repository,
            graphBuild: $graphBuild,
            measurements: $measurements,
            sourceOutcomes: ['inputs' => $files, ...$sourceOutcomes],
            suppressions: $suppressions,
            thresholdOverrides: $thresholdOverrides,
            thresholdDiagnostics: $thresholdDiagnostics,
        );
    }

    /** @return array{\Qualimetrix\Analysis\Finding\Contract\RuleExecutionResult, AssignmentFacts|null} */
    private function executeRules(AnalysisContext $context, ?string $unmatchedTypeWarning, ?ObservedPreparation $observation, ?string $explainSubject): array
    {
        $phaseStartTime = hrtime(true);
        $this->logger->debug('Starting analysis phase');
        $this->profiler->start('rules', 'pipeline');
        $execution = $this->ruleExecutor->execute($context, watch: $context->watchSubject($explainSubject));
        $assignment = $observation?->finish($context->projectScope, $execution->executionIdentity);
        if ($unmatchedTypeWarning !== null) {
            $this->logger->warning($unmatchedTypeWarning);
        }
        $this->profiler->stop('rules');
        $this->logPhaseCompleted('Analysis', $phaseStartTime, [
            'violations' => \count($execution->published),
        ]);

        return [$execution, $assignment];
    }

    /** @param array<string, int> $counts */
    private function logPhaseCompleted(string $phase, int $startTime, array $counts): void
    {
        $this->logger->info($phase . ' completed', [
            ...$counts,
            'duration' => \sprintf('%.2fs', (hrtime(true) - $startTime) / 1e9),
        ]);
    }

    /** @param list<MixedSpelling> $mixedSpellings */
    private function reportMixedSpellings(array $mixedSpellings): void
    {
        $reported = [];
        foreach ($mixedSpellings as $mixed) {
            $key = ClassNameSpelling::fold($mixed->canonical);
            if (isset($reported[$key])) {
                continue;
            }
            $reported[$key] = true;
            $this->logger->warning(\sprintf(
                'mixed spelling: %s → %s',
                implode(', ', $mixed->spellings),
                $mixed->canonical,
            ));
        }
    }

}
