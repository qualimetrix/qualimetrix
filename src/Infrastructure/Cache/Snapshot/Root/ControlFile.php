<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Root;

use Qualimetrix\Core\FileTarget\FileIdentity;
use Qualimetrix\Core\FileTarget\NativeCall;
use Throwable;

/** One observed control name, including the facts that an inode comparison alone misses. */
final readonly class ControlFile
{
    private function __construct(
        public string $path,
        public FileIdentity $identity,
        private int $bytes,
    ) {}

    public static function inspect(RootDirectory $directory, string $name): self
    {
        $path = $directory->path->value() . '/' . $name;
        clearstatcache(true, $path);
        [$stat, $warning] = NativeCall::attempt(static fn() => lstat($path));
        if ($stat === false || $warning !== null) {
            throw new RootFailure(RootRefusal::Unavailable);
        }
        $identity = self::identity($stat);
        if ($identity->device !== $directory->identity?->device) {
            throw new RootFailure(RootRefusal::Unsafe);
        }
        if ($name === 'state' ? ($stat['size'] < 1 || $stat['size'] > 512) : $stat['size'] !== 0) {
            throw new RootFailure(RootRefusal::Invalid);
        }

        return new self($path, $identity, $stat['size']);
    }

    /** @param array<string|int, int> $stat */
    private static function identity(array $stat): FileIdentity
    {
        $identity = FileIdentity::ofRegularFile($stat);
        if ($identity === null || $stat['uid'] !== posix_geteuid() || ($stat['mode'] & 07777) !== 0600 || $stat['nlink'] !== 1) {
            throw new RootFailure(RootRefusal::Unsafe);
        }

        return $identity;
    }

    public function verify(): void
    {
        clearstatcache(true, $this->path);
        [$stat, $warning] = NativeCall::attempt(fn() => lstat($this->path));
        $this->compare($stat, $warning);
    }

    /** @param array<string|int, int>|false $stat */
    private function compare(array|false $stat, ?string $warning): void
    {
        if ($stat === false || $warning !== null || !$this->identity->sameAs(self::identity($stat)) || $stat['size'] !== $this->bytes) {
            throw new RootFailure(RootRefusal::Unsafe);
        }
    }

    public function readState(): RootState
    {
        $this->verify();
        [$handle, $warning] = NativeCall::attempt(fn() => fopen($this->path, 're'));
        if ($handle === false) {
            throw new RootFailure(RootRefusal::Unavailable);
        }
        $failure = null;
        try {
            if ($warning !== null) {
                throw new RootFailure(RootRefusal::Unavailable);
            }
            $state = $this->decode($handle);
        } catch (Throwable $error) {
            $failure = $error;
        }
        try {
            self::close($handle);
        } catch (Throwable $error) {
            $failure ??= $error;
        }

        if ($failure !== null) {
            throw $failure;
        }

        return $state ?? throw new RootFailure(RootRefusal::Invalid);
    }

    /** @param resource $handle */
    private static function close(mixed $handle): void
    {
        [$closed, $warning] = NativeCall::attempt(static fn() => fclose($handle));
        if (!$closed || $warning !== null) {
            throw new RootFailure(RootRefusal::Unavailable);
        }
    }

    /** @param resource $handle */
    private function decode(mixed $handle): RootState
    {
        $this->compare(...NativeCall::attempt(static fn() => fstat($handle)));
        [$bytes, $warning] = NativeCall::attempt(static fn() => stream_get_contents($handle, 513));
        if ($bytes === false || $warning !== null || \strlen($bytes) !== $this->bytes || !feof($handle)) {
            throw new RootFailure(RootRefusal::Unavailable);
        }
        $this->compare(...NativeCall::attempt(static fn() => fstat($handle)));
        $this->verify();

        return RootState::decode($bytes);
    }
}
