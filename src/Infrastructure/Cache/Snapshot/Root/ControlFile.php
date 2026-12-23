<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Root;

use Qualimetrix\Core\FileTarget\FileIdentity;
use Qualimetrix\Core\FileTarget\NativeCall;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Bounds\LedgerLimits;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\InvalidLedger;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\LedgerCodec;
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
        if (!self::validSize($name, $stat['size'])) {
            throw new RootFailure(RootRefusal::Invalid);
        }

        return new self($path, $identity, $stat['size']);
    }

    private static function validSize(string $name, int $size): bool
    {
        return match ($name) {
            'writers', 'catalog' => $size === 0,
            'state' => $size >= 1 && $size <= 512,
            'ledger' => $size >= 1 && $size <= LedgerLimits::DOCUMENT_BYTES,
            default => false,
        };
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
        return $this->read(null) ?? throw new RootFailure(RootRefusal::Invalid);
    }

    public function verifyInitialLedger(string $generation): void
    {
        $this->read($generation);
    }

    private function read(?string $generation): ?RootState
    {
        $this->verify();
        [$handle, $warning] = NativeCall::attempt(fn() => fopen($this->path, 're'));
        if ($handle === false) {
            throw new RootFailure(RootRefusal::Unavailable);
        }
        $state = null;
        $failure = null;
        try {
            if ($warning !== null) {
                throw new RootFailure(RootRefusal::Unavailable);
            }
            $state = $this->decode($handle, $generation);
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

        $this->verify();

        return $state;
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
    private function decode(mixed $handle, ?string $generation): ?RootState
    {
        $this->compare(...NativeCall::attempt(static fn() => fstat($handle)));
        if ($generation !== null) {
            $this->checkLedger($handle, $generation);

            return null;
        }
        [$bytes, $warning] = NativeCall::attempt(static fn() => stream_get_contents($handle, 513));
        if ($bytes === false || $warning !== null || \strlen($bytes) !== $this->bytes || !feof($handle)) {
            throw new RootFailure(RootRefusal::Unavailable);
        }
        $this->compare(...NativeCall::attempt(static fn() => fstat($handle)));
        $this->verify();

        return RootState::decode($bytes);
    }

    /** @param resource $handle */
    private function checkLedger(mixed $handle, string $generation): void
    {
        try {
            $inventory = LedgerCodec::decode(LedgerInput::lines($handle, $this->bytes), $generation);
        } catch (InvalidLedger) {
            $inventory = null;
        }
        // A changed identity takes precedence over a malformed document.
        $this->compare(...NativeCall::attempt(static fn() => fstat($handle)));
        $this->verify();
        // Revision zero forces both high-water marks and all row counts to zero.
        if ($inventory?->header->revision !== 0) {
            throw new RootFailure(RootRefusal::Invalid);
        }
    }
}
