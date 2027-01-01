<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Configuration;

use Qualimetrix\Analysis\Configuration\Contract\ConfigurationDocument;
use Qualimetrix\Analysis\ProjectManifest\Contract\ComposerManifestFacts;
use Qualimetrix\Analysis\ProjectManifest\Contract\ManifestReadState;
use Qualimetrix\Analysis\Run\Contract\Configuration\AutoloadDevPolicy;
use Qualimetrix\Analysis\Run\Contract\Configuration\PathsAuthorship;
use Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeReason;
use Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeReasonKind;
use Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeState;
use Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeUniverse;
use Qualimetrix\Analysis\Run\Contract\Configuration\ProjectSourceSelection;
use Qualimetrix\Core\Path\AbsolutePath;

/** Interprets the captured Composer universe under the selected autoload policy. */
final readonly class ManifestScopeEvidence
{
    public function __construct(public ComposerManifestFacts $facts, private AutoloadDevPolicy $autoloadDev) {}

    /** @return list<string> */
    public function installedSources(?ConfigurationDocument $document): array
    {
        return $document === null ? [] : InstalledConfigurationSources::of($document, $this->facts);
    }

    /** @return list<string> */
    public function targets(): array
    {
        return $this->autoloadDev->projectTargets($this->facts->productionTargets(), $this->facts->developmentTargets()) ?? [];
    }

    /**
     * @param list<array{target: string, directory: string}> $pruned
     *
     * @return list<ProjectScopeReason>
     */
    public function sourceReasons(array $pruned): array
    {
        $issues = $this->autoloadDev === AutoloadDevPolicy::Include ? $this->facts->allScopeIssues() : $this->facts->productionScopeIssues();
        $reasons = array_map(ProjectScopeReason::mainManifest(...), $issues);
        foreach ($pruned as $target) {
            $reasons[] = new ProjectScopeReason(ProjectScopeReasonKind::PrunedTarget, $target);
        }

        return $reasons;
    }

    /**
     * @param list<string> $targets
     * @param list<string> $reachable
     */
    public function refuseUnavailable(array $targets, array $reachable, PathsAuthorship $authorship): void
    {
        ProjectScopeDefaults::refuseUnavailable($this->facts, $targets, $reachable, $this->autoloadDev, $authorship);
    }

    /**
     * @param list<string> $reachable
     * @param list<ProjectScopeReason> $reasons
     */
    public function addUniverseReason(array $reachable, array &$reasons): void
    {
        if ($this->damaged()) {
            $reasons[] = new ProjectScopeReason(ProjectScopeReasonKind::IncompleteUniverse, ['source' => 'composer.json']);
        } elseif ($reachable === []) {
            $reasons[] = new ProjectScopeReason(ProjectScopeReasonKind::NoDeclaredCode, ['source' => 'composer.json']);
        }
    }

    public function hasDeclaredNamespaces(): bool
    {
        return $this->facts->state === ManifestReadState::Read && $this->facts->psr4Roots() !== [];
    }

    /** Preserve the historical declaration flag for other audits. */
    public function projectSelection(ProjectScopeUniverse $universe, ProjectSourceSelection $selection): ProjectSourceSelection
    {
        if (!$selection->coversProject || ProjectScopePaths::supportsProjectProof($universe, $this->mappedDirectories())) {
            return $selection;
        }

        return new ProjectSourceSelection($selection->paths, $selection->changed, additive: $selection->additive);
    }

    /** @return array<string, true> Selected PSR-4 locations, independent of other autoload mechanisms. */
    private function mappedDirectories(): array
    {
        $roots = $this->autoloadDev === AutoloadDevPolicy::Include ? $this->facts->psr4Roots() : $this->facts->production->psr4Roots();
        $mapped = [];
        foreach ($roots as $locations) {
            foreach ($locations as $location) {
                $mapped[$location] = true;
            }
        }
        return $mapped;
    }

    /**
     * Missing targets are already absent from the denominator. When none is left,
     * a part of the project has nothing to be compared with, so it covers nothing.
     *
     * @param list<AbsolutePath> $paths
     */
    public function initialState(ProjectScopeUniverse $universe, array $paths): ProjectScopeState
    {
        $damaged = $this->damaged();
        if ($damaged || $universe->denominator === []) {
            if ($universe->containsProjectRoot($paths) && (!$damaged || $universe->pathsAuthored)) {
                return ProjectScopeState::Unknown;
            }

            return ProjectScopeState::Unmeasured;
        }

        return $universe->uncoveredBy($paths) === [] ? ProjectScopeState::Covered : ProjectScopeState::Narrowed;
    }

    private function damaged(): bool
    {
        return !ProjectScopeDefaults::selectedComplete($this->facts, $this->autoloadDev) && $this->facts->state !== ManifestReadState::Absent;
    }
}
