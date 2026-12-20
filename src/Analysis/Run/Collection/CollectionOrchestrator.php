<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Collection;

use LogicException;
use Psr\Log\LoggerInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\ClassWithMetrics;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\DerivedMetricExtractorInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricName;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricRepositoryInterface;
use Qualimetrix\Analysis\Run\Contract\Collection\CollectionMode;
use Qualimetrix\Analysis\Run\Contract\Collection\CollectionOrchestratorInterface;
use Qualimetrix\Analysis\Run\Contract\Collection\CollectionPhaseOutput;
use Qualimetrix\Analysis\Run\Contract\Collection\FileProcessingFailureKind;
use Qualimetrix\Analysis\Run\Contract\Collection\FileProcessingResult;
use Qualimetrix\Analysis\Run\Contract\Collection\FileProcessorInterface;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceVersionInterface;
use Qualimetrix\Analysis\Run\Contract\Collection\Strategy\StrategySelectorInterface;
use Qualimetrix\Analysis\Run\Contract\Progress\ProgressReporterInterface;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\PathFactory;
use Qualimetrix\Core\Profiler\Contract\ProfilerInterface;
use Qualimetrix\Core\Symbol\SymbolPath;
use SplFileInfo;
use Throwable;

/**
 * Orchestrates the collection phase.
 *
 * Coordinates processing of multiple files using the execution strategy,
 * registers collected metrics in the repository, and handles derived metrics.
 */
final class CollectionOrchestrator implements CollectionOrchestratorInterface
{
    public function __construct(
        private readonly FileProcessorInterface $fileProcessor,
        private readonly StrategySelectorInterface $strategySelector,
        private readonly DerivedMetricExtractorInterface $derivedMetricExtractor,
        private readonly ProgressReporterInterface $progress,
        private readonly ProfilerInterface $profiler,
        private readonly LoggerInterface $logger,
    ) {}

    /** @param array<string, SourceVersionInterface> $sourceVersions */
    public function collect(
        array $files,
        MetricRepositoryInterface $repository,
        AbsolutePath $projectRoot,
        CollectionMode $mode = CollectionMode::Full,
        array $sourceVersions = [],
    ): CollectionPhaseOutput {
        if ($files === []) {
            return new CollectionPhaseOutput([], [], classLikeDeclarations: []);
        }

        // Lifts projectRoot into the sequential FileProcessor instance. The
        // parallel strategy ships its own FileProcessor through WorkerBootstrap,
        // which calls the same setter on the worker side.
        $this->fileProcessor->setProjectRoot($projectRoot, $mode);

        $profiler = $this->profiler;

        // Single-phase collection: metrics + dependencies in one AST traversal
        $this->logger->debug('Collection: metrics + dependencies (single traversal)', [
            'files' => \count($files),
        ]);

        $this->progress->start(\count($files));
        try {
            $profiler->start('collection.execute_strategy', 'collection');
            try {
                $results = $this->strategySelector->select($projectRoot, $mode, $sourceVersions)->execute(
                    $files,
                    fn(SplFileInfo $file): FileProcessingResult => $this->processSafely($file, $projectRoot, $sourceVersions),
                );
            } finally {
                $profiler->stop('collection.execute_strategy');
            }

            $profiler->start('collection.register_results', 'collection');
            try {
                return $this->foldResults($results, $repository, $mode, $sourceVersions);
            } finally {
                $profiler->stop('collection.register_results');
            }
        } finally {
            $this->progress->finish();
        }
    }

    /**
     * @param iterable<FileProcessingResult> $results
     * @param array<string, SourceVersionInterface> $sourceVersions
     */
    private function foldResults(
        iterable $results,
        MetricRepositoryInterface $repository,
        CollectionMode $mode,
        array $sourceVersions,
    ): CollectionPhaseOutput {
        $fold = new CollectionPhaseFold($sourceVersions);

        foreach ($results as $result) {
            $this->progress->setMessage('Registering ' . basename($result->filePath->value()));
            $fold->absorb($result);

            if ($result->isSuccessful()) {
                $result->assertMode($mode);
                $this->registerResult($result, $repository, $mode);
            } else {
                $this->logger->warning('Failed to process file', [
                    'file' => $result->filePath->value(),
                    'error' => $result->error(),
                ]);
            }
            $this->progress->advance();
        }

        return $fold->output();
    }

    /** @param array<string, SourceVersionInterface> $sourceVersions */
    private function processSafely(SplFileInfo $file, AbsolutePath $projectRoot, array $sourceVersions): FileProcessingResult
    {
        $expected = $sourceVersions === [] ? null : PathFactory::published(
            PathFactory::fromCliArgument($file->getPathname(), $projectRoot),
            $projectRoot,
        );
        try {
            $result = $this->fileProcessor->process($file, $expected === null ? null : ($sourceVersions[$expected->value()] ?? null));
        } catch (Throwable $exception) {
            return FileProcessingResult::failure(
                PathFactory::published(PathFactory::fromCliArgument($file->getPathname(), $projectRoot), $projectRoot),
                $exception->getMessage(),
                FileProcessingFailureKind::Processing,
            );
        }
        if ($expected !== null && !$expected->equals($result->filePath)) {
            throw new LogicException('Collection returned a different path for ' . $expected->value());
        }

        return $result;
    }

    /**
     * Registers file processing result in repository.
     */
    private function registerResult(
        FileProcessingResult $result,
        MetricRepositoryInterface $repository,
        CollectionMode $mode,
    ): void {
        $filePath = $result->filePath;
        $repository->add(SymbolPath::forFile($filePath), $result->fileBag(), $filePath, 1);

        // Register exact callable declarations before any logical aggregation.
        foreach ($result->callableMetrics() as $callable) {
            $repository->addCallable($callable);
        }

        foreach ($result->classMetrics() as $classData) {
            $repository->addSubject($classData['subject'], $classData['metrics'], $filePath, $classData['line']);
        }

        self::registerNamespaceContributions($result, $repository);
        if ($mode === CollectionMode::Declarations) {
            return;
        }

        $this->derivedMetricExtractor->extract(
            $repository,
            $result->fileBag(),
            $result->callableMetrics(),
            $filePath,
            self::derivationClasses($result),
        );
    }

    /**
     * Source-owned namespace contributions are registered before aggregation
     * as running sums with private structured file-contribution metadata.
     */
    private static function registerNamespaceContributions(
        FileProcessingResult $result,
        MetricRepositoryInterface $repository,
    ): void {
        foreach ($result->namespaceMetrics() as $namespaceData) {
            $existing = $repository->get($namespaceData['symbolPath']);
            $contribution = new MetricBag();

            foreach ($namespaceData['metrics']->all() as $name => $value) {
                $contribution = $contribution
                    ->with($name, ($existing->get($name) ?? 0) + $value)
                    ->withEntry(MetricName::NAMESPACE_FILE_CONTRIBUTION, ['metric' => $name]);
            }

            $repository->add($namespaceData['symbolPath'], $contribution, null, null);
        }
    }

    /**
     * Derived metrics keep their exact declaration subject, never an FQN key.
     *
     * @return list<ClassWithMetrics>
     */
    private static function derivationClasses(FileProcessingResult $result): array
    {
        $classes = [];
        foreach ($result->classMetrics() as $classData) {
            $declarationPath = $classData['subject']->declarationPath()
                ?? throw new LogicException('Class metrics must use an exact declaration subject');
            $classes[] = new ClassWithMetrics($declarationPath, $classData['start'], $classData['line'], $classData['metrics']);
        }

        return $classes;
    }
}
