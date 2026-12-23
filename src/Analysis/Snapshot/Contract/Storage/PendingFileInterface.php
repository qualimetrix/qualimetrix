<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Contract\Storage;

use Closure;

interface PendingFileInterface
{
    /** @param iterable<string> $chunks */
    public function append(iterable $chunks): void;

    /**
     * Seal outside the lock, allocate publication order and link exclusively under it.
     *
     * @param iterable<string> $chunks
     * @param Closure(): void $checkCancellation
     */
    public function publish(iterable $chunks, string $suffix, Closure $checkCancellation): void;

    /** @return 'pending'|'attempting'|'committed' Remains available after discard. */
    public function publicationState(): string;

    public function discard(): void;
}
