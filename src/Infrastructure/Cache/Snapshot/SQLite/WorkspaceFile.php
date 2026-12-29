<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\SQLite;

use Qualimetrix\Core\FileTarget\FileIdentity;
use Qualimetrix\Core\FileTarget\FileTargetFailure;
use Qualimetrix\Core\FileTarget\NativeCall;
use Qualimetrix\Core\FileTarget\Publication\HeldTarget;
use Qualimetrix\Core\FileTarget\TemporarySibling;
use Qualimetrix\Core\Path\AbsolutePath;
use RuntimeException;

/** Hold the inode until cleanup, including while SQLite has the pathname. */
final readonly class WorkspaceFile
{
    /** @param resource $handle */
    private function __construct(
        private WorkspaceDirectory $directory,
        public AbsolutePath $path,
        private mixed $handle,
    ) {}

    public static function database(WorkspaceDirectory $directory): self
    {
        $directory->check();
        try {
            $file = TemporarySibling::create($directory->path);
        } catch (FileTargetFailure) {
            throw new RuntimeException('Cannot create private snapshot image.');
        }

        return new self($directory, $file->path(), $file->takeHandle());
    }

    public function write(string $chunk): void
    {
        try {
            HeldTarget::writeToStream($this->handle, $chunk, 'snapshot image');
        } catch (FileTargetFailure) {
            throw new RuntimeException('Cannot write private snapshot image.');
        }
    }

    public function read(int $offset, int $length): string
    {
        [$chunk, $warning] = NativeCall::attempt(fn() => stream_get_contents($this->handle, $length, $offset));
        if ($chunk === false || $warning !== null || \strlen($chunk) !== $length) {
            throw new RuntimeException('Cannot read snapshot image.');
        }

        return $chunk;
    }

    /** Reserve the rollback journal before a single DELETE-mode transaction. */
    public function journal(): self
    {
        $path = AbsolutePath::fromString($this->path->value() . '-journal');
        $mask = umask();
        try {
            umask($mask | 0077);
            [$handle] = NativeCall::attempt(static fn() => fopen($path->value(), 'x+e'));
        } finally {
            umask($mask);
        }
        if ($handle === false) {
            throw new RuntimeException('Cannot reserve snapshot journal.');
        }

        return new self($this->directory, $path, $handle);
    }

    public function checkContents(?self $journal): void
    {
        $path = $this->directory->path->value();
        [$entries, $warning] = NativeCall::attempt(static function () use ($path) {
            $directory = opendir($path);
            if ($directory === false) {
                return false;
            }
            try {
                $entries = [];
                while (($entry = readdir($directory)) !== false) {
                    $entries[] = $entry;
                    if (\count($entries) > 4) {
                        return false;
                    }
                }

                return $entries;
            } finally {
                closedir($directory);
            }
        });
        if ($entries === false || $warning !== null) {
            throw new RuntimeException('Cannot inspect snapshot workspace.');
        }
        $other = array_diff($entries, ['.', '..', basename($this->path->value())]);
        if ($other === []) {
            return;
        }
        if ($journal === null || array_values($other) !== [basename($journal->path->value())] || $journal->size() !== 0) {
            throw new RuntimeException('Unexpected snapshot workspace contents.');
        }
    }

    public function size(): int
    {
        $stat = $this->held();
        $this->checkName($stat);
        if (($stat['mode'] & 07777) !== 0600 || $stat['uid'] !== $this->directory->uid || $stat['nlink'] !== 1) {
            throw new RuntimeException('Expected a private snapshot image.');
        }

        return $stat['size'];
    }

    /** @return array<int|string, int> */
    private function held(): array
    {
        $this->directory->check();
        [$stat, $warning] = NativeCall::attempt(fn() => fstat($this->handle));
        if ($stat === false || $warning !== null) {
            throw new RuntimeException('Cannot inspect snapshot workspace file.');
        }

        return $stat;
    }

    /** @param array<int|string, int> $stat */
    private function checkName(array $stat): void
    {
        $path = $this->path->value();
        clearstatcache(true, $path);
        [$name, $warning] = NativeCall::attempt(static fn() => lstat($path));
        if ($warning !== null || FileIdentity::ofRegularFile($name)?->sameAs(FileIdentity::fromStat($stat)) !== true) {
            throw new RuntimeException('Snapshot workspace file changed.');
        }
    }

    public function remove(): void
    {
        try {
            $stat = $this->held();
            // SQLite normally unlinks its rollback journal on commit or rollback.
            if ($stat['nlink'] !== 0) {
                $this->checkName($stat);
                [$removed] = NativeCall::attempt(fn() => unlink($this->path->value()));
                if (!$removed) {
                    throw new RuntimeException('Cannot remove snapshot workspace file.');
                }
            }
        } finally {
            fclose($this->handle);
        }
    }
}
