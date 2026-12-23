<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Root;

use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\LedgerCodec;

/** Only the process that created the managed directory may publish its controls. */
final readonly class RootBootstrap
{
    public function __construct(private RootLifetime $lifetime, private ControlAccess $access) {}

    public function initialize(RootDirectory $directory, float $deadline): RootState
    {
        if ($directory->identity !== null) {
            return $this->existing($directory, $deadline);
        }
        $created = $this->lifetime->create($directory);
        $this->lifetime->guard();
        $pair = $this->createPair($created);
        $this->access->acquire($pair->writers, $pair->catalog, $deadline, BarrierMode::Exclusive);
        $pair->verifyPair($this->access);
        $state = RootState::active(
            $created->identity->inode ?? throw new RootFailure(RootRefusal::Unsafe),
            $pair->writers->identity->inode,
            $pair->catalog->identity->inode,
        );
        $image = LedgerCodec::initial($state->generation);
        $ledger = $this->access->publish($created, 'ledger', $image, fn() => $pair->verifyStagedLedger($this->access));
        $pair->verifyInitialLedger($this->access, $ledger, $state->generation);

        return $this->activate($pair, $ledger, $state);
    }

    private function activate(ControlSet $pair, ControlFile $ledger, RootState $state): RootState
    {
        $marker = $this->access->publish($pair->directory, 'state', $state->encode(), fn() => $pair->verifyStagedState($this->access, $ledger));
        $observed = $pair->withMarker($marker)->activeState($this->access);
        $ledger->verify();
        if ($observed->generation !== $state->generation) {
            throw new RootFailure(RootRefusal::Unsafe);
        }

        return $observed;
    }

    private function existing(RootDirectory $directory, float $deadline): RootState
    {
        $files = ControlSet::complete($directory);
        $this->access->acquire($files->writers, $files->catalog, $deadline, BarrierMode::Shared);

        return $files->activeState($this->access);
    }

    private function createPair(RootDirectory $directory): ControlSet
    {
        ControlSet::expect($directory, []);
        $writers = $this->access->publish($directory, 'writers', '', static fn() => ControlSet::expectStage($directory, []));
        ControlSet::expect($directory, ['writers']);
        $writers->verify();
        $catalog = $this->access->publish($directory, 'catalog', '', static function () use ($directory, $writers): void {
            ControlSet::expectStage($directory, ['writers']);
            $writers->verify();
        });

        return ControlSet::pair($directory, $writers, $catalog);
    }
}
