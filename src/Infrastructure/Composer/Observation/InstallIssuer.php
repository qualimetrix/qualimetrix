<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Composer\Observation;

use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentCaptureInterface;
use Qualimetrix\Infrastructure\Composer\ComposerAutoloadMap;
use Qualimetrix\Infrastructure\Composer\ComposerManifestReader;
use Qualimetrix\Infrastructure\Composer\Declaration\DeclaredSupertypeReader;
use Qualimetrix\Infrastructure\Composer\Declaration\InstalledExternalClassSpelling;
use Qualimetrix\Infrastructure\Composer\Declaration\Observation\DeclarationAttempts;

/** Identity checks and conditional release for one set of live readers. */
final readonly class InstallIssuer
{
    public function __construct(
        private ComposerManifestReader $manifests,
        private ComposerAutoloadMap $map,
        private DeclaredSupertypeReader $reader,
    ) {}

    public function issue(InstallInputs $inputs): DeclarationAttempts
    {
        return $this->reader->declarationAttempts($inputs->proof->budget->maxEntries(), $inputs);
    }

    public function current(InstallInputs $inputs): bool
    {
        return $this->manifests->inputs === $inputs
            && $inputs->proof->anchor === $this->map->anchor && $inputs->proof->budget->valid;
    }

    public function sharedBy(InstalledExternalClassSpelling $spelling, AssignmentCaptureInterface $policy): bool
    {
        return $spelling->uses($this->reader) && $policy->usesInstall($this->reader);
    }

    public function matchesProject(InstallInputs $inputs, object $manifest): bool
    {
        $key = $inputs->proof->projectKey();

        return $key !== null && $this->current($inputs) && $this->manifests->matchesProject($key, $manifest);
    }

    public function release(InstallInputs $inputs): void
    {
        $this->manifests->release($inputs);
        $inputs->proof->discard();
    }

    public function sentinels(InstallInputs $inputs): void
    {
        $this->map->sentinels($inputs);
    }
}
