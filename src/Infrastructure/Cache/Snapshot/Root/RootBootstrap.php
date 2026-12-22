<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Root;

/** Only the process that created the managed directory may publish its controls. */
final readonly class RootBootstrap
{
    public function __construct(private RootLifetime $lifetime, private ControlAccess $access) {}

    public function initialize(RootDirectory $directory, float $deadline): RootState
    {
        if ($directory->identity !== null) {
            return $this->existing($directory, $deadline);
        }
        $created = $directory->create($this->lifetime->guard(...));
        $this->lifetime->elected();
        $this->lifetime->guard();
        $pair = $this->createPair($created);
        $this->access->acquire($pair->writers, $pair->catalog, $deadline, BarrierMode::Exclusive);
        $pair->verifyPair($this->access);
        $state = RootState::active(
            $created->identity->inode ?? throw new RootFailure(RootRefusal::Unsafe),
            $pair->writers->identity->inode,
            $pair->catalog->identity->inode,
        );
        $this->access->publish($created, 'state', $state->encode(), fn() => $pair->verifyStagedState($this->access));
        $observed = ControlSet::complete($created)->activeState($this->access);
        if ($observed->generation !== $state->generation) {
            throw new RootFailure(RootRefusal::Unsafe);
        }

        return $observed;
    }

    private function existing(RootDirectory $directory, float $deadline): RootState
    {
        $files = ControlSet::complete($directory);
        $this->access->acquire($files->writers, $files->catalog, $deadline, BarrierMode::Exclusive);

        return $files->activeState($this->access);
    }

    private function createPair(RootDirectory $directory): ControlSet
    {
        ControlSet::expect($directory, []);
        $this->access->publish($directory, 'writers', '', static fn() => ControlSet::expectStage($directory, []));
        ControlSet::expect($directory, ['writers']);
        $writers = ControlFile::inspect($directory, 'writers');
        $this->access->publish($directory, 'catalog', '', static function () use ($directory, $writers): void {
            ControlSet::expectStage($directory, ['writers']);
            $writers->verify();
        });
        $writers->verify();

        return ControlSet::pair($directory);
    }
}
