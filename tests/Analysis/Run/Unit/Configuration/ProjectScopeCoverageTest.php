<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Run\Unit\Configuration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\RemovedCodeNamespaces;
use Qualimetrix\Analysis\Run\Configuration\ProjectScopeCoverage;
use Qualimetrix\Analysis\Run\Configuration\ProjectScopeDefaults;
use Qualimetrix\Analysis\Run\Configuration\ProjectScopePaths;
use Qualimetrix\Analysis\Run\Contract\Configuration\AutoloadDevPolicy;
use Qualimetrix\Analysis\Run\Contract\Configuration\GeneratedFilePolicy;
use Qualimetrix\Analysis\Run\Contract\Configuration\PathsAuthorship;
use Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeMeasurement;
use Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeState;
use Qualimetrix\Analysis\Run\Contract\Configuration\RunConfiguration;
use Qualimetrix\Analysis\Run\Contract\Discovery\DiscoveredProjectFiles;
use Qualimetrix\Analysis\Run\Discovery\Scope\ScopeFacts;
use Qualimetrix\Analysis\Run\Discovery\Selection\CandidateSelection;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Pattern\NamespacePattern;
use Qualimetrix\Core\Pattern\PathPattern;
use Qualimetrix\Core\Pattern\SelectorDefinition;
use Qualimetrix\Core\Pattern\SelectorKind;
use Qualimetrix\Infrastructure\Composer\ComposerManifestReader;

/**
 * The verdict a scope-conditioned channel reads before it speaks.
 *
 * The message the console builds from the same answer is proved by
 * {@see \Qualimetrix\Tests\Infrastructure\Console\Unit\ScopeWarningCheckerTest}.
 *
 * **Every target these fixtures declare exists on disk.** A declared path that
 * does not resolve is skipped by the measurement, which opens the gate — so a
 * fixture with a phantom target would let a silent case pass for a reason that
 * has nothing to do with the answer under test.
 */
#[CoversClass(ProjectScopeCoverage::class)]
#[CoversClass(ProjectScopeDefaults::class)]
#[CoversClass(ProjectScopePaths::class)]
final class ProjectScopeCoverageTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/qmx_project_scope_' . bin2hex(random_bytes(6));

        foreach (['src', 'lib', 'legacy', 'stubs'] as $directory) {
            mkdir($this->tempDir . '/' . $directory, 0o755, true);
        }

        file_put_contents($this->tempDir . '/src/helpers.php', "<?php\n");
        file_put_contents($this->tempDir . '/stubs/helpers.php', "<?php\n");
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->tempDir));
    }

    #[Test]
    public function itRechecksTheOrderedLexicalDefaultsOfTheCapturedManifest(): void
    {
        mkdir($this->tempDir . '/vendor');
        symlink('src', $this->tempDir . '/alias');
        $this->writeManifest([
            'autoload' => ['classmap' => ['vendor', 'lib/../src', 'legacy']],
            'autoload-dev' => ['classmap' => ['legacy', 'stubs']],
        ]);
        $production = $this->runWithPaths(['src', 'legacy']);
        self::assertTrue(ProjectScopeCoverage::matches($production));
        self::assertTrue(ProjectScopeCoverage::matches($this->runWithPaths(['src', 'legacy', 'stubs'], AutoloadDevPolicy::Include)));
        self::assertFalse(ProjectScopeCoverage::matches($this->runWithPaths(['src', 'legacy'], AutoloadDevPolicy::Include)));
        self::assertFalse(ProjectScopeCoverage::matches($this->runWithPaths(['src', 'legacy', 'stubs'])));
        self::assertFalse(ProjectScopeCoverage::matches($this->runWithPaths(['alias', 'legacy'])));
        self::assertFalse(ProjectScopeCoverage::matches($this->runWithPaths(['legacy', 'src'])));
        self::assertTrue(ProjectScopeCoverage::matches($this->runWithPaths(['legacy', 'src'], origin: PathsAuthorship::Authored)));
        unlink($this->tempDir . '/composer.json');
        self::assertTrue(ProjectScopeCoverage::matches($production));
    }

    /** @param list<string> $paths */
    private function runWithPaths(array $paths, AutoloadDevPolicy $policy = AutoloadDevPolicy::Exclude, PathsAuthorship $origin = PathsAuthorship::Inferred): RunConfiguration
    {
        [$root, $selected] = $this->configuration($paths, $policy);
        $scope = $this->coverage()->measure($root, $selected, $policy, $origin);

        return new RunConfiguration([], $root, GeneratedFilePolicy::Exclude, $scope, [], $policy);
    }

    #[Test]
    public function itTreatsInvalidLexicalNormalizationDuringReconstructionAsDisagreement(): void
    {
        $invalid = str_repeat('../', substr_count($this->tempDir, '/') + 1) . 'outside';
        $this->writeManifest([
            'autoload' => ['classmap' => ['src']],
            'autoload-dev' => ['classmap' => [$invalid]],
        ]);
        $production = $this->runWithPaths(['src']);
        self::assertSame([$invalid], $production->projectScope->universe->manifestFacts->developmentTargets());
        self::assertTrue(ProjectScopeCoverage::matches($production));
        $changed = new RunConfiguration([], $production->projectRoot, GeneratedFilePolicy::Exclude, $production->projectScope, [], AutoloadDevPolicy::Include);
        self::assertFalse(ProjectScopeCoverage::matches($changed));
    }

    #[Test]
    public function itFundsEachLexicalComparisonFromTheRemainingReconstructionAllowance(): void
    {
        $this->writeManifest(['autoload' => ['classmap' => ['lib/../src', 'legacy']]]);
        $inferred = $this->runWithPaths(['src', 'legacy']);
        $authored = $this->runWithPaths(['src', 'legacy'], origin: PathsAuthorship::Authored);
        $limits = ['maxEntries' => 10000, 'maxBytes' => 1000000];
        foreach (['maxEntries', 'maxBytes'] as $key) {
            $low = 0;
            $high = $limits[$key];
            while ($low + 1 < $high) {
                $mid = intdiv($low + $high, 2);
                if (ProjectScopeCoverage::matches($authored, [$key => $mid] + $limits)) {
                    $high = $mid;
                } else {
                    $low = $mid;
                }
            }
            self::assertTrue(ProjectScopeCoverage::matches($authored, [$key => $high] + $limits));
            $cost = 0;
            foreach (['lib/../src', 'legacy'] as $target) {
                $joined = $this->tempDir . '/' . $target;
                $cost += $key === 'maxBytes' ? 5 * \strlen($joined) : 2 * (substr_count($joined, '/') + 1) + 1;
            }
            self::assertFalse(ProjectScopeCoverage::matches($inferred, [$key => $high + $cost - 1] + $limits));
            self::assertTrue(ProjectScopeCoverage::matches($inferred, [$key => $high + $cost] + $limits));
        }
    }

    #[Test]
    public function itRequiresTheWorkingRootWhenNoDefaultTargetsRemainUnderThePolicy(): void
    {
        $this->writeManifest(['autoload-dev' => ['classmap' => ['stubs']]]);
        $root = AbsolutePath::fromString($this->tempDir);
        $dev = AbsolutePath::fromString($this->tempDir . '/stubs');
        $policy = AutoloadDevPolicy::Exclude;
        foreach ([$root, $dev] as $choice) {
            $scope = $this->coverage()->measure($root, [$choice], $policy, PathsAuthorship::Inferred);
            $run = new RunConfiguration([], $root, GeneratedFilePolicy::Exclude, $scope, [], $policy);
            self::assertSame($choice === $root, ProjectScopeCoverage::matches($run, ['maxEntries' => 1000, 'maxBytes' => 100000]));
        }
    }

    #[Test]
    public function itKeepsMetadataAndExcludedDevelopmentDamageOutOfTheProductionVerdict(): void
    {
        $this->writeManifest(['name' => false, 'autoload' => ['files' => ['src/A.php']], 'autoload-dev' => ['files' => [false]]]);
        file_put_contents($this->tempDir . '/src/A.php', '<?php');
        $root = AbsolutePath::fromString($this->tempDir);
        $paths = [AbsolutePath::fromString($this->tempDir . '/src')];
        $coverage = $this->coverage();
        $production = $coverage->measure($root, $paths, AutoloadDevPolicy::Exclude, \Qualimetrix\Analysis\Run\Contract\Configuration\PathsAuthorship::Inferred);
        self::assertSame(ProjectScopeState::Covered, $production->state());
        self::assertSame([], $production->universe->reasons);
        self::assertSame(ProjectScopeState::Unmeasured, $coverage->measure($root, $paths, AutoloadDevPolicy::Include, \Qualimetrix\Analysis\Run\Contract\Configuration\PathsAuthorship::Inferred)->state());
    }

    #[Test]
    public function itKeepsAuthoredRootDistinctFromPartialDefaultsWithTheSamePaths(): void
    {
        $this->writeManifest(['autoload' => ['psr-4' => ['Good\\' => '', 'Bad\\' => false]]]);
        $root = AbsolutePath::fromString($this->tempDir);
        $coverage = $this->coverage();
        $defaults = $coverage->measure($root, [$root], AutoloadDevPolicy::Exclude, \Qualimetrix\Analysis\Run\Contract\Configuration\PathsAuthorship::Inferred);
        $authored = $coverage->measure($root, [$root], AutoloadDevPolicy::Exclude, \Qualimetrix\Analysis\Run\Contract\Configuration\PathsAuthorship::Authored);
        self::assertSame(ProjectScopeState::Unmeasured, $defaults->state());
        self::assertSame(ProjectScopeState::Unknown, $authored->state());
        self::assertFalse($defaults->universe->pathsAuthored);
        self::assertTrue($authored->universe->pathsAuthored);
        self::assertNotEmpty($defaults->universe->reasons);
        $narrowed = ($defaults)->narrowTo([$root]);
        self::assertFalse($narrowed->state()->coversProjectScope());
        self::assertSame($defaults->universe->reasons, $narrowed->universe->reasons);
        self::assertSame($defaults->universe->denominator, $narrowed->universe->denominator);
    }

    #[Test]
    public function itNarrowsTheCapturedUniverseWithoutReadingTheManifestAgain(): void
    {
        $this->writeComposerJson(['src', 'lib']);
        $root = AbsolutePath::fromString($this->tempDir);
        $initial = $this->coverage()->measure($root, [$root], AutoloadDevPolicy::Exclude, \Qualimetrix\Analysis\Run\Contract\Configuration\PathsAuthorship::Authored);
        unlink($this->tempDir . '/composer.json');
        $final = ($initial)->narrowTo([AbsolutePath::fromString($this->tempDir . '/src')]);
        self::assertSame(ProjectScopeState::Narrowed, $final->state());
        self::assertSame(['lib'], $final->uncoveredRoots);
        self::assertSame($initial->universe, $final->universe);
        self::assertSame($initial->universe->denominator, $final->universe->denominator);
        self::assertSame($initial->universe->reasons, $final->universe->reasons);
        $wider = $final->narrowTo([$root]);
        self::assertFalse($wider->state()->coversProjectScope());
        self::assertSame($initial->universe, $wider->universe);
    }

    #[Test]
    public function itCapturesOneValueJudgementFromTheOriginalManifestAndFinalPaths(): void
    {
        mkdir($this->tempDir . '/tests');
        $this->writeManifest([
            'autoload' => ['psr-4' => ['Fixture\\' => 'src/']],
            'autoload-dev' => ['psr-4' => ['Fixture\\Tests\\' => 'tests/']],
        ]);
        $root = AbsolutePath::fromString($this->tempDir);
        $source = $root->joinRelative(RelativePath::fromString('src'));
        $reader = new ComposerManifestReader();
        $initial = (new ProjectScopeCoverage($reader))->measure(
            $root,
            [$root],
            AutoloadDevPolicy::Exclude,
            \Qualimetrix\Analysis\Run\Contract\Configuration\PathsAuthorship::Authored,
        );

        unlink($this->tempDir . '/composer.json');
        self::assertSame(
            \Qualimetrix\Analysis\ProjectManifest\Contract\ManifestReadState::Absent,
            (new ComposerManifestReader())->read($root)->state,
        );
        $measured = $initial->narrowTo([$source])->withDiscoveredFiles(
            new DiscoveredProjectFiles([], [], [], [], [], new ScopeFacts([], [], [], false, removedCode: RemovedCodeNamespaces::none()), CandidateSelection::unavailable(0)),
        );
        $valueScope = $measured->valueScopeJudgement();

        self::assertSame($initial->universe->manifestFacts, $measured->universe->manifestFacts);
        self::assertSame($valueScope, $measured->valueScopeJudgement());
        self::assertFalse($valueScope->judgesNamespaceValue(new NamespacePattern(new SelectorDefinition(SelectorKind::Exact, 'Fixture\\Tests\\Gone'))));
        self::assertTrue($valueScope->judgesNamespaceValue(new NamespacePattern(new SelectorDefinition(SelectorKind::Exact, 'Fixture\\Gone'))));
        self::assertFalse($valueScope->judgesPathValue(new PathPattern(new SelectorDefinition(SelectorKind::Subtree, 'tests/Gone'))));
        self::assertTrue($valueScope->judgesPathValue(new PathPattern(new SelectorDefinition(SelectorKind::Subtree, 'src/Gone'))));
    }

    #[Test]
    public function itPublishesDeclaredAutoloadTargetsInsteadOfEveryMissingFile(): void
    {
        $this->writeManifest(['autoload' => ['psr-4' => ['Fixture\\' => 'src/']]]);
        $root = AbsolutePath::fromString($this->tempDir);
        $selection = [$root->joinRelative(RelativePath::fromString('src/Sub'))];
        $measurement = $this->coverage()->measure(
            $root,
            $selection,
            AutoloadDevPolicy::Exclude,
            \Qualimetrix\Analysis\Run\Contract\Configuration\PathsAuthorship::Authored,
        );
        $missing = [];
        for ($index = 0; $index < 300; ++$index) {
            $missing[] = RelativePath::fromString('src/Other/Class' . $index . '.php');
        }
        $measured = $measurement->withDiscoveredFiles(new DiscoveredProjectFiles([], [], [], [], [], new ScopeFacts($missing, [], [], false), CandidateSelection::unavailable(0)));
        self::assertSame(ProjectScopeState::Narrowed, $measured->state());
        self::assertSame(['src'], $measured->uncoveredRoots);
    }

    #[Test]
    public function itCoversTheProjectWhenEveryProductionAutoloadRootIsAnalysed(): void
    {
        $this->writeComposerJson(['src/', 'lib/']);

        self::assertTrue($this->measure($this->configuration(['src', 'lib']))->state()->coversProjectScope());
    }

    /**
     * The case the precondition exists for: the caller checked one directory
     * of a larger project, so a configured value that binds outside it binds
     * nowhere in this run — through no fault of the configuration.
     */
    #[Test]
    public function itDoesNotCoverTheProjectWhenAnAutoloadRootIsOutsideTheRun(): void
    {
        $this->writeComposerJson(['src/', 'lib/']);

        $configuration = $this->configuration(['src']);

        $measurement = $this->measure($configuration);

        self::assertFalse($measurement->state()->coversProjectScope());
        self::assertSame(['lib'], $measurement->uncoveredRoots);
    }

    /**
     * A manifest declaring production code through
     * `classmap`, `psr-0` or `files` used to be unjudgeable, which silenced
     * every scope-conditioned channel on 51 of the 125 packages in
     * `benchmarks/vendor` — a cure inert on half of real projects, and
     * invisibly so. Those sections are ordinary path targets now, measured
     * exactly like a PSR-4 root.
     *
     * @param array<string, mixed> $manifest
     * @param list<string> $paths
     */
    #[Test]
    #[DataProvider('provideManifestsWhoseTargetsTheRunCovers')]
    public function itMeasuresEveryProductionSectionAgainstTheRun(array $manifest, array $paths): void
    {
        $this->writeManifest($manifest);

        self::assertTrue($this->measure($this->configuration($paths))->state()->coversProjectScope());
    }

    /** @return iterable<string, array{array<string, mixed>, list<string>}> */
    public static function provideManifestsWhoseTargetsTheRunCovers(): iterable
    {
        yield 'a classmap-only project is measured, not refused' => [
            ['autoload' => ['classmap' => ['src/', 'lib/']]],
            ['src', 'lib'],
        ];

        yield 'a psr-0 root is a root like any other' => [
            ['autoload' => ['psr-0' => ['Legacy_' => 'legacy/']]],
            ['legacy'],
        ];

        yield 'a files entry inside an analysed directory is covered' => [
            ['autoload' => ['psr-4' => ['Fixture\\' => 'src/'], 'files' => ['src/helpers.php']]],
            ['src'],
        ];

        yield 'a files entry named by the run itself is covered' => [
            ['autoload' => ['psr-4' => ['Fixture\\' => 'src/'], 'files' => ['stubs/helpers.php']]],
            ['src', 'stubs/helpers.php'],
        ];
    }

    /**
     * The other half of the same pair: the sections are measured, so a target
     * of theirs the run never looked at narrows the run exactly as an
     * unanalysed PSR-4 root does — and it is named in the warning, which the
     * previous answer could not do.
     *
     * @param array<string, mixed> $manifest
     * @param list<string> $expectedUncovered
     */
    #[Test]
    #[DataProvider('provideManifestsWithATargetOutsideTheRun')]
    public function itNamesTheProductionTargetTheRunDidNotAnalyse(array $manifest, array $expectedUncovered): void
    {
        $this->writeManifest($manifest);

        $configuration = $this->configuration(['src']);

        $measurement = $this->measure($configuration);

        self::assertFalse($measurement->state()->coversProjectScope());
        self::assertSame($expectedUncovered, $measurement->uncoveredRoots);
    }

    /** @return iterable<string, array{array<string, mixed>, list<string>}> */
    public static function provideManifestsWithATargetOutsideTheRun(): iterable
    {
        yield 'a files entry outside the analysed paths' => [
            ['autoload' => ['psr-4' => ['Fixture\\' => 'src/'], 'files' => ['stubs/helpers.php']]],
            ['stubs/helpers.php'],
        ];

        yield 'a classmap directory beside an analysed psr-4 root' => [
            ['autoload' => ['psr-4' => ['Fixture\\' => 'src/'], 'classmap' => ['legacy/']]],
            ['legacy'],
        ];

        yield 'a psr-0 root beside an analysed psr-4 root' => [
            ['autoload' => ['psr-4' => ['Fixture\\' => 'src/'], 'psr-0' => ['Legacy_' => 'legacy/']]],
            ['legacy'],
        ];

        yield 'a classmap-only project checked by one of its two entries' => [
            ['autoload' => ['classmap' => ['src/', 'lib/']]],
            ['lib'],
        ];
    }

    /** @param ?string $manifest raw `composer.json` content, or null for no manifest at all */
    #[Test]
    #[DataProvider('provideManifestsThatDeclareNoProductionAutoload')]
    public function itWithholdsSubsetJudgementWhenTheManifestDeclaresNoUsableUniverse(?string $manifest): void
    {
        if ($manifest !== null) {
            file_put_contents($this->tempDir . '/composer.json', $manifest);
        }

        $configuration = $this->configuration(['src']);

        $measurement = $this->measure($configuration);

        self::assertFalse($measurement->state()->coversProjectScope());
        self::assertSame([], $measurement->uncoveredRoots);
        self::assertSame(ProjectScopeState::Unmeasured, $measurement->state());
        foreach ($measurement->universe->reasons as $reason) {
            if (isset($reason->data['source'])) {
                self::assertSame('composer.json', $reason->data['source']);
            }
        }
    }

    #[Test]
    public function itLeavesOneMissingDirectoryOutOfTheComparison(): void
    {
        $this->writeComposerJson(['src/', 'gone/']);

        self::assertSame(ProjectScopeState::Covered, $this->measure($this->configuration(['src']))->state());
        self::assertSame(ProjectScopeState::Narrowed, $this->measure($this->configuration(['lib']))->state());
    }

    /** Covered and Narrowed are told apart by the uncovered list, Unknown by the manifest. */
    #[Test]
    public function itNamesTheStateOfARunWhoseManifestWasRead(): void
    {
        $this->writeComposerJson(['src/', 'lib/']);

        self::assertSame(ProjectScopeState::Covered, $this->measure($this->configuration(['src', 'lib']))->state());

        $measurement = $this->measure($this->configuration(['src']));
        self::assertSame(ProjectScopeState::Narrowed, $measurement->state());
        self::assertFalse($measurement->state()->coversProjectScope());
    }

    /** @return iterable<string, array{?string}> */
    public static function provideManifestsThatDeclareNoProductionAutoload(): iterable
    {
        yield 'no composer.json at all' => [null];
        yield 'a composer.json that does not parse' => ['{ "autoload": { "psr-4": '];
        yield 'a manifest with no autoload section' => ['{"name":"acme/demo"}'];
        yield 'production sections that are all empty' => ['{"autoload":{"classmap":[],"files":[]}}'];
        yield 'every declared directory is missing' => ['{"autoload":{"psr-4":{"Fixture\\\\":"gone/"}}}'];
        yield 'only a dev section' => ['{"autoload-dev":{"psr-4":{"Fixture\\\\Tests\\\\":"tests/"}}}'];
    }

    /**
     * The opposite error the fix must not introduce, in the three shapes that
     * would produce it. Closing the gate on any of these silences every
     * scope-conditioned channel on an ordinary project — including this
     * repository, whose own manifest carries an `autoload-dev.classmap`.
     *
     * @param array<string, mixed> $autoload the whole manifest
     */
    #[Test]
    #[DataProvider('provideManifestsWhoseExtraSectionAddsNoTarget')]
    public function itStillCoversTheProjectWhenTheExtraSectionAddsNoProductionTarget(array $autoload): void
    {
        $this->writeManifest($autoload);

        self::assertTrue($this->measure($this->configuration(['src', 'lib']))->state()->coversProjectScope());
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function provideManifestsWhoseExtraSectionAddsNoTarget(): iterable
    {
        $psr4 = ['psr-4' => ['Fixture\\N0\\' => 'src/', 'Fixture\\N1\\' => 'lib/']];

        yield 'a dev classmap is test code, outside the denominator by design' => [[
            'autoload' => $psr4,
            'autoload-dev' => ['psr-4' => ['Fixture\\Tests\\' => 'tests/'], 'classmap' => ['tests/Fixtures/']],
        ]];

        yield 'an empty production section declares nothing' => [[
            'autoload' => $psr4 + ['classmap' => [], 'files' => []],
        ]];

        yield 'exclude-from-classmap removes code rather than declaring it' => [[
            'autoload' => $psr4 + ['exclude-from-classmap' => ['src/Generated/']],
        ]];
    }

    /**
     * The policy that adds `autoload-dev` to a run's default paths adds it to
     * the denominator too, so a run that left test code out is named for it.
     */
    #[Test]
    public function itCountsAutoloadDevTargetsOnlyUnderAPolicyThatIncludesThem(): void
    {
        $this->writeManifest([
            'autoload' => ['psr-4' => ['Fixture\\' => 'src/']],
            'autoload-dev' => ['classmap' => ['legacy/']],
        ]);

        self::assertTrue($this->measure($this->configuration(['src']))->state()->coversProjectScope());
        self::assertSame(['legacy'], $this->measure($this->configuration(['src'], AutoloadDevPolicy::Include))->uncoveredRoots);
        self::assertTrue($this->measure($this->configuration(['src', 'legacy'], AutoloadDevPolicy::Include))->state()->coversProjectScope());
    }

    /** A manifest with only `autoload-dev` is judged once the policy counts it. */
    #[Test]
    public function itJudgesADevOnlyManifestUnderAPolicyThatIncludesIt(): void
    {
        $this->writeManifest(['autoload-dev' => ['psr-4' => ['Fixture\\Tests\\' => 'lib/']]]);

        self::assertSame([], $this->measure($this->configuration(['src']))->uncoveredRoots, 'Unreadable without the policy: nothing to name');
        self::assertSame(['lib'], $this->measure($this->configuration(['src'], AutoloadDevPolicy::Include))->uncoveredRoots);
    }

    /** @param array<string, mixed> $manifest */
    private function writeManifest(array $manifest): void
    {
        file_put_contents(
            $this->tempDir . '/composer.json',
            json_encode($manifest, \JSON_THROW_ON_ERROR),
        );
    }

    /** @param list<string> $autoloadRoots */
    private function writeComposerJson(array $autoloadRoots): void
    {
        $map = [];
        foreach ($autoloadRoots as $index => $root) {
            $map['Fixture\\N' . $index . '\\'] = $root;
        }

        $this->writeManifest(['autoload' => ['psr-4' => $map]]);
    }

    /** @param array{AbsolutePath, list<AbsolutePath>, AutoloadDevPolicy} $configuration */
    private function measure(array $configuration): ProjectScopeMeasurement
    {
        return $this->coverage()->measure($configuration[0], $configuration[1], $configuration[2], \Qualimetrix\Analysis\Run\Contract\Configuration\PathsAuthorship::Authored);
    }

    private function coverage(): ProjectScopeCoverage
    {
        return new ProjectScopeCoverage(new ComposerManifestReader());
    }

    /**
     * @param list<string> $paths
     *
     * @return array{AbsolutePath, list<AbsolutePath>, AutoloadDevPolicy}
     */
    private function configuration(array $paths, AutoloadDevPolicy $autoloadDev = AutoloadDevPolicy::Exclude): array
    {
        $root = AbsolutePath::fromString($this->tempDir);

        return [$root, array_map(static fn(string $path): AbsolutePath => $root->joinRelative(RelativePath::fromString($path)), $paths), $autoloadDev];
    }
}
