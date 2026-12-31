<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Parallel;

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\Parallel\Context\ContextException;
use Amp\Parallel\Context\StatusError;
use Amp\Parallel\Worker\ContextWorkerFactory;
use Amp\Parallel\Worker\ContextWorkerPool;
use Amp\Parallel\Worker\TaskFailureThrowable;
use Amp\Parallel\Worker\WorkerException;
use Amp\TimeoutCancellation;
use Closure;
use Psr\Log\LoggerInterface;
use Qualimetrix\Analysis\Run\Contract\Collection\FileProcessingResult;
use Throwable;

use function Amp\async;

final class WorkerPool
{
    private bool $closed = false;
    private ?string $subscription = null;

    private function __construct(private readonly ContextWorkerPool $pool, private readonly int $workerCount, private readonly WorkerContextFactory $contexts, private readonly WorkerNotes $notes, private readonly ?Cancellation $cancellation) {}

    public static function unavailableCapability(): ?string
    {
        $disabled = array_map(trim(...), explode(',', (string) \ini_get('disable_functions')));
        if (!\function_exists('proc_open') || \in_array('proc_open', $disabled, true)) {
            return 'proc_open';
        }
        return \PHP_OS_FAMILY !== 'Windows' && !\extension_loaded('posix') ? 'ext-posix' : null;
    }

    public static function open(int $workerCount, LoggerInterface $logger, WorkerContextFactory $contexts, WorkerNotes $notes, ?Cancellation $cancellation = null): self
    {
        set_error_handler(static function (int $level, string $message, string $file) use ($logger): bool {
            if (!str_contains(str_replace('\\', '/', $file), '/amphp/parallel/')) {
                return false;
            }
            $logger->debug('Worker pool notice: ' . $message);
            return true;
        }, \E_USER_WARNING | \E_USER_NOTICE | \E_DEPRECATED | \E_USER_DEPRECATED);
        try {
            $cancellation?->throwIfRequested();
            $workers = new self(new ContextWorkerPool($workerCount, new ContextWorkerFactory(contextFactory: $contexts)), $workerCount, $contexts, $notes, $cancellation);
            $workers->watchCancellation();
            return $workers;
        } catch (Throwable $failure) {
            if (isset($workers)) {
                $workers->abort();
            } else {
                restore_error_handler();
                $contexts->close();
            }
            throw $failure;
        }
    }

    private function watchCancellation(): void
    {
        if ($this->cancellation === null) {
            return;
        }
        $this->subscription = $this->cancellation->subscribe(function (): void {
            if (!$this->closed) {
                $this->pool->kill();
            }
        });
    }

    public function probe(WorkerProbeTask $task, WorkerRequest $request): void
    {
        $this->checkCancellation();
        $future = async(fn(): mixed => $this->pool->submit($task)->getFuture()->await());
        try {
            if ($future->await(new TimeoutCancellation(WorkerRequest::START_DEADLINE_SECONDS)) !== true) {
                throw WorkerStartFailure::failedToStart('the bootstrap probe refused the worker', '', $request);
            }
        } catch (CancelledException $failure) {
            $this->checkCancellation();
            $log = $this->contexts->startupExcerpt();
            $this->pool->kill();
            try {
                $future->await(new TimeoutCancellation(WorkerRequest::START_DEADLINE_SECONDS));
            } catch (Throwable) {
                $future->ignore();
            }
            throw WorkerStartFailure::noWorkerWithin(WorkerRequest::START_DEADLINE_SECONDS, $log, $request);
        } catch (WorkerStartFailure $failure) {
            throw $failure;
        } catch (Throwable $failure) {
            $this->checkCancellation();
            $reason = $failure instanceof TaskFailureThrowable ? $failure->getOriginalMessage() : $failure->getMessage();
            throw WorkerStartFailure::failedToStart($reason, $this->contexts->startupExcerpt(), $request);
        }
        $this->checkCancellation();
    }

    private function checkCancellation(): void
    {
        $this->cancellation?->throwIfRequested();
    }

    /** @return Closure(): FileProcessingResult */
    public function submit(FileProcessingTask $task): Closure
    {
        $refusal = new WorkerException('No worker accepted the task.');
        for ($attempt = 0; $attempt <= $this->workerCount; ++$attempt) {
            $this->checkCancellation();
            try {
                $execution = $this->pool->submit($task);
                $this->checkCancellation();
                return function () use ($execution): FileProcessingResult {
                    $this->checkCancellation();
                    $result = $execution->getFuture()->await();
                    $this->checkCancellation();
                    return $result;
                };
            } catch (WorkerException $refused) {
                $refusal = $refused;
            }
        }
        return static fn(): never => throw $refusal;
    }

    public function startupFailure(Throwable $failure): ?WorkerStartFailure
    {
        $this->checkCancellation();
        if ($failure instanceof CancelledException) {
            throw $failure;
        }
        if ($failure instanceof WorkerStartFailure) {
            return $failure;
        }
        return !$this->pool->isRunning() && ($failure instanceof StatusError || $failure instanceof ContextException || $failure instanceof WorkerException) ? $this->contexts->failure() : null;
    }

    public function failureMessage(Throwable $failure, string $file): string
    {
        if ($failure instanceof TaskFailureThrowable) {
            return $failure->getOriginalMessage();
        }
        if (!$failure instanceof ContextException && !$failure instanceof WorkerException) {
            return $failure->getMessage();
        }
        if ($failure instanceof WorkerPhpFailure) {
            return \sprintf('%s (worker file %s, memory_limit="%s").', $failure->diagnostic, $file, (string) \ini_get('memory_limit'));
        }
        return $this->notes->deathFor($file) ?? \sprintf('The worker process handling this file died (%s). Workers run with memory_limit "%s"; raise --memory-limit or memory_limit in qmx.yaml.', $failure->getMessage(), (string) \ini_get('memory_limit'));
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        try {
            if ($this->subscription !== null) {
                $this->cancellation?->unsubscribe($this->subscription);
            }
            try {
                if ($this->pool->isRunning() && $this->cancellation?->isRequested() !== true) {
                    $this->pool->shutdown();
                } else {
                    $this->pool->kill();
                }
            } finally {
                // A worker can finish connecting while the pool is being stopped.
                try {
                    $this->contexts->awaitStarts();
                } catch (CancelledException) {
                    $this->notes->diagnostic('Timed out waiting for worker startup cleanup.');
                }
                $this->pool->kill();
            }
        } finally {
            try {
                $this->contexts->close();
            } finally {
                restore_error_handler();
            }
        }
    }

    public function abort(): void
    {
        if ($this->closed) {
            return;
        }
        try {
            $this->pool->kill();
        } finally {
            $this->close();
        }
    }
}
