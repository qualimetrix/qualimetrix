<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Root;

use Qualimetrix\Core\FileTarget\FileIdentity;
use Qualimetrix\Core\FileTarget\NativeCall;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\InvalidLedger;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\LedgerInventory;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\LedgerCodec;
use Throwable;

/** One observed control name, including the facts that an inode comparison alone misses. */
final readonly class ControlFile
{
    public const string LEDGER_STAGE = '.qmx-000000000000';

    private const array SIZES = [
        'writers' => [0, 0],
        'catalog' => [0, 0],
        'state' => [1, RootState::MAX_BYTES],
        'ledger' => [1, LedgerInput::MAX_BYTES],
        self::LEDGER_STAGE => [1, LedgerInput::MAX_BYTES],
    ];

    private function __construct(
        public string $path,
        public FileIdentity $identity,
        private int $bytes,
    ) {}

    public static function inspect(RootDirectory $directory, string $name, ?FileIdentity $expected = null): self
    {
        $path = $directory->path->value() . '/' . $name;
        clearstatcache(true, $path);
        [$stat, $warning] = NativeCall::attempt(static fn() => lstat($path));
        if ($stat === false || $warning !== null) {
            throw new RootFailure(RootRefusal::Unavailable);
        }
        $identity = self::identity($stat);
        if ($identity->device !== $directory->requireIdentity()->device || $expected?->sameAs($identity) === false) {
            throw new RootFailure(RootRefusal::Unsafe);
        }
        if (!self::validSize($name, $stat['size'])) {
            throw new RootFailure(RootRefusal::Invalid);
        }

        return new self($path, $identity, $stat['size']);
    }

    private static function validSize(string $name, int $size): bool
    {
        [$min, $max] = self::SIZES[$name] ?? throw new RootFailure(RootRefusal::Invalid);

        return $size >= $min && $size <= $max;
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
        $state = $this->read(DocumentPurpose::State);

        return $state instanceof RootState ? $state : throw new RootFailure(RootRefusal::Invalid);
    }

    public function verifyInitialLedger(string $generation): void
    {
        $this->read(DocumentPurpose::InitialLedger, $generation);
    }

    public function readCatalog(string $generation): LedgerInventory
    {
        $inventory = $this->read(DocumentPurpose::Catalog, $generation);

        return $inventory instanceof LedgerInventory ? $inventory : throw new RootFailure(RootRefusal::Invalid);
    }

    private function read(DocumentPurpose $purpose, string $generation = ''): RootState|LedgerInventory
    {
        $this->verify();
        [$handle, $warning] = NativeCall::attempt(fn() => fopen($this->path, 're'));
        if ($handle === false) {
            throw new RootFailure(RootRefusal::Unavailable);
        }
        try {
            if ($warning !== null) {
                throw new RootFailure(RootRefusal::Unavailable);
            }
            $document = $this->decode($handle, $purpose, $generation);
        } finally {
            try {
                self::close($handle);
            } catch (Throwable $failure) {
                if (isset($document)) {
                    throw $failure;
                }
            }
        }

        $this->verify();

        return $document;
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
    private function decode(mixed $handle, DocumentPurpose $purpose, string $generation): RootState|LedgerInventory
    {
        $this->compare(...NativeCall::attempt(static fn() => fstat($handle)));
        if ($purpose !== DocumentPurpose::State) {
            $inventory = $this->checkLedger($handle, $generation);
            // Revision zero forces both high-water marks and all row counts to zero.
            if ($purpose === DocumentPurpose::InitialLedger && $inventory->header->revision !== 0) {
                throw new RootFailure(RootRefusal::Invalid);
            }

            return $inventory;
        }
        [$bytes, $warning] = NativeCall::attempt(static fn() => stream_get_contents($handle, RootState::MAX_BYTES + 1));
        if ($bytes === false || $warning !== null || \strlen($bytes) !== $this->bytes || !feof($handle)) {
            throw new RootFailure(RootRefusal::Unavailable);
        }
        $this->compare(...NativeCall::attempt(static fn() => fstat($handle)));
        $this->verify();

        return RootState::decode($bytes);
    }

    /** @param resource $handle */
    private function checkLedger(mixed $handle, string $generation): LedgerInventory
    {
        try {
            $inventory = LedgerCodec::decode(LedgerInput::lines($handle, $this->bytes), $generation);
        } catch (InvalidLedger) {
            $inventory = null;
        }
        // A changed identity takes precedence over a malformed document.
        $this->compare(...NativeCall::attempt(static fn() => fstat($handle)));
        $this->verify();

        return $inventory ?? throw new RootFailure(RootRefusal::Invalid);
    }
}
