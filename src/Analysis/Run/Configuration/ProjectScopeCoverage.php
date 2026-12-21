<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Configuration;

use Qualimetrix\Analysis\Configuration\Contract\ConfigurationDocument;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\ProjectManifest\Contract\ComposerManifestReaderInterface;
use Qualimetrix\Analysis\Run\Contract\Configuration\AutoloadDevPolicy;
use Qualimetrix\Analysis\Run\Contract\Configuration\PathsAuthorship;
use Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeMeasurement;
use Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeUniverse;
use Qualimetrix\Analysis\Run\Contract\Configuration\RunConfiguration;
use Qualimetrix\Core\Path\AbsolutePath;

/** Measures the selected code universe once; subsequent Git narrowing uses its captured denominator. */
final readonly class ProjectScopeCoverage
{
    public function __construct(private ComposerManifestReaderInterface $composerReader) {}

    /**
     * @param list<AbsolutePath> $analyzedPaths
     * @param ConfigurationDocument|null $document the configuration the run resolved; without it no
     *                                             source is established as installed
     */
    public function measure(AbsolutePath $projectRoot, array $analyzedPaths, AutoloadDevPolicy $autoloadDev, PathsAuthorship $authorship, ?ConfigurationDocument $document = null): ProjectScopeMeasurement
    {
        $manifestFacts = $this->composerReader->read($projectRoot);
        $evidence = new ManifestScopeEvidence($manifestFacts, $autoloadDev);
        [$universe, $reachable] = self::universe($projectRoot, $analyzedPaths, $authorship, $evidence);
        $uncovered = $universe->uncoveredBy($analyzedPaths);

        return new ProjectScopeMeasurement(
            $universe,
            $analyzedPaths,
            $evidence->initialState($universe, $analyzedPaths, $reachable),
            $uncovered,
            installedConfigurationSources: $document === null ? [] : InstalledConfigurationSources::of($document, $manifestFacts),
        );
    }

    public static function matches(RunConfiguration $run): bool
    {
        clearstatcache(true);
        $original = $run->projectScope->universe;
        if (realpath($run->projectRoot->value()) !== $original->projectRoot->value()) {
            return false;
        }
        foreach ($run->paths as $path) {
            if (realpath($path->value()) === false) {
                return false;
            }
        }
        $evidence = new ManifestScopeEvidence($original->manifestFacts, $run->autoloadDevPolicy);
        try {
            [$current] = self::universe($run->projectRoot, $run->paths, $original->pathsAuthorship(), $evidence);
        } catch (ConfigurationRefusal) {
            return false;
        }

        return self::pathFacts($current) === self::pathFacts($original);
    }

    /** @return list<mixed> */
    private static function pathFacts(ProjectScopeUniverse $universe): array
    {
        $resolutions = [];
        foreach ($universe->pathResolutions as $row) {
            $resolutions[] = [$row['written']->value(), $row['path']->value()];
        }
        $targets = [];
        foreach ($universe->denominator as $row) {
            $targets[] = [$row['target'], $row['path']->value()];
        }
        $reasons = [];
        foreach ($universe->reasons as $reason) {
            $reasons[] = [$reason->kind, $reason->data];
        }

        return [$universe->projectRoot->value(), $resolutions, $targets, $universe->prunedTargets, $reasons, $universe->namespaceMapUsable];
    }

    /**
     * @param list<AbsolutePath> $analyzedPaths
     *
     * @return array{ProjectScopeUniverse, list<string>}
     */
    private static function universe(AbsolutePath $projectRoot, array $analyzedPaths, PathsAuthorship $authorship, ManifestScopeEvidence $evidence): array
    {
        $targets = $evidence->targets();
        [$reachable, $pruned] = ProjectScopePaths::partition($projectRoot, $targets);
        $reasons = $evidence->sourceReasons($pruned);
        $denominator = ProjectScopePaths::resolveDenominator($reachable, $projectRoot, $reasons);
        $evidence->refuseUnavailable($targets, $reachable, $authorship);
        $root = ProjectScopePaths::canonicalRoot($projectRoot);
        $evidence->addUniverseReason($reachable, $reasons);
        $universe = new ProjectScopeUniverse(
            $root,
            $authorship === PathsAuthorship::Authored,
            $denominator,
            $pruned,
            $reasons,
            $evidence->hasDeclaredNamespaces(),
            ProjectScopePaths::captureResolutions($projectRoot, $root, $analyzedPaths),
            $evidence->facts,
        );

        return [$universe, $reachable];
    }
}
