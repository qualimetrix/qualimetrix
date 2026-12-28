<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\SQLite;

use Closure;
use Qualimetrix\Core\FileTarget\NativeCall;
use Qualimetrix\Core\FileTarget\Publication\HeldTarget;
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
        private int $ceiling,
    ) {}

    private function __clone() {}

    private static function memoryCeiling(): int
    {
        $limit = ini_parse_quantity((string) \ini_get('memory_limit'));
        $start = memory_get_usage(true);
        $available = $limit > 0 ? $limit - $start : \PHP_INT_MAX;

        return $start + min(self::MAX_BYTES, $available - max(8_388_608, intdiv($available, 4)));
    }

    /** @param (Closure(Closure(): void): (Closure(): void))|null $registerExhaustion */
    public static function create(string $projectRoot, ?Closure $registerExhaustion = null): self
    {
        $ceiling = self::memoryCeiling();
        self::checkMemory($ceiling);
        $directory = WorkspaceDirectory::create($projectRoot);
        try {
            $image = WorkspaceFile::database($directory);
        } catch (Throwable $failure) {
            $directory->remove();
            throw $failure;
        }
        $cleanup = new WorkspaceCleanup($directory, $image);
        $workspace = new self($cleanup, $ceiling);
        try {
            $workspace->checkSize(0);
            $workspace->unregister = $registerExhaustion?->__invoke($cleanup->release(...));

            return $workspace;
        } catch (Throwable $failure) {
            $workspace->release();
            throw $failure;
        }
    }

    /** The analysis result now occupies the heap. Reserve a quarter of remaining space for readback. */
    public function startValidation(): void
    {
        if ($this->started || $this->cleanup->journal() === null || $this->checkSize() === 0) {
            throw new RuntimeException('Expected a new committed snapshot image.');
        }
        $this->started = true;
        $this->ceiling = self::memoryCeiling();
        self::checkMemory($this->ceiling);
    }

    /** Open SQLite only after extraction, or as the sole writer on a new image. */
    public function path(): string
    {
        self::checkMemory($this->ceiling);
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
        self::checkMemory($this->ceiling);
        $this->checkSize(0);
        if ($this->started) {
            throw new RuntimeException('Snapshot image extraction already attempted.');
        }
        $this->started = true;
        $this->incomplete = true;
        $total = 0;
        foreach ($chunks as $chunk) {
            self::checkMemory($this->ceiling);
            if ($this->cleanup->closed() || $this->cleanup->image->size() !== $total || \strlen($chunk) > self::MAX_BYTES - $total) {
                throw new RuntimeException('Closed, changed or oversized snapshot image.');
            }
            $total += \strlen($chunk);
            HeldTarget::writeToStream($this->cleanup->image->handle, $chunk, 'snapshot image');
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
        $handle = $this->cleanup->image->handle;
        for ($offset = 0; $offset < $size; $offset += 65_536) {
            self::checkMemory($this->ceiling);
            $length = min(65_536, $size - $offset);
            [$chunk, $warning] = NativeCall::attempt(static fn() => stream_get_contents($handle, $length, $offset));
            if ($chunk === false || $warning !== null || \strlen($chunk) !== $length) {
                throw new RuntimeException('Cannot read snapshot image.');
            }
            yield $chunk;
            $this->checkSize($size);
        }
    }

    private static function checkMemory(int $ceiling): void
    {
        if (memory_get_usage(true) >= $ceiling) {
            throw new RuntimeException('Insufficient memory for snapshot image.');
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
