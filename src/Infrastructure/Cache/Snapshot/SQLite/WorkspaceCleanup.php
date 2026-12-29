<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\SQLite;

use Closure;
use RuntimeException;
use Throwable;

/**
 * Fatal shutdown can lose frame-local weak references before callbacks run.
 * Keep the owned files reachable independently of the workspace lease.
 */
final class WorkspaceCleanup
{
    private bool $closed = false;
    private ?WorkspaceFile $journal = null;
    private readonly WorkspaceDirectory $directory;
    public readonly WorkspaceFile $image;

    public function __construct(string $projectRoot)
    {
        $this->directory = WorkspaceDirectory::create($projectRoot);
        try {
            $this->image = WorkspaceFile::database($this->directory);
        } catch (Throwable $failure) {
            $this->directory->remove();
            throw $failure;
        }
    }

    public function reserveJournal(): void
    {
        if ($this->journal === null) {
            self::protect(function (): void {
                $this->journal = $this->image->journal();
            });
        }
    }

    public function journal(): ?WorkspaceFile
    {
        return $this->journal;
    }

    public function closed(): bool
    {
        return $this->closed;
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        self::protect($this->removeFiles(...));
    }

    /** @param Closure(): void $transfer One short ownership change, including registration. */
    public static function protect(Closure $transfer): void
    {
        // A handler can throw after the kernel changes the mask but before
        // PHP returns the result. The output argument already holds the old mask.
        $previous = null;
        try {
            if (\function_exists('pcntl_sigprocmask') && pcntl_sigprocmask(\SIG_BLOCK, [\SIGINT, \SIGTERM], $previous)) {
                $transfer();

                return;
            }
        } finally {
            if ($previous !== null && !pcntl_sigprocmask(\SIG_SETMASK, $previous)) {
                throw new RuntimeException('Cannot restore the signal mask after a snapshot workspace operation.');
            }
        }
        // Re-enabling async delivery alone leaves queued signals pending.
        if (!\function_exists('pcntl_signal_dispatch') || !\function_exists('pcntl_async_signals') || !pcntl_async_signals()) {
            $transfer();

            return;
        }
        try {
            pcntl_async_signals(false);
            $transfer();
        } finally {
            pcntl_async_signals(true);
            pcntl_signal_dispatch();
        }
    }

    private function removeFiles(): void
    {
        $this->closed = true;
        $first = null;
        foreach ([$this->journal, $this->image, $this->directory] as $entry) {
            try {
                $entry?->remove();
            } catch (Throwable $failure) {
                $first ??= $failure;
            }
        }
        if ($first !== null) {
            throw $first;
        }
    }

    public function release(): void
    {
        try {
            $this->close();
        } catch (Throwable) {
            // Exhaustion cleanup is best effort.
            return;
        }
    }
}
