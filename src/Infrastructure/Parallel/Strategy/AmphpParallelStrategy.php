<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Parallel\Strategy;

use Amp\CancelledException;
use Closure;
use LogicException;
use Psr\Log\LoggerInterface;
use Qualimetrix\Analysis\Run\Contract\Collection\FileProcessingResult;
use Qualimetrix\Analysis\Run\Contract\Collection\Strategy\ExecutionStrategyInterface;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\PathFactory;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Profiler\Contract\ProfilerInterface;
use Qualimetrix\Infrastructure\Parallel\Contract\WorkerDiagnosticsInterface;
use Qualimetrix\Infrastructure\Parallel\FileProcessingTaskFactory;
use Qualimetrix\Infrastructure\Parallel\WorkerContextFactory;
use Qualimetrix\Infrastructure\Parallel\WorkerNotes;
use Qualimetrix\Infrastructure\Parallel\WorkerPool;
use Qualimetrix\Infrastructure\Parallel\WorkerRequest;
use Qualimetrix\Infrastructure\Parallel\WorkerStartFailure;
use SplFileInfo;
use Throwable;

/**
 * Executes process workers after a bounded bootstrap probe, with in-process
 * fallback below the threshold and for an unavailable automatic request.
 *
 * @qmx-threshold coupling.instability 0.894738 -- This execution adapter binds worker, cancellation and collection contracts with few strategy consumers; splitting it transfers the same transport dependencies.
 */
final class AmphpParallelStrategy implements ExecutionStrategyInterface
{
    private const int DEFAULT_MIN_FILES_FOR_PARALLEL = 100;
    private const int BATCH_SIZE = 500;
    private WorkerRequest $request;
    private int $minFilesForParallel = self::DEFAULT_MIN_FILES_FOR_PARALLEL;
    private ?AbsolutePath $projectRoot = null;
    private ?AbsolutePath $cacheDir = null;
    private FileProcessingTaskFactory $tasks;

    /** @param (Closure(Closure(): void): (Closure(): void))|null $registerExhaustion */
    public function __construct(private readonly FileProcessingTaskFactory $fileProcessingTaskFactory, private readonly SequentialStrategy $sequentialStrategy, private readonly ProfilerInterface $profiler, private readonly WorkerDiagnosticsInterface $errorStream, private readonly LoggerInterface $logger, private readonly ?Closure $registerExhaustion = null)
    {
        $this->request = new WorkerRequest(4);
        $this->tasks = $fileProcessingTaskFactory;
    }

    public function setWorkerRequest(WorkerRequest $request): void
    {
        $this->tasks = $this->fileProcessingTaskFactory->forMode($request->mode);
        $this->request = $request;
    }

    public function setWorkerCount(int $count): void
    {
        $count = max(1, $count);
        $this->setWorkerRequest(new WorkerRequest($count, 'parallel.workers=' . $count . ' (programmatic configuration)'));
    }

    public function getWorkerCount(): int
    {
        return $this->request->count;
    }

    public function setMinFilesForParallel(int $minFiles): void
    {
        $this->minFilesForParallel = max(1, $minFiles);
    }

    public function setProjectRoot(AbsolutePath $projectRoot): void
    {
        $this->projectRoot = $projectRoot;
    }

    public function setCacheDir(?AbsolutePath $cacheDir): void
    {
        $this->cacheDir = $cacheDir;
    }

    /**
     * @param list<SplFileInfo> $files
     * @param callable(SplFileInfo): FileProcessingResult $processor Used only for in-process collection.
     *
     * @return list<FileProcessingResult>
     */
    public function execute(array $files, callable $processor): array
    {
        if ($files === []) {
            return $this->executeSequential($files, $processor);
        }
        if (\count($files) < $this->minFilesForParallel) {
            $this->logger->debug('AmphpParallelStrategy: file count below threshold, using sequential', ['files_count' => \count($files), 'threshold' => $this->minFilesForParallel]);
            return $this->executeSequential($files, $processor);
        }
        if ($this->projectRoot === null) {
            $this->logger->warning('AmphpParallelStrategy: project root not set, using sequential fallback');
            return $this->executeSequential($files, $processor);
        }
        if (!$this->tasks->hasCollectors()) {
            $this->logger->warning('AmphpParallelStrategy: collector classes not configured, using sequential fallback');
            return $this->executeSequential($files, $processor);
        }
        $this->tasks->assertWorkerComposition();
        $capability = WorkerPool::unavailableCapability();
        if ($capability !== null) {
            return $this->startupFallback($files, $processor, WorkerStartFailure::capabilityMissing($capability, $this->request));
        }
        return $this->executeParallel($files, $processor);
    }

    /**
     * @param list<SplFileInfo> $files
     * @param callable(SplFileInfo): FileProcessingResult $processor
     *
     * @return list<FileProcessingResult>
     */
    private function startupFallback(array $files, callable $processor, WorkerStartFailure $failure): array
    {
        if ($this->request->explicit()) {
            throw $failure;
        }
        $this->logger->warning('Parallel collection is unavailable; using sequential processing: ' . $failure->getMessage());
        return $this->executeSequential($files, $processor);
    }

    /**
     * @param list<SplFileInfo> $files
     * @param callable(SplFileInfo): FileProcessingResult $processor
     *
     * @return list<FileProcessingResult>
     */
    private function executeParallel(array $files, callable $processor): array
    {
        $root = $this->projectRoot ?? throw new LogicException('Parallel collection requires a configured project root.');
        $workerCount = min($this->request->count, \count($files));
        $notes = new WorkerNotes($this->errorStream);
        try {
            $contexts = new WorkerContextFactory($this->request, $notes, logger: $this->logger, registerExhaustion: $this->registerExhaustion);
        } catch (WorkerStartFailure $failure) {
            return $this->startupFallback($files, $processor, $failure);
        }
        $pool = WorkerPool::open($workerCount, $this->logger, $contexts, $notes);
        try {
            try {
                $pool->probe($this->tasks->probe($root, $this->cacheDir), $this->request);
            } catch (WorkerStartFailure $failure) {
                $pool->abort();
                return $this->startupFallback($files, $processor, $failure);
            }
            $this->logger->info('AmphpParallelStrategy: starting parallel processing', ['files_count' => \count($files), 'workers' => $workerCount]);
            $this->profiler->start('collection.workers', 'collection', ['files' => \count($files), 'workers' => $workerCount, 'timing' => 'per-file timing not collected in workers']);
            try {
                return $this->processFiles($pool, $files, $processor);
            } finally {
                $this->profiler->stop('collection.workers');
            }
        } catch (CancelledException $failure) {
            $pool->abort();
            throw $failure;
        } finally {
            $pool->close();
        }
    }

    /**
     * @param list<SplFileInfo> $files
     * @param callable(SplFileInfo): FileProcessingResult $processor
     *
     * @return list<FileProcessingResult>
     */
    private function processFiles(WorkerPool $pool, array $files, callable $processor): array
    {
        $results = [];
        foreach (array_chunk($files, self::BATCH_SIZE) as $batch) {
            [$executions, $failure] = $this->submitBatch($pool, $batch);
            [$collected, $failure] = $this->collectBatch($pool, $executions, $failure);
            unset($executions);
            if ($failure !== null) {
                $pool->abort();
                $remaining = \array_slice($files, \count($results));
                return array_merge($results, $this->finishSequentially($remaining, $collected, $processor, $failure));
            }
            array_push($results, ...$collected);
        }
        return $results;
    }

    /**
     * @param list<SplFileInfo> $remaining Files starting at the first position of the interrupted batch.
     * @param array<int, FileProcessingResult> $collected
     * @param callable(SplFileInfo): FileProcessingResult $processor
     *
     * @return list<FileProcessingResult>
     */
    private function finishSequentially(array $remaining, array $collected, callable $processor, WorkerStartFailure $failure): array
    {
        $pending = array_values(array_diff_key($remaining, $collected));
        $this->logger->warning(\sprintf('Parallel worker replacement failed; processing %d remaining files sequentially: %s', \count($pending), $failure->getMessage()));
        $fallback = $this->executeSequential($pending, $processor);
        $results = [];
        $next = 0;
        foreach ($remaining as $index => $file) {
            $results[] = $collected[$index] ?? $fallback[$next++];
        }

        return $results;
    }

    /**
     * @param list<SplFileInfo> $batch
     *
     * @return array{list<array{file: SplFileInfo, await: Closure(): FileProcessingResult}>, ?WorkerStartFailure}
     */
    private function submitBatch(WorkerPool $pool, array $batch): array
    {
        $root = $this->projectRoot ?? throw new LogicException('Parallel collection requires a configured project root.');
        /** @var list<array{file: SplFileInfo, await: Closure(): FileProcessingResult}> $executions */
        $executions = [];
        $failure = null;
        foreach ($batch as $file) {
            try {
                $task = $this->tasks->create($this->absolutePath($file), $root, $this->cacheDir);
                $executions[] = ['file' => $file, 'await' => $pool->submit($task)];
            } catch (Throwable $thrown) {
                $failure = $pool->startupFailure($thrown);
                if ($failure === null) {
                    throw $thrown;
                }
                break;
            }
        }

        return [$executions, $failure];
    }

    /**
     * @param list<array{file: SplFileInfo, await: Closure(): FileProcessingResult}> $executions
     *
     * @return array{array<int, FileProcessingResult>, ?WorkerStartFailure}
     */
    private function collectBatch(WorkerPool $pool, array $executions, ?WorkerStartFailure $failure): array
    {
        $results = [];
        foreach ($executions as $index => $item) {
            try {
                $results[$index] = $item['await']();
            } catch (CancelledException $thrown) {
                throw $thrown;
            } catch (Throwable $thrown) {
                $start = $pool->startupFailure($thrown);
                if ($start !== null) {
                    $failure ??= $start;
                    continue;
                }
                $message = $pool->failureMessage($thrown, $this->absolutePath($item['file'])->value());
                $this->logger->warning('AmphpParallelStrategy: file processing failed', ['file' => $item['file']->getPathname(), 'error' => $message]);
                $results[$index] = FileProcessingResult::failure($this->relativePathFor($item['file']), $message);
            }
        }
        return [$results, $failure];
    }

    /** Resolves the containing directory while retaining the file's written name. */
    private function absolutePath(SplFileInfo $file): AbsolutePath
    {
        $root = $this->projectRoot ?? throw new LogicException('projectRoot must be set before absolutePath');
        $named = PathFactory::fromCliArgument($file->getPathname(), $root);
        $parent = realpath(\dirname($named->value()));
        if ($parent === false) {
            throw new LogicException(\sprintf('Cannot resolve parent of "%s"', $named->value()));
        }

        return AbsolutePath::fromString($parent . '/' . basename($named->value()));
    }

    /** Uses the same written file name for failed and successful tasks. */
    private function relativePathFor(SplFileInfo $file): RelativePath
    {
        if ($this->projectRoot === null) {
            throw new LogicException('projectRoot must be set before relativePathFor');
        }

        return PathFactory::published($this->absolutePath($file), $this->projectRoot);
    }

    /**
     * @param list<SplFileInfo> $files
     * @param callable(SplFileInfo): FileProcessingResult $processor
     *
     * @return list<FileProcessingResult>
     */
    private function executeSequential(array $files, callable $processor): array
    {
        return $this->sequentialStrategy->execute($files, $processor);
    }
}
