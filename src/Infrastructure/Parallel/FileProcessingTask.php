<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Parallel;

use Amp\Cancellation;
use Amp\Parallel\Worker\Task;
use Amp\Sync\Channel;
use Qualimetrix\Analysis\Run\Contract\Collection\FileProcessingResult;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceVersionInterface;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Parallel\Bootstrap\WorkerBootstrap;
use Qualimetrix\Infrastructure\Parallel\Bootstrap\WorkerFatalNotes;
use Qualimetrix\Infrastructure\Parallel\Bootstrap\WorkerSettings;
use RuntimeException;
use SplFileInfo;

/**
 * Task for processing a single PHP file in a worker process.
 *
 * This task is serialized and sent to a worker process where it:
 * 1. Bootstraps a minimal FileProcessor via WorkerBootstrap
 * 2. Processes the file and collects metrics
 * 3. Returns a serializable FileProcessingResult
 *
 * The collector classes are passed from the main process to ensure
 * workers use the same set of collectors as configured in DI container.
 *
 * @implements Task<FileProcessingResult, mixed, mixed>
 *
 * @qmx-threshold coupling.instability 0.833335 -- The worker task binds collection, configuration and transport with few coordinator consumers; extracting that protocol transfers its adapter dependencies.
 */
final readonly class FileProcessingTask implements Task
{
    /**
     * @param AbsolutePath $filePath Absolute path to the PHP file to process
     * @param string $memoryLimit The coordinator's `memory_limit`. A worker is a separate process
     *                            that starts under `php.ini`, and `ini_set()` does not cross a
     *                            process boundary, so the task carries the value the run resolved
     */
    public function __construct(
        private AbsolutePath $filePath,
        private WorkerSettings $settings,
        private string $memoryLimit,
        private ?SourceVersionInterface $version = null,
    ) {}

    /**
     * Executes the task in the worker process.
     *
     * @param Channel<mixed, mixed> $channel Communication channel (unused)
     * @param Cancellation $cancellation Cancellation token for graceful shutdown
     *
     * @throws \Amp\CancelledException If cancellation was requested before processing started
     * @throws RuntimeException If the worker's runtime refuses the carried `memory_limit`
     *
     * @return FileProcessingResult The result of processing the file
     */
    public function run(Channel $channel, Cancellation $cancellation): FileProcessingResult
    {
        // Check for cancellation before starting work
        $cancellation->throwIfRequested();

        WorkerBootstrap::initializeWorker();
        WorkerFatalNotes::workingOnFile($this->filePath);
        try {
            $this->applyMemoryLimit();

            // Get or create FileProcessor via WorkerBootstrap
            // WorkerBootstrap caches the processor for reuse across tasks in the same worker
            $processor = WorkerBootstrap::getFileProcessor($this->settings);

            // Process the file
            $file = new SplFileInfo($this->filePath->value());

            return $processor->process($file, $this->version);
        } finally {
            WorkerFatalNotes::workingOnFile(null);
        }
    }

    private function applyMemoryLimit(): void
    {
        if (\ini_get('memory_limit') === $this->memoryLimit) {
            return;
        }

        // A limit below what the worker already uses is refused with a warning
        // as well as `false`; the `false` is what this method answers with.
        set_error_handler(static fn(): bool => true);
        try {
            $applied = ini_set('memory_limit', $this->memoryLimit);
        } finally {
            restore_error_handler();
        }

        if ($applied === false) {
            throw new RuntimeException(\sprintf(
                'The worker process could not apply memory_limit "%s" that the run resolved.',
                $this->memoryLimit,
            ));
        }
    }
}
