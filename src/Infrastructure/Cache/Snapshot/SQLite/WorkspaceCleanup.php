<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\SQLite;

use Throwable;

/**
 * Fatal shutdown can lose frame-local weak references before callbacks run.
 * Keep the owned files reachable independently of the workspace lease.
 */
final class WorkspaceCleanup
{
    private bool $closed = false;
    private ?WorkspaceFile $journal = null;

    public function __construct(
        private readonly WorkspaceDirectory $directory,
        public readonly WorkspaceFile $image,
    ) {}

    public function reserveJournal(): void
    {
        $this->journal ??= $this->image->journal();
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
