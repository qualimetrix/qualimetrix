<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Composer\Observation;

use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallLimits;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallObservationInterface;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallSessionInterface;
use Qualimetrix\Infrastructure\Composer\ComposerAutoloadMap;
use Qualimetrix\Infrastructure\Composer\ComposerManifestReader;
use Qualimetrix\Infrastructure\Composer\Declaration\DeclaredSupertypeReader;

final readonly class InstallObservation implements InstallObservationInterface
{
    public function __construct(
        private ComposerManifestReader $manifests,
        private ComposerAutoloadMap $map,
        private DeclaredSupertypeReader $reader,
    ) {}

    public function open(InstallLimits $limits): ?InstallSessionInterface
    {
        if (!InstallInputs::canObservePaths()) {
            return null;
        }
        $inputs = new InstallInputs(new InstallProof(new InstallBudget($limits)));
        if (!$this->reader->uses($this->map) || !$this->map->uses($this->manifests) || !$this->manifests->observe($inputs)) {
            return null;
        }

        return new InstallSession(new InstallIssuer($this->manifests, $this->map, $this->reader), $inputs);
    }
}
