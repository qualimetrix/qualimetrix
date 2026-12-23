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
        self::reacquire($this->files, $this->access, $deadline);
        $this->verifyPair();
    }

    public function verifyBarrier(): void
    {
        self::checkBarrier($this->files, $this->access);
    }

    /** Each owner still has to verify its own marker and ledger after acquisition. */
    public static function reacquire(ControlSet $files, ControlAccess $access, float $deadline): void
    {
        self::checkBarrier($files, $access);
        $access->acquireCatalog($files->catalog, $deadline);
    }

    public static function checkBarrier(ControlSet $files, ControlAccess $access): void
    {
        $files->directory->verify();
        $access->verifyBarrier($files->writers);
    }

    public function verifyPair(): void
    {
        if ($this->files->activeState($this->access)->generation !== $this->initial->generation) {
            throw new RootFailure(RootRefusal::Unsafe);
        }
    }
}
