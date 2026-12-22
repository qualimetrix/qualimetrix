<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Root;

/** The original controls remain authoritative across every subsequent catalog acquisition. */
final readonly class CatalogInterval
{
    public RootState $initial;

    public function __construct(private ControlSet $files, private ControlAccess $access)
    {
        $this->initial = $files->activeState($access);
    }

    public function join(float $deadline): void
    {
        $this->verifyBarrier();
        $this->access->acquireCatalog($this->files->catalog, $deadline);
        $this->verifyPair();
    }

    public function verifyBarrier(): void
    {
        $this->files->directory->verify();
        $this->access->verifyBarrier($this->files->writers);
    }

    public function verifyPair(): void
    {
        if ($this->files->activeState($this->access)->generation !== $this->initial->generation) {
            throw new RootFailure(RootRefusal::Unsafe);
        }
    }
}
