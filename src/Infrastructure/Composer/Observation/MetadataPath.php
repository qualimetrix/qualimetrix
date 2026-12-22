<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Composer\Observation;

/** A locator hit establishes presence but leaves the first fingerprint outstanding. */
final class MetadataPath
{
    private int $charged = 0;
    private ?int $length = null;
    private ?string $digest = null;

    public private(set) bool $pending;

    public function __construct(private readonly MetadataPresence $first)
    {
        $this->pending = $first === MetadataPresence::LocatorHit;
    }

    public function agreesOnPresence(MetadataPresence $presence): bool
    {
        if ($presence !== MetadataPresence::LocatorHit) {
            $this->pending = false;
        }

        return $this->first->present() === $presence->present();
    }

    public function admit(InstallBudget $budget, int $length): bool
    {
        if (!$budget->sentinel(max(0, $length - $this->charged))) {
            return false;
        }
        $this->charged = max($this->charged, $length);

        return true;
    }

    public function agrees(InstallBudget $budget, int $length, string $digest): bool
    {
        if ($this->digest === null) {
            if (!$budget->reserve(0, \strlen($digest))) {
                return false;
            }
            $this->length = $length;
            $this->digest = $digest;
        }

        return $this->first->present() && $this->length === $length && $this->digest === $digest;
    }
}
