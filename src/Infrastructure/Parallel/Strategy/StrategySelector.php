<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Parallel\Strategy;

use Psr\Log\LoggerInterface;

use Qualimetrix\Analysis\Run\Contract\Collection\CollectionMode;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceVersionInterface;
use Qualimetrix\Analysis\Run\Contract\Collection\Strategy\ExecutionStrategyInterface;
use Qualimetrix\Analysis\Run\Contract\Collection\Strategy\StrategySelectorInterface;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Cache\Contract\CacheOpener;
use Qualimetrix\Infrastructure\Parallel\Contract\ParallelConfigurationStoreInterface;
use Qualimetrix\Infrastructure\Parallel\WorkerRequest;
use RuntimeException;

/**
 * Selects and configures an execution strategy from the worker request.
 *
 * Priority order:
 * 1. AmphpParallelStrategy - when requested workers exceed one
 * 2. SequentialStrategy - always available (fallback)
 *
 * Parallel owns the worker setting; Cache's run opener supplies the accepted
 * cache directory before either sequential or parallel selection.
 *
 * Worker task metadata is owned by FileProcessingTaskFactory; this selector
 * configures only execution concerns that vary per analysis run.
 */
final class StrategySelector implements StrategySelectorInterface
{
    public function __construct(
        private readonly AmphpParallelStrategy $amphpStrategy,
        private readonly SequentialStrategy $sequentialStrategy,
        private readonly ParallelConfigurationStoreInterface $configurationStore,
        private readonly CacheOpener $cacheOpener,
        private readonly WorkerCountDetector $workerCountDetector,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Returns the configured strategy; parallel worker startup is judged during execution.
     *
     * Configures the strategy based on:
     * - workers setting (null = automatic, 0/1 = sequential, >1 = parallel)
     * - collection mode (automatic declaration collection stays in-process)
     * - projectRoot (required for parallel processing)
     * - cacheDir (optional, for AST caching in workers)
     *
     * @param array<string, SourceVersionInterface> $sourceVersions
     */
    public function select(AbsolutePath $projectRoot, CollectionMode $mode = CollectionMode::Full, array $sourceVersions = []): ExecutionStrategyInterface
    {
        $this->amphpStrategy->setSourceVersions([]);
        $requestedWorkers = $this->configurationStore->current()->workers;
        $cacheDirectory = $this->cacheOpener->open();

        $this->logger->debug('StrategySelector: selecting strategy', [
            'requestedWorkers' => $requestedWorkers,
            'projectRoot' => $projectRoot->value(),
        ]);

        // Explicit sequential mode (workers = 0 or 1)
        if ($requestedWorkers === 0 || $requestedWorkers === 1) {
            $this->logger->debug('StrategySelector: sequential mode requested', [
                'workers' => $requestedWorkers,
            ]);

            return $this->sequentialStrategy;
        }

        // Auto-detect or use requested worker count
        $workerCount = $requestedWorkers === null
            ? $this->workerCountDetector->detect()
            : $requestedWorkers;

        // Deserializing every file's facts can cost more memory than collecting
        // declarations in-process. Still validate automatic CPU inputs above.
        if ($requestedWorkers === null && $mode === CollectionMode::Declarations) {
            $this->logger->debug('StrategySelector: collecting declarations in-process');

            return $this->sequentialStrategy;
        }

        // If only 1 worker detected, use sequential
        if ($workerCount <= 1) {
            $this->logger->debug('StrategySelector: only 1 worker detected, using sequential');

            return $this->sequentialStrategy;
        }

        // Configure parallel strategy
        $this->amphpStrategy->setWorkerRequest(new WorkerRequest($workerCount, $this->configurationStore->current()->workerSource, $mode));

        // Canonicalize the project identity passed to worker processes.
        // canonicalize() throws RuntimeException when the path does not exist —
        // map that to the sequential fallback the user has expected since v0.x.
        try {
            $projectRoot = $projectRoot->canonicalize();
        } catch (RuntimeException) {
            $this->logger->warning(
                'StrategySelector: project root does not exist, using sequential fallback',
                ['projectRoot' => $projectRoot->value()],
            );

            return $this->sequentialStrategy;
        }
        $this->amphpStrategy->setProjectRoot($projectRoot);

        // Cache directory is already AbsolutePath-resolved against projectRoot by Cache configuration.
        $this->amphpStrategy->setCacheDir($cacheDirectory);

        $this->logger->info(
            'StrategySelector: using parallel strategy',
            [
                'workers' => $workerCount,
                'projectRoot' => $projectRoot->value(),
                'cacheEnabled' => $cacheDirectory !== null,
            ],
        );

        $this->amphpStrategy->setSourceVersions($sourceVersions);

        return $this->amphpStrategy;
    }
}
