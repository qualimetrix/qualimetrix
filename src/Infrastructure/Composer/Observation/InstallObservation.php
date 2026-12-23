<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Composer\Observation;

use Closure;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallEvidence;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallLimits;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallObservationInterface;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallSessionInterface;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Composer\ComposerAutoloadMap;
use Qualimetrix\Infrastructure\Composer\ComposerManifestReader;
use Qualimetrix\Infrastructure\Composer\Declaration\DeclaredSupertypeReader;
use Qualimetrix\Infrastructure\Composer\Declaration\Observation\DeclarationObservationUnavailable;

final readonly class InstallObservation implements InstallObservationInterface
{
    public function __construct(
        private ComposerManifestReader $manifests,
        private ComposerAutoloadMap $map,
        private DeclaredSupertypeReader $reader,
    ) {}

    public function open(InstallLimits $limits, ?Closure $protect = null): ?InstallSessionInterface
    {
        if (!InstallInputs::canObservePaths()) {
            return null;
        }
        $inputs = new InstallInputs(new InstallProof(new InstallBudget($limits), $protect));
        if (!$this->reader->uses($this->map) || !$this->map->uses($this->manifests) || !$this->manifests->observe($inputs)) {
            return null;
        }

        return new InstallSession(new InstallIssuer($this->manifests, $this->map, $this->reader), $inputs);
    }

    /**
     * Rebuild the placement index independently of the configured run and its directory cache.
     *
     * @param list<string> $analysedPaths
     * @param list<array{string, ?string}> $graphQuestions
     */
    public function matches(
        string $projectRoot,
        array $analysedPaths,
        InstallEvidence $install,
        array $graphQuestions,
        InstallLimits $limits,
        ?Closure $protect = null,
    ): ?bool {
        if (!$install->reusable) {
            return false;
        }
        if (!InstallInputs::canObservePaths()) {
            return null;
        }
        $budget = new InstallBudget($limits);
        $inputs = new InstallInputs(new InstallProof($budget, $protect), true);
        try {
            $budget->require(\count($analysedPaths), \strlen($projectRoot));
            if (($install->metadata['project'] ?? null) !== [[$projectRoot, $analysedPaths]]) {
                return false;
            }
            $map = $this->liveMap(AbsolutePath::fromString($projectRoot), $analysedPaths, $inputs);
            $reader = new DeclaredSupertypeReader($map);
            $attempts = $reader->declarationAttempts($limits->maxEntries, $inputs);
            if (!InstallQuestions::matchAnswers($attempts, $install, $graphQuestions)) {
                return false;
            }
            $map->sentinels($inputs);
            $budget->require(0, 0);

            return InstallFreshness::sameInputs($install, $inputs->proof);
        } catch (DeclarationObservationUnavailable) {
            return InstallFreshness::interrupted($install, $inputs->proof);
        }
    }

    /** @param list<string> $paths */
    private function liveMap(AbsolutePath $root, array $paths, InstallInputs $inputs): ComposerAutoloadMap
    {
        clearstatcache(true);
        $manifests = new ComposerManifestReader();
        $manifests->beginInvocation();
        if (!$manifests->observe($inputs)) {
            throw new DeclarationObservationUnavailable();
        }
        $manifests->read($root);
        $map = $this->map->fresh($manifests);
        $map->pointAt($root->value(), $paths);
        if ($inputs->proof->anchor !== $map->anchor) {
            throw new DeclarationObservationUnavailable();
        }

        return $map;
    }
}
