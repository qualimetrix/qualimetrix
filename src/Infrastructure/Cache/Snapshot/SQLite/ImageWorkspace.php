<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\SQLite;

use Closure;
use RuntimeException;
use Throwable;

final class ImageWorkspace
{
    private const int MAX_BYTES = 536_870_912;

    private ?Closure $unregister = null;
    private bool $started = false;
    private bool $incomplete = false;

    private function __construct(
        private readonly WorkspaceCleanup $cleanup,
        public private(set) int $ceiling,
    ) {}

    private function __clone() {}

    /** @param (Closure(Closure(): void): (Closure(): void))|null $registerExhaustion */
    public static function create(string $projectRoot, ?Closure $registerExhaustion = null, ?int $ceiling = null): self
    {
        $ceiling ??= ImageBudget::ceiling();
        ImageBudget::check($ceiling);
        $workspace = null;
        try {
            // Assign the owner before delivery resumes: a queued signal can throw on restore.
            WorkspaceCleanup::protect(static function () use (&$workspace, $projectRoot, $ceiling): void {
                $workspace = new self(new WorkspaceCleanup($projectRoot), $ceiling);
            });
            \assert($workspace instanceof self);
            $workspace->checkSize(0);
            $workspace->unregister = $registerExhaustion?->__invoke($workspace->cleanup->release(...));

            return $workspace;
        } catch (Throwable $failure) {
            $workspace?->release();
            throw $failure;
        }
    }

    /** The analysis result now occupies the heap. Reserve a quarter of remaining space for readback. */
    public function startValidation(): int
    {
        $length = $this->checkSize();
        if ($this->started || $this->cleanup->journal() === null || $length === 0) {
            throw new RuntimeException('Expected a new committed snapshot image.');
        }
        $this->started = true;
        $this->ceiling = ImageBudget::ceiling();
        ImageBudget::check($this->ceiling);

        return $length;
    }

    /** Open SQLite only after extraction, or as the sole writer on a new image. */
    public function path(): string
    {
        ImageBudget::check($this->ceiling);
        $size = $this->checkSize();
        if ($size === 0 && !$this->started) {
            $this->cleanup->reserveJournal();
        }
        $this->cleanup->image->checkContents($this->cleanup->journal());
        $this->checkSize($size);

        return $this->cleanup->image->path->value();
    }

    /** @param iterable<string> $chunks */
    public function write(iterable $chunks): void
    {
        ImageBudget::check($this->ceiling);
        $this->checkSize(0);
        if ($this->started) {
            throw new RuntimeException('Snapshot image extraction already attempted.');
        }
        $this->started = true;
        $this->incomplete = true;
        $total = 0;
        foreach ($chunks as $chunk) {
            ImageBudget::check($this->ceiling);
            if ($this->cleanup->closed() || $this->cleanup->image->size() !== $total || \strlen($chunk) > self::MAX_BYTES - $total) {
                throw new RuntimeException('Closed, changed or oversized snapshot image.');
            }
            $total += \strlen($chunk);
            $this->cleanup->image->write($chunk);
        }
        $this->incomplete = false;
        try {
            $this->checkSize($total);
        } catch (Throwable $failure) {
            $this->incomplete = true;
            throw $failure;
        }
    }

    /**
     * The caller must close SQLite before streaming the image.
     *
     * @return iterable<string>
     */
    public function chunks(): iterable
    {
        $size = $this->checkSize();
        $this->cleanup->image->checkContents($this->cleanup->journal());
        for ($offset = 0; $offset < $size; $offset += 65_536) {
            ImageBudget::check($this->ceiling);
            yield $this->cleanup->image->read($offset, min(65_536, $size - $offset));
            $this->checkSize($size);
        }
    }

    private function checkSize(?int $expected = null): int
    {
        if ($this->cleanup->closed() || $this->incomplete) {
            throw new RuntimeException('Closed or incomplete snapshot workspace.');
        }
        $size = $this->cleanup->image->size();
        if ($size < 0 || $size > self::MAX_BYTES || ($expected !== null && $expected !== $size)) {
            throw new RuntimeException('Unexpected snapshot image size.');
        }

        return $size;
    }

    public function close(): void
    {
        $unregister = $this->unregister;
        $this->unregister = null;
        try {
            $this->cleanup->close();
        } finally {
            $unregister?->__invoke();
        }
    }

    /** Best effort when an operation has already failed. */
    public function release(): void
    {
        try {
            $this->close();
        } catch (Throwable) {
            // Only explicit close can report uncertain cleanup.
            return;
        }
    }

    public function __destruct()
    {
        $this->release();
    }
}
