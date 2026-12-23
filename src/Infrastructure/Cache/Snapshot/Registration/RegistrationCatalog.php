<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Registration;

use Qualimetrix\Core\FileTarget\NativeCall;
use Qualimetrix\Infrastructure\Cache\Snapshot\Catalog\CatalogCheck;
use Qualimetrix\Infrastructure\Cache\Snapshot\Catalog\ProjectContents;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\LedgerInventory;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\LedgerCodec;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\ControlAccess;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\ControlFile;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\ControlSet;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootDirectory;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootFailure;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootRefusal;

/** One generation and one uninterrupted pair. Disk can lead the ledger by one physical binding. */
final readonly class RegistrationCatalog
{
    public RootDirectory $root;
    private string $generation;

    public function __construct(private ControlSet $files, private ControlAccess $access)
    {
        $this->root = $files->directory;
        $this->verifyPair();
        $this->generation = $this->files->catalogState()->generation;
    }

    public function initial(ControlFile $ledger): LedgerInventory
    {
        $inventory = $ledger->readCatalog($this->generation);
        if ($inventory->reservations !== []) {
            throw new RootFailure(RootRefusal::Incomplete);
        }
        $this->verify($ledger, $inventory, $inventory);

        return $inventory;
    }

    public function verify(ControlFile $ledger, LedgerInventory $current, LedgerInventory $physical, ?ControlFile $stage = null): void
    {
        $this->verifyPair();
        $state = $this->files->catalogState();
        $marker = ControlFile::inspect($this->root, 'state');
        $inodes = [$state->directory, $state->writers, $state->catalog, $marker->identity->inode, $ledger->identity->inode];
        $names = ['writers', 'catalog', 'ledger', 'state'];
        if ($stage !== null) {
            $inodes[] = $stage->identity->inode;
            $names[] = ControlFile::LEDGER_STAGE;
        }
        $projects = ProjectContents::registering($physical, $inodes);
        (new CatalogCheck($this->root))->verify($names, $projects, $this->access->guard(...));
        $this->slots($stage);
        $this->root->verify();
        if ($stage !== null) {
            $this->compare($stage, $physical);
        }
        $this->compare($ledger, $current);
        if ($this->files->catalogState()->generation !== $this->generation || $state->generation !== $this->generation) {
            throw new RootFailure(RootRefusal::Unsafe);
        }
        $this->verifyPair();
        $marker->verify();
        $stage?->verify();
        $ledger->verify();
        $this->access->guard();
    }

    private function verifyPair(): void
    {
        $this->access->verify($this->files->writers, $this->files->catalog);
    }

    private function slots(?ControlFile $stage): void
    {
        for ($i = 0; $i < 8; ++$i) {
            $path = $this->root->path->value() . \sprintf('/.qmx-%012x', $i);
            if ($stage?->path === $path) {
                $stage->verify();
                continue;
            }
            clearstatcache(true, $path);
            // A negative lookup is only a hint. Exclusive creation of zero is mandatory.
            if (NativeCall::attempt(static fn() => lstat($path))[0] !== false) {
                throw new RootFailure(RootRefusal::Unsafe);
            }
        }
    }

    private function compare(ControlFile $file, LedgerInventory $expected): void
    {
        $actual = $file->readCatalog($this->generation);
        if (self::digest($actual) !== self::digest($expected)) {
            throw new RootFailure(RootRefusal::Unsafe);
        }
    }

    private static function digest(LedgerInventory $inventory): string
    {
        $hash = hash_init('sha256');
        foreach (LedgerCodec::encode($inventory) as $line) {
            hash_update($hash, $line);
        }

        return hash_final($hash);
    }
}
