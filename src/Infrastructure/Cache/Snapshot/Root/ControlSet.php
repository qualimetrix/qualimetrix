<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Root;

use Qualimetrix\Core\FileTarget\TemporarySibling;
use Qualimetrix\Infrastructure\Cache\Snapshot\Catalog\CatalogCheck;
use Qualimetrix\Infrastructure\Cache\Snapshot\Catalog\CatalogObservation;
use Qualimetrix\Infrastructure\Cache\Snapshot\Catalog\ProjectContents;

/** Expected names for one phase. Only the elected creator may observe a partial set. */
final readonly class ControlSet
{
    private const array PAIR = ['catalog', 'writers'];
    private const array WITH_LEDGER = ['catalog', 'ledger', 'writers'];
    private const array COMPLETE = ['catalog', 'ledger', 'state', 'writers'];

    private function __construct(
        public RootDirectory $directory,
        public ControlFile $writers,
        public ControlFile $catalog,
        private ?ControlFile $marker,
    ) {
        $prefix = $directory->path->value() . '/';
        if ($writers->path !== $prefix . 'writers' || $catalog->path !== $prefix . 'catalog'
            || ($marker !== null && $marker->path !== $prefix . 'state')) {
            throw new RootFailure(RootRefusal::Unsafe);
        }
    }

    public static function pair(RootDirectory $directory, ControlFile $writers, ControlFile $catalog): self
    {
        self::expect($directory, self::PAIR);

        $writers->verify();
        $catalog->verify();

        return new self($directory, $writers, $catalog, null);
    }

    public static function complete(RootDirectory $directory): self
    {
        self::expect($directory, self::COMPLETE);

        return self::inspectControls($directory);
    }

    private static function inspectControls(RootDirectory $directory): self
    {
        return new self(
            $directory,
            ControlFile::inspect($directory, 'writers'),
            ControlFile::inspect($directory, 'catalog'),
            ControlFile::inspect($directory, 'state'),
        );
    }

    public static function observe(RootDirectory $directory, ControlAccess $access, float $deadline): CatalogObservation
    {
        $check = new CatalogCheck($directory);
        $files = self::lockCatalog($directory, $access, $deadline);

        return self::observeLocked($files, $access, $check);
    }

    public static function lockCatalog(
        RootDirectory $directory,
        ControlAccess $access,
        float $deadline,
        BarrierMode $mode = BarrierMode::Shared,
    ): self {
        $check = new CatalogCheck($directory);
        self::requireControls($check);
        $files = self::inspectControls($directory);
        $access->acquire($files->writers, $files->catalog, $deadline, $mode);
        self::requireControls($check);

        return $files;
    }

    public function catalogState(): RootState
    {
        $state = $this->marker?->readState() ?? throw new RootFailure(RootRefusal::Incomplete);
        $this->requireActive($state);

        return $state;
    }

    private static function requireControls(CatalogCheck $check): void
    {
        $entries = $check->entries();
        foreach ($entries as $entry) {
            if (!\in_array($entry, self::COMPLETE, true) && preg_match('/\A[0-9a-f]{64}\z/', $entry) !== 1) {
                throw new RootFailure(RootRefusal::Unsafe);
            }
        }
        if (array_diff(self::COMPLETE, $entries) !== []) {
            throw new RootFailure(RootRefusal::Incomplete);
        }
    }

    private static function observeLocked(self $files, ControlAccess $access, CatalogCheck $check): CatalogObservation
    {
        $marker = $files->marker ?? throw new RootFailure(RootRefusal::Incomplete);
        $state = $marker->readState();
        $files->requireActive($state);
        $ledger = ControlFile::inspect($files->directory, 'ledger');
        $inventory = $ledger->readCatalog($state->generation);
        $projects = ProjectContents::group($inventory, [
            $state->directory, $state->writers, $state->catalog, $marker->identity->inode, $ledger->identity->inode,
        ]);
        $access->verify($files->writers, $files->catalog);
        $check->verify(self::COMPLETE, $projects, $access->guard(...));
        $files->directory->verify();
        $access->verify($files->writers, $files->catalog);
        $marker->verify();
        $ledger->verify();

        return new CatalogObservation($inventory);
    }

    public static function acquire(RootDirectory $directory, ControlAccess $access, float $deadline, BarrierMode $mode): self
    {
        if ($directory->identity === null) {
            throw new RootFailure(RootRefusal::Absent);
        }
        $files = self::complete($directory);
        $access->acquire($files->writers, $files->catalog, $deadline, $mode);

        return $files;
    }

    /** @param list<string> $expected */
    public static function expect(RootDirectory $directory, array $expected): void
    {
        $entries = $directory->entries();
        if ($entries !== $expected) {
            foreach ($entries as $entry) {
                if (!\in_array($entry, self::COMPLETE, true) && !TemporarySibling::ownsName($entry)) {
                    throw new RootFailure(RootRefusal::Unsafe);
                }
            }
            throw new RootFailure(RootRefusal::Incomplete);
        }
    }

    /** @param list<string> $expected */
    public static function expectStage(RootDirectory $directory, array $expected): void
    {
        $entries = $directory->entries();
        if ($entries !== [ControlAccess::BOOTSTRAP_STAGE, ...$expected]) {
            throw new RootFailure(RootRefusal::Unsafe);
        }
    }

    public function verifyPair(ControlAccess $access): void
    {
        self::expect($this->directory, self::PAIR);
        $access->verify($this->writers, $this->catalog);
    }

    public function verifyStagedLedger(ControlAccess $access): void
    {
        self::expectStage($this->directory, self::PAIR);
        $access->verify($this->writers, $this->catalog);
    }

    public function verifyInitialLedger(ControlAccess $access, ControlFile $ledger, string $generation): void
    {
        self::expect($this->directory, self::WITH_LEDGER);
        $access->verify($this->writers, $this->catalog);
        $ledger->verifyInitialLedger($generation);
        $access->verify($this->writers, $this->catalog);
        $ledger->verify();
    }

    public function withMarker(ControlFile $marker): self
    {
        return new self($this->directory, $this->writers, $this->catalog, $marker);
    }

    public function verifyStagedState(ControlAccess $access, ControlFile $ledger): void
    {
        self::expectStage($this->directory, self::WITH_LEDGER);
        $access->verify($this->writers, $this->catalog);
        $ledger->verify();
    }

    public function activeState(ControlAccess $access): RootState
    {
        $access->verify($this->writers, $this->catalog);
        self::expect($this->directory, self::COMPLETE);
        $state = $this->marker?->readState() ?? throw new RootFailure(RootRefusal::Incomplete);
        // A different writer can replace the ledger between catalog intervals.
        $ledger = ControlFile::inspect($this->directory, 'ledger');
        $ledger->verifyInitialLedger($state->generation);
        $access->verify($this->writers, $this->catalog);
        $this->marker->verify();
        $ledger->verify();
        $this->directory->checkIdentity();
        $this->requireActive($state);

        return $state;
    }

    private function requireActive(RootState $state): void
    {
        if ($state->directory !== $this->directory->identity?->inode
            || $state->writers !== $this->writers->identity->inode
            || $state->catalog !== $this->catalog->identity->inode) {
            throw new RootFailure(RootRefusal::Invalid);
        }
        if ($state->frozen) {
            throw new RootFailure(RootRefusal::Frozen);
        }
    }
}
