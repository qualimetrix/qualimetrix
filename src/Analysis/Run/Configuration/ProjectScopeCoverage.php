<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Configuration;

use InvalidArgumentException;
use Qualimetrix\Analysis\Configuration\Contract\ConfigurationDocument;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\ProjectManifest\Contract\ComposerManifestReaderInterface;
use Qualimetrix\Analysis\Run\Contract\Configuration\AutoloadDevPolicy;
use Qualimetrix\Analysis\Run\Contract\Configuration\PathsAuthorship;
use Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeMeasurement;
use Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeUniverse;
use Qualimetrix\Analysis\Run\Contract\Configuration\ProjectSourceSelection;
use Qualimetrix\Analysis\Run\Contract\Configuration\RunConfiguration;
use Qualimetrix\Analysis\Run\Observation\Admission\ObservationBudget;
use Qualimetrix\Core\Path\AbsolutePath;

/** Measures the selected code universe once; subsequent Git narrowing uses its captured denominator. */
final readonly class ProjectScopeCoverage
{
    public function __construct(private ComposerManifestReaderInterface $composerReader) {}

    /**
     * @param list<AbsolutePath>|ProjectSourceSelection $analyzedPaths
     * @param ConfigurationDocument|null $document the configuration the run resolved; without it no
     *                                             source is established as installed
     */
    public function measure(AbsolutePath $projectRoot, array|ProjectSourceSelection $analyzedPaths, AutoloadDevPolicy $autoloadDev, PathsAuthorship $authorship, ?ConfigurationDocument $document = null): ProjectScopeMeasurement
    {
        $paths = \is_array($analyzedPaths) ? $analyzedPaths : $analyzedPaths->paths;
        $manifestFacts = $this->composerReader->read($projectRoot);
        $evidence = new ManifestScopeEvidence($manifestFacts, $autoloadDev);
        [$universe] = self::universe($projectRoot, $paths, $authorship, $evidence);
        $uncovered = $universe->uncoveredBy($paths);

        return new ProjectScopeMeasurement(
            $universe,
            \is_array($analyzedPaths) ? $paths : $evidence->projectSelection($universe, $analyzedPaths),
            $evidence->initialState($universe, $paths),
            $uncovered,
            installedConfigurationSources: $evidence->installedSources($document),
        );
    }

    /** @param array{maxEntries:int, maxBytes:int}|null $limits */
    public static function matches(RunConfiguration $run, ?array $limits = null): bool
    {
        $admission = $limits === null ? null : self::admitRecheck($run, ...$limits);
        if ($limits !== null && $admission === null) {
            return false;
        }
        try {
            return self::recheck($run, $admission);
        } catch (ConfigurationRefusal|InvalidArgumentException) {
            return false;
        }
    }

    private static function recheck(RunConfiguration $run, ?UniverseAdmission $admission): bool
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
        [$current, $reachable] = self::universe($run->projectRoot, $run->paths, $original->pathsAuthorship(), $evidence);

        return ($original->pathsAuthored || ProjectScopePaths::matchesDefaults($run->projectRoot, $run->paths, $reachable, $admission))
            && self::pathFacts($current) === self::pathFacts($original);
    }

    private static function admitRecheck(RunConfiguration $run, int $maxEntries, int $maxBytes): ?UniverseAdmission
    {
        // Even a readable project can declare targets outside the permitted tree.
        if ((string) \ini_get('open_basedir') !== '') {
            return null;
        }
        $budget = new ObservationBudget($maxEntries, $maxBytes);
        $admission = new UniverseAdmission($budget);
        $scope = $run->projectScope;
        $root = $run->projectRoot->value();
        if (!self::inventory($scope, $budget) || !$admission->resolution($root)) {
            return null;
        }
        foreach ($run->paths as $path) {
            if (!$admission->resolution($path->value())) {
                return null;
            }
        }

        return $admission->reconstruction($scope->universe, $root) ? $admission : null;
    }

    public static function admits(ProjectScopeMeasurement $scope, int $maxEntries, int $maxBytes): bool
    {
        $budget = new ObservationBudget($maxEntries, $maxBytes);
        // Roster admission covers the identical judgement and its installed sources.
        // ValueScopeJudgement also stores a root, a path list and a merged PSR-4 map.
        return self::inventory($scope, $budget)
            && $budget->row($scope->universe->projectRoot->value())
            && $budget->fields($scope->paths)
            && (new UniverseAdmission($budget))->derivedMap($scope->universe)
            && $scope->hasConsistentInstalledSources();
    }

    private static function inventory(ProjectScopeMeasurement $scope, ObservationBudget $budget): bool
    {
        foreach ($scope->reasonEntries() as $reason) {
            if (!$budget->row() || !$budget->fields($reason->data)) {
                return false;
            }
        }

        return $budget->fields([$scope->paths, $scope->uncoveredRoots])
            && (new UniverseAdmission($budget))->fits($scope->universe);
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
