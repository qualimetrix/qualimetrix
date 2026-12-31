<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Run\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ExcludeSelectorOutcome;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Finding\Contract\RuleExecutionInterface;
use Qualimetrix\Analysis\Finding\Contract\RuleExecutionResult;
use Qualimetrix\Analysis\Finding\Contract\Threshold\LimitWatch;
use Qualimetrix\Analysis\Policy\Inline\Contract\Directive\DirectiveEffect;
use Qualimetrix\Analysis\Policy\Inline\Contract\Directive\DirectiveSweepScope;
use Qualimetrix\Analysis\Policy\Inline\Contract\Directive\ThresholdDirectiveAuditInput;
use Qualimetrix\Analysis\Policy\Inline\Contract\Directive\ThresholdDirectiveAuditInterface;
use Qualimetrix\Analysis\Run\Configuration\ProjectScopeCoverage;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceOutcome;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceProof;
use Qualimetrix\Analysis\Run\Contract\Configuration\GeneratedFilePolicy;
use Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeMeasurement;
use Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeState;
use Qualimetrix\Analysis\Run\Contract\Configuration\RunConfiguration;
use Qualimetrix\Analysis\Run\Contract\Coverage\AnalysisCoverage;
use Qualimetrix\Analysis\Run\Contract\Coverage\AnalysisFailure;
use Qualimetrix\Analysis\Run\Contract\Coverage\AnalysisFailureKind;
use Qualimetrix\Analysis\Run\Contract\Discovery\DiscoveredProjectFiles;
use Qualimetrix\Analysis\Run\Contract\Discovery\ProjectFilesInterface;
use Qualimetrix\Analysis\Run\Contract\Observation\DeclarationAttemptsInterface;
use Qualimetrix\Analysis\Run\Discovery\EntryInspector;
use Qualimetrix\Analysis\Run\Discovery\GeneratedFileFilter;
use Qualimetrix\Analysis\Run\Discovery\Observation\ObservedProjectFilesInterface;
use Qualimetrix\Analysis\Run\Discovery\Observation\ObservedSelection;
use Qualimetrix\Analysis\Run\Discovery\Observation\SelectedCandidate;
use Qualimetrix\Analysis\Run\Discovery\Observation\SelectionChecks;
use Qualimetrix\Analysis\Run\Discovery\ProjectFiles;
use Qualimetrix\Analysis\Run\Discovery\ProjectWalk;
use Qualimetrix\Analysis\Run\Discovery\RemovedNamespaceSurvey;
use Qualimetrix\Analysis\Run\Observation\ObservedPreparation;
use Qualimetrix\Analysis\Run\Observation\Roster\RosterCapture;
use Qualimetrix\Analysis\Run\Observation\SelectionScope;
use Qualimetrix\Analysis\Run\Preparation\CollectionEvidence;
use Qualimetrix\Analysis\Run\Preparation\DiscoveryResult;
use Qualimetrix\Analysis\Run\Preparation\PreparedObservations;
use Qualimetrix\Analysis\Run\Preparation\PreparedRun;
use Qualimetrix\Analysis\Run\Preparation\PreparedSelection;
use Qualimetrix\Analysis\Run\Preparation\RunPreparation;
use Qualimetrix\Analysis\Run\Preparation\SelectionReconciliation;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Subprocess\ChildProcess;
use Qualimetrix\Tests\Infrastructure\Console\Support\PreparedAnalysis;
use Symfony\Component\Filesystem\Filesystem;
use WeakReference;

require_once \dirname(__DIR__, 4) . '/scripts/subprocess/ChildProcess.php';

#[CoversClass(PreparedSelection::class)]
#[CoversClass(PreparedObservations::class)]
#[CoversClass(SelectionReconciliation::class)]
#[CoversClass(ProjectScopeCoverage::class)]
#[CoversClass(GeneratedFilePolicy::class)]
final class PreparedSelectionTest extends TestCase
{
    private string $dir;
    private PreparedAnalysis $fixture;
    private RunPreparation $preparation;
    private ProjectFiles $files;

    protected function setUp(): void
    {
        $this->dir = realpath(sys_get_temp_dir()) . '/qmx-join-' . bin2hex(random_bytes(8));
        mkdir($this->dir . '/src', 0o700, true);
        file_put_contents($this->dir . '/src/A.php', '<?php class A {}');
        $this->files = new ProjectFiles(new ProjectWalk(new EntryInspector()), new GeneratedFileFilter());
    }

    protected function tearDown(): void
    {
        if (isset($this->fixture)) {
            $this->fixture->close();
        }
        (new Filesystem())->remove([$this->dir, $this->dir . '-outside']);
    }

    /** @param list<string> $paths */
    private function configure(array $paths = ['src'], bool $include = false): RunConfiguration
    {
        $root = AbsolutePath::fromString($this->dir);
        $this->fixture = PreparedAnalysis::start($root, array_map(fn(string $path): AbsolutePath => AbsolutePath::fromString($this->dir . '/' . $path), $paths), [
            'only_rules' => ['duplication.clone'],
            'exclude' => [['subtree' => 'unused']],
            'include_generated' => $include,
        ]);
        $preparation = $this->fixture->container()->get(RunPreparation::class);
        self::assertInstanceOf(RunPreparation::class, $preparation);
        $this->preparation = $preparation;

        return $this->fixture->prepared()->runConfiguration;
    }

    /**
     * @param list<string> $paths
     * @param array<string, mixed> $options
     * @param array<string, mixed> $config
     */
    #[Test]
    #[TestWith([[], [], [], false, true, true])]
    #[TestWith([['src'], [], [], true, false, false])]
    #[TestWith([['src', 'extra'], [], [], false, true, true])]
    #[TestWith([['extra', 'src'], [], [], false, true, true])]
    #[TestWith([['src', 'extra', 'tests'], [], [], true, false, true])]
    #[TestWith([['src', 'tests'], [], [], true, false, false])]
    #[TestWith([[], ['--include-generated' => true], [], true, false, false])]
    #[TestWith([[], ['--include-autoload-dev' => true], [], true, false, false])]
    #[TestWith([[], ['--exclude' => ['exact:extra/Client.php']], [], true, false, false])]
    #[TestWith([[], [], ['exclude' => [['exact' => 'extra/Client.php']]], false, false, true])]
    #[TestWith([[], [], ['include_autoload_dev' => true], false, false, false])]
    public function itComparesConfiguredSourcesBeyondComposer(array $paths, array $options, array $config, bool $changed, bool $complete, bool $absence): void
    {
        mkdir($this->dir . '/extra');
        mkdir($this->dir . '/tests');
        file_put_contents($this->dir . '/src/A.php', '<?php namespace App; class A {}');
        file_put_contents($this->dir . '/extra/Client.php', '<?php namespace Other; class Client { public \App\A $a; }');
        file_put_contents($this->dir . '/tests/T.php', '<?php namespace Tests; class T {}');
        file_put_contents($this->dir . '/composer.json', json_encode([
            'autoload' => ['psr-4' => ['App\\' => 'src/']],
            'autoload-dev' => ['psr-4' => ['Tests\\' => 'tests/']],
        ], \JSON_THROW_ON_ERROR));
        $root = AbsolutePath::fromString($this->dir);
        $this->fixture = PreparedAnalysis::start($root, array_map(fn(string $path): AbsolutePath => AbsolutePath::fromString($this->dir . '/' . $path), $paths), [
            'paths' => ['src', 'extra'],
            'suppress_namespaces' => [['exact' => 'Other']],
            ...$config,
        ], options: $options);
        $run = $this->fixture->prepared()->runConfiguration;
        $preparation = $this->fixture->container()->get(RunPreparation::class);
        self::assertInstanceOf(RunPreparation::class, $preparation);
        [$prepared, $measurement] = $preparation->prepare($run);
        $scope = $prepared->context->projectScope;
        self::assertSame($measurement->judgement(), $scope);
        self::assertSame($changed, $scope->projectSourcesChanged());
        self::assertSame($complete, $scope->judgesProjectMeasurement());
        self::assertSame($absence, $scope->judgesProjectAbsence() && $scope->judgesExactNamespace('Typo'));
        if (isset($config['exclude'])) {
            self::assertTrue($scope->judgesNamespaceClaims());
            self::assertFalse($scope->judgesExactNamespace('Other'));
        }
        if ($paths === ['src']) {
            self::assertTrue($scope->judgesSelectedUniverse());
            self::assertSame(1, $prepared->coverage->analyzedFilesCount());
        }
        if ($complete) {
            self::assertSame(2, $prepared->coverage->analyzedFilesCount());
            $narrow = $run->withProjectScope($run->projectScope->narrowTo([$run->paths[0]]));
            self::assertTrue($narrow->projectScope->withDiscoveredFiles($this->files->discover($narrow))->judgement()->projectSourcesChanged());
        }
    }

    #[Test]
    #[TestWith(['autoload', false])]
    #[TestWith(['autoload-dev', true])]
    #[TestWith(['autoload-dev', false])]
    public function itDistinguishesAnInaccessibleAncestorFromAStaleComposerRoot(string $section, bool $dev): void
    {
        $parent = $this->dir . '/hidden';
        mkdir($parent . '/sub', 0o700, true);
        file_put_contents($parent . '/sub/C.php', '<?php namespace Other; class C { public \App\A $a; }');
        $manifest = ['autoload' => ['psr-4' => ['App\\' => 'src']]];
        $manifest[$section]['psr-4']['Other\\'] = 'hidden/sub';
        $config = ['paths' => ['src'], 'include_autoload_dev' => $dev];
        chmod($parent, 0o000);
        try {
            clearstatcache(true);
            if (is_dir($parent . '/sub')) {
                self::markTestSkipped('The process can traverse a non-searchable directory.');
            }
            $included = $section === 'autoload' || $dev;
            self::assertSame(ProjectScopeState::Covered, $this->assertSourceProof($manifest, $config, 1, !$included));
        } finally {
            chmod($parent, 0o700);
            clearstatcache(true);
        }
        self::assertSame($included ? ProjectScopeState::Narrowed : ProjectScopeState::Covered, $this->assertSourceProof($manifest, $config, 1, !$included));
        $this->assertSourceProof($manifest, ['paths' => ['src', 'hidden/sub'], 'include_autoload_dev' => $dev], 2, true);
    }

    #[Test]
    #[TestWith(['files', 'payload.data'])]
    #[TestWith(['files', 'Client.php'])]
    #[TestWith(['classmap', 'payload.data'])]
    public function itRequiresTheDeclaredPhpLinkEvenWhenItsTargetHasAnotherExtension(string $kind, string $payload): void
    {
        file_put_contents($this->dir . '/' . $payload, '<?php namespace Other; class Client { public \App\A $a; }');
        symlink($payload, $this->dir . '/linked.php');
        $manifest = ['autoload' => ['psr-4' => ['App\\' => 'src'], $kind => ['linked.php']]];
        $state = $this->assertSourceProof($manifest, ['paths' => ['src']], 1, false);
        self::assertSame($payload === 'Client.php' ? ProjectScopeState::Narrowed : ProjectScopeState::Covered, $state);
        $this->assertSourceProof($manifest, ['paths' => ['src', 'linked.php']], 2, true);
        $this->assertSourceProof($manifest, ['include_generated' => false], 2, true);
    }

    #[Test]
    #[TestWith(['vendor/pkg', 'files', 'autoload'])]
    #[TestWith(['src/vendor/pkg', 'files', 'autoload'])]
    #[TestWith(['node_modules/pkg', 'files', 'autoload-dev'])]
    #[TestWith(['vendor/pkg', 'classmap', 'autoload'])]
    #[TestWith(['src/.git/pkg', 'classmap', 'autoload'])]
    #[TestWith(['lib/pkg', 'classmap', 'autoload'])]
    public function itRequiresAnObservedRouteForDeclaredRoots(string $directory, string $kind, string $section): void
    {
        mkdir($this->dir . '/' . $directory, 0o700, true);
        file_put_contents($this->dir . '/' . $directory . '/Consumer.php', '<?php namespace Other; class Consumer { public \App\A $a; }');
        $link = $kind === 'files' ? 'linked.php' : 'shared';
        symlink($directory . ($kind === 'files' ? '/Consumer.php' : ''), $this->dir . '/' . $link);
        $manifest = ['autoload' => ['psr-4' => ['App\\' => 'src']]];
        $manifest[$section][$kind] = [$link];
        $config = ['include_autoload_dev' => $section === 'autoload-dev'];
        $state = $this->assertSourceProof($manifest, ['paths' => ['src'], ...$config], 1, false);
        self::assertSame($directory === 'lib/pkg' ? ProjectScopeState::Narrowed : ProjectScopeState::Covered, $state);
        $this->assertSourceProof($manifest, ['paths' => ['src', $link], ...$config], 2, true);
        $this->assertSourceProof($manifest, $config, 2, true);
        $this->assertSourceProof($manifest, ['paths' => ['src', $directory], ...$config], 2, true);
    }

    #[Test]
    public function itRequiresThePhysicalSourceRegardlessOfAliasOrPublishedBasename(): void
    {
        mkdir($this->dir . '/vendor/lib', 0o700, true);
        file_put_contents($this->dir . '/vendor/lib/Consumer.php', '<?php namespace Other; class Consumer {}');
        file_put_contents($this->dir . '/src/Consumer.php', '<?php namespace App; class Consumer {}');
        symlink('vendor/lib/Consumer.php', $this->dir . '/linked.php');
        symlink('src/Consumer.php', $this->dir . '/different.php');
        $manifest = ['autoload' => ['psr-4' => ['App\\' => 'src'], 'files' => ['linked.php']]];
        $this->assertSourceProof($manifest, ['paths' => ['src', 'different.php']], 2, false);
        $this->assertSourceProof($manifest, ['paths' => ['src', 'linked.php', 'vendor/lib']], 3, true);
        $this->assertSourceProof($manifest, ['paths' => ['src', 'vendor/lib']], 3, true);
    }

    #[Test]
    public function itKeepsTheSurveyOfAnExcludedRegularFileRootSeparateFromRouteGaps(): void
    {
        file_put_contents($this->dir . '/src/C.php', '<?php namespace Other; class C {}');
        file_put_contents($this->dir . '/composer.json', json_encode([
            'autoload' => ['psr-4' => ['App\\' => 'src'], 'files' => ['src/C.php']],
        ], \JSON_THROW_ON_ERROR));
        $this->fixture = PreparedAnalysis::start(AbsolutePath::fromString($this->dir), [], [
            'paths' => ['src'],
            'exclude' => [['exact' => 'src/C.php']],
            'suppress_namespaces' => [['exact' => 'Other']],
        ]);
        $run = $this->fixture->prepared()->runConfiguration;
        $scope = $run->projectScope->withDiscoveredFiles($this->files->discover($run))->judgement();
        self::assertTrue($scope->judgesProjectAbsence());
        self::assertTrue($scope->judgesExactNamespace('Typo'));
        self::assertFalse($scope->judgesExactNamespace('Other'));
        self::assertFalse($scope->judgesProjectMeasurement());
    }

    #[Test]
    #[TestWith(['Consumer.data', false])]
    #[TestWith(['Consumer.data', true])]
    #[TestWith(['Consumer.php', false])]
    #[TestWith(['Consumer.php', true])]
    public function itUsesPreFilterIdentityForSurveyedGeneratedLinks(string $payload, bool $explicit): void
    {
        mkdir($this->dir . '/lib');
        file_put_contents($this->dir . '/lib/' . $payload, "<?php\n// @generated\nnamespace Other; class Consumer {}");
        symlink('lib/' . $payload, $this->dir . '/linked.php');
        file_put_contents($this->dir . '/composer.json', json_encode([
            'autoload' => ['psr-4' => ['App\\' => 'src'], 'files' => ['linked.php']],
        ], \JSON_THROW_ON_ERROR));
        $this->fixture = PreparedAnalysis::start(AbsolutePath::fromString($this->dir), [], [
            'suppress_namespaces' => [['exact' => 'Other'], ['exact' => 'Typo']],
            ...($explicit ? ['paths' => ['src', 'linked.php']] : []),
        ]);
        $run = $this->fixture->prepared()->runConfiguration;
        $preparation = $this->fixture->container()->get(RunPreparation::class);
        self::assertInstanceOf(RunPreparation::class, $preparation);
        [$prepared] = $preparation->prepare($run);
        self::assertSame(1, $prepared->coverage->generatedExcludedFilesCount());
        $scope = $prepared->context->projectScope;
        self::assertTrue($scope->judgesProjectAbsence());
        self::assertTrue($scope->removedCodeIsKnown());
        self::assertFalse($scope->judgesExactNamespace('Other'));
        self::assertTrue($scope->judgesExactNamespace('Typo'));
        self::assertTrue($scope->judgesNamespaceSubtree('Typo'));
        self::assertFalse($scope->judgesProjectMeasurement());

        $files = $this->files->discover($run, new RemovedNamespaceSurvey(reads: 0));
        $unknown = $run->projectScope->withDiscoveredFiles($files)->judgement();
        self::assertFalse($unknown->removedCodeIsKnown());
        self::assertFalse($unknown->judgesExactNamespace('Typo'));
        self::assertFalse($unknown->judgesNamespaceSubtree('Typo'));
        self::assertFalse($unknown->judgesProjectMeasurement());
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function itChecksOnlySelectedDevFileLinksAgainstEligibleAliases(bool $dev): void
    {
        file_put_contents($this->dir . '/src/payload.data', '<?php namespace Other; class Client { public \App\A $a; }');
        symlink('src/payload.data', $this->dir . '/linked.php');
        symlink('src/payload.data', $this->dir . '/alias.php');
        $manifest = ['autoload' => ['psr-4' => ['App\\' => 'src']], 'autoload-dev' => ['files' => ['linked.php']]];
        $this->assertSourceProof($manifest, ['paths' => ['src'], 'include_autoload_dev' => $dev], 1, !$dev);
        $this->assertSourceProof($manifest, ['paths' => ['src', 'alias.php'], 'include_autoload_dev' => $dev], 2, true);
    }

    #[Test]
    #[TestWith(['autoload', 'missing', false, false])]
    #[TestWith(['autoload-dev', 'missing', true, false])]
    #[TestWith(['autoload-dev', 'src', false, false])]
    #[TestWith(['autoload-dev', 'src', true, true])]
    #[TestWith(['autoload', 'src/A.php', false, false])]
    public function itRequiresASelectedPsrDirectoryAlongsideAClassmap(string $section, string $target, bool $dev, bool $proved): void
    {
        $manifest = ['autoload' => ['classmap' => ['src']]];
        $manifest[$section]['psr-4']['Other\\'] = $target;
        $config = ['paths' => ['src'], 'include_autoload_dev' => $dev];
        self::assertSame(ProjectScopeState::Covered, $this->assertSourceProof($manifest, $config, 1, $proved));
        $manifest['autoload']['psr-4']['App\\'] = 'src';
        $confirmed = $target !== 'missing' || (\function_exists('posix_access') && \function_exists('posix_get_last_error') && (string) \ini_get('open_basedir') === '');
        $this->assertSourceProof($manifest, $config, 1, $confirmed);
    }

    /**
     * @param array<string, mixed> $manifest
     * @param array<string, mixed> $config
     */
    private function assertSourceProof(array $manifest, array $config, int $count, bool $proved): ProjectScopeState
    {
        file_put_contents($this->dir . '/src/A.php', '<?php namespace App; class A {}');
        file_put_contents($this->dir . '/composer.json', json_encode($manifest, \JSON_THROW_ON_ERROR));
        $fixture = PreparedAnalysis::start(AbsolutePath::fromString($this->dir), [], $config);
        try {
            $preparation = $fixture->container()->get(RunPreparation::class);
            self::assertInstanceOf(RunPreparation::class, $preparation);
            [$prepared, $measurement] = $preparation->prepare($fixture->prepared()->runConfiguration);
            self::assertSame($count, $prepared->coverage->analyzedFilesCount());
            $scope = $prepared->context->projectScope;
            self::assertFalse($scope->projectSourcesChanged());
            self::assertSame($proved, $scope->judgesProjectAbsence());
            self::assertSame($proved, $scope->judgesProjectMeasurement());

            return $measurement->state();
        } finally {
            $fixture->close();
        }
    }

    /**
     * @param list<string> $paths
     * @param array<string, mixed> $options
     */
    #[Test]
    #[TestWith([[], [], false, false])]
    #[TestWith([[], ['--include-autoload-dev' => true], true, true])]
    #[TestWith([['src', 'tests'], ['--include-autoload-dev' => true], true, true])]
    #[TestWith([['src'], ['--include-autoload-dev' => true], true, false])]
    #[TestWith([['src', 'tests'], [], true, false])]
    #[TestWith([[], ['--include-autoload-dev' => true, '--exclude' => ['exact:src/A.php']], true, false])]
    #[TestWith([[], ['--include-autoload-dev' => true, '--include-generated' => true], true, false])]
    public function itJudgesAbsenceAcrossAnExpandedDevSelectionWithoutCreditingMeasurement(array $paths, array $options, bool $changed, bool $absence): void
    {
        mkdir($this->dir . '/tests');
        file_put_contents($this->dir . '/tests/T.php', '<?php namespace App\Tests; class T {}');
        file_put_contents($this->dir . '/composer.json', json_encode([
            'autoload' => ['classmap' => ['src/']],
            'autoload-dev' => ['psr-4' => ['App\\Tests\\' => 'tests/']],
        ], \JSON_THROW_ON_ERROR));
        $root = AbsolutePath::fromString($this->dir);
        $inputs = array_map(fn(string $path): AbsolutePath => AbsolutePath::fromString($this->dir . '/' . $path), $paths);
        $this->fixture = PreparedAnalysis::start($root, $inputs, ['include_generated' => false], options: $options);
        $run = $this->fixture->prepared()->runConfiguration;
        $head = 'App\Tests\Gone';
        $scope = $run->projectScope->withDiscoveredFiles($this->files->discover($run), [$head])->judgement();
        self::assertSame($changed, $scope->projectSourcesChanged());
        self::assertSame($absence, $scope->judgesProjectAbsence());
        self::assertFalse($scope->judgesProjectMeasurement());
        if ($absence) {
            self::assertNotNull($scope->namespaceHeads);
            self::assertTrue($scope->namespaceHeads['available'][$head]);
            self::assertTrue($scope->judgesExactNamespace($head));
        }
    }

    /** @param list<string> $paths */
    #[Test]
    #[TestWith(['src/Service.php', ['src'], true])]
    #[TestWith(['bootstrap/helpers.php', ['src', 'bootstrap'], true])]
    #[TestWith(['bootstrap/helpers.php', ['src'], false])]
    #[TestWith(['bootstrap/helpers.php', ['src', 'other'], false])]
    #[TestWith(['src/Service.php', ['src'], false, true])]
    #[TestWith(['bootstrap/helpers.php', ['src', 'bootstrap'], false, true])]
    #[TestWith(['src/Service.php', ['src'], false, false, true])]
    public function itAcceptsObservedComposerFilesWithoutReplacingAuthoredRoots(string $file, array $paths, bool $absence, bool $authored = false, bool $excluded = false): void
    {
        mkdir($this->dir . '/bootstrap');
        mkdir($this->dir . '/other');
        file_put_contents($this->dir . '/other/helpers.php', '<?php function unrelated() {}');
        file_put_contents($this->dir . '/' . $file, '<?php function helper() {}');
        file_put_contents($this->dir . '/composer.json', json_encode([
            'autoload' => ['psr-4' => ['App\\' => 'src/'], 'files' => [$file]],
        ], \JSON_THROW_ON_ERROR));
        $inputs = array_map(fn(string $path): AbsolutePath => AbsolutePath::fromString($this->dir . '/' . $path), $paths);
        $this->fixture = PreparedAnalysis::start(AbsolutePath::fromString($this->dir), $inputs, [
            'exclude' => [$excluded ? ['exact' => $file] : ['subtree' => 'gone-dir']],
            'suppress_namespaces' => [['exact' => 'App\Absent']],
            ...($authored ? ['paths' => ['src', $file]] : []),
        ]);
        $preparation = $this->fixture->container()->get(RunPreparation::class);
        self::assertInstanceOf(RunPreparation::class, $preparation);
        [$prepared] = $preparation->prepare($this->fixture->prepared()->runConfiguration);
        $scope = $prepared->context->projectScope;
        self::assertSame($absence, $scope->judgesProjectAbsence());
        self::assertTrue($scope->projectSourcesChanged());
        self::assertFalse($scope->judgesProjectMeasurement());
        if ($excluded) {
            self::assertTrue($scope->removedCodeIsKnown());
            self::assertTrue($scope->judgesExactNamespace('App\Absent'));
        }
        if ($absence) {
            self::assertTrue($scope->judgesExactNamespace('App\Absent'));
            self::assertTrue($scope->judgesNamespaceSubtree('App\Absent'));
        }
    }

    /** @param list<string> $paths */
    #[Test]
    #[TestWith([['src'], false])]
    #[TestWith([['src', 'alias.php'], true])]
    #[TestWith([['src', 'other.php'], false])]
    public function itRequiresTheInferredFileToWinThroughItsPhysicalRoute(array $paths, bool $absence): void
    {
        mkdir($this->dir . '/src/vendor');
        file_put_contents($this->dir . '/src/vendor/C.php', '<?php namespace Other; class C {}');
        symlink('src/vendor/C.php', $this->dir . '/linked.php');
        symlink('src/vendor/C.php', $this->dir . '/alias.php');
        symlink('src/A.php', $this->dir . '/other.php');
        file_put_contents($this->dir . '/composer.json', json_encode([
            'autoload' => ['psr-4' => ['App\\' => 'src/'], 'files' => ['linked.php']],
        ], \JSON_THROW_ON_ERROR));
        $inputs = array_map(fn(string $path): AbsolutePath => AbsolutePath::fromString($this->dir . '/' . $path), $paths);
        $this->fixture = PreparedAnalysis::start(AbsolutePath::fromString($this->dir), $inputs, ['include_generated' => false]);
        $run = $this->fixture->prepared()->runConfiguration;
        $scope = $run->projectScope->withDiscoveredFiles($this->files->discover($run))->judgement();
        self::assertSame($absence, $scope->judgesProjectAbsence());
        self::assertTrue($scope->projectSourcesChanged());
        self::assertFalse($scope->judgesProjectMeasurement());
    }

    #[Test]
    public function itDoesNotMistakeDevOnlyDefaultsForAnExpansionOfTheProjectRoot(): void
    {
        mkdir($this->dir . '/tests');
        file_put_contents($this->dir . '/tests/T.php', '<?php namespace App\Tests; class T {}');
        file_put_contents($this->dir . '/composer.json', json_encode([
            'autoload-dev' => ['psr-4' => ['App\\Tests\\' => 'tests/']],
        ], \JSON_THROW_ON_ERROR));
        $this->fixture = PreparedAnalysis::start(AbsolutePath::fromString($this->dir), [], ['include_generated' => false], options: ['--include-autoload-dev' => true]);
        $run = $this->fixture->prepared()->runConfiguration;
        $scope = $run->projectScope->withDiscoveredFiles($this->files->discover($run))->judgement();
        self::assertTrue($scope->projectSourcesChanged());
        self::assertFalse($scope->judgesProjectAbsence());
        self::assertFalse($scope->judgesProjectMeasurement());
    }

    #[Test]
    public function itWithholdsProjectProofWithoutAMapEvenWhenNoSourceWasOverridden(): void
    {
        $root = AbsolutePath::fromString($this->dir);
        $this->fixture = PreparedAnalysis::start($root, [], ['paths' => ['src']]);
        $run = $this->fixture->prepared()->runConfiguration;
        $scope = $run->projectScope->withDiscoveredFiles($this->files->discover($run))->judgement();
        self::assertFalse($scope->projectSourcesChanged());
        self::assertFalse($scope->judgesProjectAbsence());
        self::assertFalse($scope->judgesProjectMeasurement());
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function itUsesInferredRootsAndSeparatesGeneratedOmissionsFromOverrides(bool $include): void
    {
        file_put_contents($this->dir . '/src/G.php', "<?php\n// @generated\nnamespace Other; class G {}");
        file_put_contents($this->dir . '/composer.json', json_encode(['autoload' => ['psr-4' => ['App\\' => 'src/']]], \JSON_THROW_ON_ERROR));
        $root = AbsolutePath::fromString($this->dir);
        $this->fixture = PreparedAnalysis::start($root, [AbsolutePath::fromString($this->dir . '/src')], [
            'include_generated' => $include,
            'suppress_namespaces' => [['exact' => 'Other']],
        ]);
        $run = $this->fixture->prepared()->runConfiguration;
        $scope = $run->projectScope->withDiscoveredFiles($this->files->discover($run))->judgement();
        self::assertFalse($scope->projectSourcesChanged());
        self::assertSame($include, $scope->judgesProjectMeasurement());
        self::assertTrue($scope->judgesProjectAbsence());
        self::assertTrue($scope->judgesNamespaceSubtree('Typo'));
        self::assertSame($include, $scope->judgesNamespaceSubtree('Other'));
    }

    #[Test]
    public function itCannotProveADevNamespaceMissingByLosingAccessToItsParent(): void
    {
        $parent = $this->dir . '/blocked';
        mkdir($parent . '/dev', 0o700, true);
        file_put_contents($parent . '/dev/Y.php', '<?php namespace App\Y; class Y {}');
        $this->assertDevHead('blocked/dev', false);
        chmod($parent, 0o000);
        try {
            clearstatcache(true);
            if (is_dir($parent . '/dev')) {
                self::markTestSkipped('The process can traverse a non-searchable directory.');
            }
            $this->assertDevHead('blocked/dev', false);
        } finally {
            chmod($parent, 0o700);
            clearstatcache(true);
        }
        $this->assertDevHead('blocked/dev', false);
        $this->assertDevHead('blocked/dev', true, 'blocked/dev');
    }

    #[Test]
    #[TestWith(['src/vendor/extra', false])]
    #[TestWith(['src/node_modules/extra', false])]
    #[TestWith(['src/.git/extra', false])]
    #[TestWith(['src/extra', true])]
    #[TestWith(['outside/extra', false])]
    public function itChecksPhysicalDevDirectoryVisitsForDirectAndLinkedMappings(string $directory, bool $visited): void
    {
        mkdir($this->dir . '/' . $directory, 0o700, true);
        file_put_contents($this->dir . '/' . $directory . '/Y.php', '<?php namespace App\Y; class Y {}');
        symlink($directory, $this->dir . '/alias');
        $this->assertDevHead($directory, $visited);
        $this->assertDevHead('alias', $visited);
        $this->assertDevHead('alias', true, $directory);
        $this->assertDevHead($directory, true, 'alias');
    }

    #[Test]
    public function itCreditsOnlyTheVisitedPhysicalDevDirectoryWhenCaseDiffers(): void
    {
        mkdir($this->dir . '/external/Lib', 0o700, true);
        $same = is_dir($this->dir . '/external/lib');
        if (!$same) {
            mkdir($this->dir . '/external/lib');
        }
        file_put_contents($this->dir . '/external/lib/Y.php', '<?php namespace App\Y; class Y {}');
        $this->assertDevHead('external/lib', false);
        $this->assertDevHead('external/lib', $same, 'external/Lib');
        $this->assertDevHead('external/lib', true, 'external');
    }

    #[Test]
    public function itCannotUseCaseVariantsToBypassAFloorOrAnAuthoredExclusion(): void
    {
        foreach (['Vendor', 'Keep'] as $name) {
            mkdir($this->dir . '/src/' . $name);
            $lower = $this->dir . '/src/' . strtolower($name);
            if (!is_dir($lower)) {
                mkdir($lower);
            }
        }
        file_put_contents($this->dir . '/composer.json', json_encode([
            'autoload' => ['psr-4' => ['App\\' => 'src/']],
            'autoload-dev' => ['psr-4' => ['Lib\\' => 'src/vendor', 'Other\\' => 'src/keep']],
        ], \JSON_THROW_ON_ERROR));
        $this->fixture = PreparedAnalysis::start(AbsolutePath::fromString($this->dir), [], [
            'paths' => ['src'],
            'exclude' => [['exact' => 'src/keep']],
        ]);
        $run = $this->fixture->prepared()->runConfiguration;
        $scope = $run->projectScope->withDiscoveredFiles($this->files->discover($run), ['Lib', 'Other', 'App'])->judgement();
        self::assertSame(['Lib' => false, 'Other' => false, 'App' => true], $scope->namespaceHeads['available'] ?? null);
    }

    #[Test]
    public function itDistinguishesAResolutionLoopFromAConfirmedStaleDevMapping(): void
    {
        symlink('second', $this->dir . '/first');
        symlink('first', $this->dir . '/second');
        $this->assertDevHead('first', false);
        $this->assertDevHead('missing/dev', \function_exists('posix_access') && \function_exists('posix_get_last_error') && (string) \ini_get('open_basedir') === '');
    }

    private function assertDevHead(string $dev, bool $available, ?string $extra = null): void
    {
        file_put_contents($this->dir . '/src/A.php', '<?php namespace App; class A {}');
        file_put_contents($this->dir . '/composer.json', json_encode([
            'autoload' => ['psr-4' => ['App\\' => 'src/']],
            'autoload-dev' => ['psr-4' => ['App\\Y\\' => ['src/', $dev]]],
        ], \JSON_THROW_ON_ERROR));
        $fixture = PreparedAnalysis::start(AbsolutePath::fromString($this->dir), [], [
            'paths' => $extra === null ? ['src'] : ['src', $extra],
        ]);
        try {
            $run = $fixture->prepared()->runConfiguration;
            $files = $this->files->discover($run);
            $heads = ['App\Y', 'App\Y\Child', 'App', 'App\Yard', 'App\Typo', 'Other'];
            $scope = $run->projectScope->withDiscoveredFiles($files, $heads)->judgement();
            self::assertTrue($scope->judgesProjectAbsence());
            self::assertTrue($scope->judgesProjectMeasurement());
            self::assertSame([
                'App\Y' => $available,
                'App\Y\Child' => $available,
                'App' => $available,
                'App\Yard' => true,
                'App\Typo' => true,
                'Other' => true,
            ], $scope->namespaceHeads['available'] ?? null);
        } finally {
            $fixture->close();
        }
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function itCapturesNamespaceReachOnceBeforeRulesAndReplay(bool $exists): void
    {
        file_put_contents($this->dir . '/src/A.php', "<?php\nnamespace App;\n/** @qmx-threshold coupling.ce 6 -- keep a tighter class boundary */\nclass A {}");
        $dev = $this->dir . '/tests';
        if ($exists) {
            mkdir($dev);
        }
        file_put_contents($this->dir . '/composer.json', json_encode([
            'autoload' => ['psr-4' => ['App\\' => 'src/']],
            'autoload-dev' => ['psr-4' => ['App\\Tests\\' => 'tests/']],
        ], \JSON_THROW_ON_ERROR));
        $root = AbsolutePath::fromString($this->dir);
        $this->fixture = PreparedAnalysis::start($root, [AbsolutePath::fromString($this->dir . '/src')], [
            'only_rules' => ['coupling.ce'],
            'rules' => ['coupling.ce' => ['class' => ['threshold' => 20], 'namespace' => ['selection' => 'all', 'limits' => ['subtree:App\Tests' => ['warning' => 1, 'error' => 2]]]]],
        ], static function (\Symfony\Component\DependencyInjection\ContainerBuilder $container): void {
            $container->getAlias(ThresholdDirectiveAuditInterface::class)->setPublic(true);
        });
        $preparation = $this->fixture->container()->get(RunPreparation::class);
        self::assertInstanceOf(RunPreparation::class, $preparation);
        $run = $this->fixture->prepared()->runConfiguration;
        self::assertTrue($run->hasLiteralNamespaceSuppression);
        [$prepared, $measurement] = $preparation->prepare($run, shouldObserveSources: true);
        $roster = RosterCapture::capture($prepared, 1000, 100000);
        self::assertNotNull($roster);
        self::assertSame($measurement->judgement(), $prepared->context->projectScope);
        self::assertSame($measurement->judgement(), $roster->scope);
        $available = !$exists && \function_exists('posix_access') && \function_exists('posix_get_last_error') && (string) \ini_get('open_basedir') === '';
        self::assertSame(['declared' => true, 'available' => ['App\Tests' => $available]], $roster->scope->namespaceHeads);
        $exists ? rmdir($dev) : mkdir($dev);
        clearstatcache();
        $executor = $this->fixture->container()->get(RuleExecutionInterface::class);
        self::assertInstanceOf(RuleExecutionInterface::class, $executor);
        $audit = $this->fixture->container()->get(ThresholdDirectiveAuditInterface::class);
        self::assertInstanceOf(ThresholdDirectiveAuditInterface::class, $audit);
        self::assertCount($available ? 1 : 0, $prepared->ruleExecution->published);
        self::assertCount($available ? 0 : 1, $prepared->ruleExecution->population->withheldValues());
        foreach ([DirectiveSweepScope::Narrow, DirectiveSweepScope::Full] as $sweep) {
            $removals = [];
            $observer = self::createStub(RuleExecutionInterface::class);
            $observer->method('execute')->willReturnCallback(static function (AnalysisContext $context, ?string $producer, ?LimitWatch $watch) use ($executor, $prepared, &$removals): RuleExecutionResult {
                self::assertSame($prepared->context->projectScope, $context->projectScope);
                $result = $executor->execute($context, $producer, $watch);
                self::assertSame($prepared->ruleExecution->population->withheldValues(), $result->population->withheldValues());
                if (array_filter($context->thresholdOverrides) === []) {
                    $removals[] = $producer;
                }
                return $result;
            });
            $verdicts = $audit->verdicts(new ThresholdDirectiveAuditInput($prepared->context, $observer, $prepared->ruleExecution, $sweep));
            self::assertSame([DirectiveEffect::Guard], array_column($verdicts, 'effect'));
            self::assertSame([$sweep === DirectiveSweepScope::Narrow ? 'coupling.ce' : null], $removals);
        }
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function itIndexesOnlyAdmittedWinnersAndKeepsPolicyAndScope(bool $include): void
    {
        file_put_contents($this->dir . '/src/G.php', "<?php\n// @generated\nclass G {}");
        symlink('src/A.php', $this->dir . '/Alias.php');
        $run = $this->configure(['Alias.php', 'src'], $include);
        [$prepared, $measured] = $this->preparation->prepare($run, shouldObserveSources: true);
        unset($run);
        $this->fixture->close();
        $selection = $prepared->observations?->selection;
        self::assertNotNull($selection);
        self::assertNull($selection->problem);
        self::assertSame($prepared->observations?->collection, $selection->collection);
        self::assertSame($measured->judgement(), $prepared->context->projectScope);
        self::assertSame($include ? GeneratedFilePolicy::Include : GeneratedFilePolicy::Exclude, $selection->policy);
        self::assertFalse($selection->collection?->outcomes[0]->proof?->generated);
        self::assertInstanceOf(SelectedCandidate::class, $selection->candidates[0]);
        self::assertSame('regular-target', $selection->candidates[0]->decision);
        self::assertSame(0, $selection->candidates[1]);
        $roster = RosterCapture::capture($prepared, 1000, 100000);
        self::assertNotNull($roster);
        self::assertTrue($roster->reusable);
        self::assertSame($include ? '00' : '0', $roster->selection['winnerLinks']);
        self::assertSame($include ? 0 : 1, $roster->selection['generatedExcluded']);
        if ($include) {
            self::assertSame(1, $selection->candidates[2]);
            self::assertTrue($selection->collection->outcomes[1]->proof?->generated);
        } else {
            self::assertInstanceOf(SelectedCandidate::class, $selection->candidates[2]);
            self::assertSame('generated', $selection->candidates[2]->decision);
        }
    }

    #[Test]
    public function itCapturesTheWinningLinkWithoutReadingTheRouteAgain(): void
    {
        symlink('src/A.php', $this->dir . '/Alias.php');
        $run = $this->configure(['Alias.php']);
        [$prepared] = $this->preparation->prepare($run, shouldObserveSources: true);
        unlink($this->dir . '/Alias.php');
        $roster = RosterCapture::capture($prepared, 1000, 100000);
        self::assertNotNull($roster);
        self::assertSame('1', $roster->selection['winnerLinks']);
        self::assertSame([0], $roster->selection['candidates']);
        self::assertSame($this->dir . '/src/A.php', $roster->selection['addresses'][$this->dir . '/Alias.php'] ?? null);
        self::assertSame(['declaration:class:A@Alias.php' => 1], $roster->declarationLines);
        self::assertNull(RosterCapture::capture($prepared, 1, 100000));
        self::assertNull(RosterCapture::capture($prepared, 1000, 1));
    }

    #[Test]
    public function itKeepsNumericDirectoryNamesAsStringsInCoverageOrder(): void
    {
        symlink('src', $this->dir . '/123');
        file_put_contents($this->dir . '/src/B.php', '<?php class {');
        $run = $this->configure(['.']);
        [$prepared] = $this->preparation->prepare($run, shouldObserveSources: true);
        $roster = RosterCapture::capture($prepared, 1000, 100000);
        self::assertNotNull($roster);
        self::assertSame([['123', 'directory-symlink'], ['src/B.php', 'parse']], $roster->coverage['failures']);
    }

    #[Test]
    public function itKeepsProvedParseFailuresAndEmptyFilesBesideThePhysicalSites(): void
    {
        file_put_contents($this->dir . '/src/B.php', '<?php class {');
        file_put_contents($this->dir . '/src/C.php', '<?php');
        $run = $this->configure();
        [$ordinary] = $this->preparation->prepare($run);
        self::assertNull(RosterCapture::capture($ordinary, 1000, 100000));
        [$prepared] = $this->preparation->prepare($run, shouldObserveSources: true);
        $roster = RosterCapture::capture($prepared, 1000, 100000);
        self::assertNotNull($roster);
        self::assertTrue($roster->reusable);
        self::assertSame([['src/B.php', 'parse']], $roster->coverage['failures']);
        self::assertCount(3, $roster->evidence['outcomes']);
        self::assertSame(['declaration:class:A@src/A.php' => 1], $roster->declarationLines);
    }

    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function itRequiresExactCoverageForPartialProof(bool $late): void
    {
        $run = $this->configure();
        [$prepared, $scope] = $this->preparation->prepare($run, shouldObserveSources: true);
        $original = $prepared->observations?->collection?->outcomes[0];
        self::assertNotNull($original);
        $row = $late ? $original : SourceOutcome::forResult($original->slot, null, null);
        self::assertNotNull($row);
        $file = $row->slot->publishedPath;
        $pair = $this->files->discoverObserved($run);
        $result = DiscoveryResult::fromDiscovery($run, $scope, $pair->files, [$file], []);
        $collection = new CollectionEvidence([$row], [], $late ? [$file->value()] : []);
        $selection = PreparedSelection::reconcile($run->generatedFilePolicy, $pair->evidence, $result, $collection, null);
        $missing = new AnalysisCoverage([], [], [new AnalysisFailure($file, AnalysisFailureKind::UnreadableFile, 'private detail')]);
        $capture = static fn(AnalysisCoverage $coverage) => RosterCapture::capture(new PreparedRun(
            $prepared->measurements,
            [],
            [],
            $prepared->context,
            $prepared->ruleExecution,
            $coverage,
            $prepared->subjectCoverage,
            $prepared->excludeAudit,
            $prepared->sourceEvidence,
            new PreparedObservations($selection, $prepared->observations?->graphInput),
        ), 1000, 100000);
        self::assertNull($capture($late ? $prepared->coverage : $missing));
        $roster = $capture($late ? $missing : $prepared->coverage);
        self::assertNotNull($roster);
        self::assertFalse($roster->reusable);
        self::assertSame(['declaration:class:A@src/A.php' => 1], $roster->declarationLines);
        self::assertSame($late ? [['src/A.php', 'unreadable-file']] : [], $roster->coverage['failures']);
    }

    #[Test]
    public function itKeepsTheRejectedAttemptOutOfDeclarationSites(): void
    {
        file_put_contents($this->dir . '/src/B.php', '<?php trait T {} enum B { use T { x as y; } }');
        $run = $this->configure();
        [$prepared] = $this->preparation->prepare($run, shouldObserveSources: true);
        $roster = RosterCapture::capture($prepared, 1000, 100000);
        self::assertNotNull($roster);
        self::assertFalse($roster->reusable);
        self::assertSame(1, $roster->retries);
        self::assertSame(['src/B.php'], $roster->evidence['removedPaths']);
        self::assertSame(['declaration:class:A@src/A.php' => 1], $roster->declarationLines);
    }

    #[Test]
    public function itKeepsRawVerdictsBesideTheInstalledWriterJudgement(): void
    {
        $run = $this->configure(['.']);
        $raw = $this->files->discover($run)->selectorVerdicts[0];
        $writer = $raw->writers()->origins[0]->describe();
        $scope = $run->projectScope;
        $installed = new ProjectScopeMeasurement($scope->universe, $scope->paths, $scope->state(), $scope->uncoveredRoots, installedConfigurationSources: [$writer]);
        [$prepared, $measured] = $this->preparation->prepare($run->withProjectScope($installed), shouldObserveSources: true);
        $selection = $prepared->observations?->selection;
        self::assertNotNull($selection);
        self::assertNull($selection->problem);
        self::assertEquals($raw, $selection->facts->selectorVerdicts[0]);
        self::assertSame([$writer], $measured->installedConfigurationSources);
        self::assertSame(ExcludeSelectorOutcome::Unmatched, $raw->outcome);
        self::assertSame(ExcludeSelectorOutcome::InstalledWriter, $measured->judgement()->excludeSelectors()[0]->outcome);
    }

    #[Test]
    public function itPreservesRawJudgementWhenMeasurementWithdrawsIt(): void
    {
        mkdir($this->dir . '/lib');
        file_put_contents($this->dir . '/lib/Missing.php', '<?php');
        file_put_contents($this->dir . '/composer.json', '{"autoload":{"classmap":["src","lib"]}}');
        $run = $this->configure(['src/A.php']);
        [$prepared, $measured] = $this->preparation->prepare($run, shouldObserveSources: true);
        $selection = $prepared->observations?->selection;
        self::assertNotNull($selection);
        self::assertNull($selection->problem);
        self::assertSame(ExcludeSelectorOutcome::Unmatched, $selection->facts->selectorVerdicts[0]->outcome);
        self::assertSame(ExcludeSelectorOutcome::NotJudged, $measured->judgement()->excludeSelectors()[0]->outcome);
        self::assertNotEmpty($measured->reasons());
    }

    #[Test]
    public function itChecksWalkOrderAndActualSkipNamesIndependentlyOfResolutionOrder(): void
    {
        mkdir($this->dir . '/longer');
        symlink('A.php', $this->dir . '/src/Skip.php');
        $run = $this->configure(['longer', 'src']);
        $evidence = $this->files->discoverObserved($run)->evidence;
        $checks = new SelectionChecks();
        self::assertNull($checks->recheck($evidence, $run->projectRoot, $run->paths, ['src/Skip.php']));
        self::assertSame('changed-root', $checks->recheck($evidence, $run->projectRoot, array_reverse($run->paths), ['src/Skip.php']));
        self::assertSame('changed-skip-order', $checks->recheck($evidence, $run->projectRoot, $run->paths, ['Skip.php']));
    }

    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function itChecksOutsideDenominatorBeforeAndAfterDiscovery(bool $early): void
    {
        mkdir($this->dir . '/one');
        mkdir($this->dir . '/two');
        symlink('one', $this->dir . '/lib');
        file_put_contents($this->dir . '/composer.json', '{"autoload":{"classmap":["src","lib","missing"]}}');
        $run = $this->configure();
        self::assertTrue(ProjectScopeCoverage::matches($run));
        $join = new SelectionReconciliation($run);
        if ($early) {
            unlink($this->dir . '/lib');
            symlink('two', $this->dir . '/lib');
        }
        $files = $join->discover($this->files);
        unlink($this->dir . '/lib');
        symlink($early ? 'one' : 'two', $this->dir . '/lib');
        $result = DiscoveryResult::fromDiscovery($run, $run->projectScope->withDiscoveredFiles($files), $files, [], []);
        $selection = $join->finish($result, null);
        self::assertInstanceOf(PreparedSelection::class, $selection);
        self::assertSame('changed-configuration', $selection->problem);
        self::assertSame($early, ProjectScopeCoverage::matches($run));
        mkdir($this->dir . '/missing');
        self::assertFalse(ProjectScopeCoverage::matches($run));
    }

    #[Test]
    #[TestWith(['early', 'project'])]
    #[TestWith(['early', 'external'])]
    #[TestWith(['late', 'project'])]
    #[TestWith(['late', 'external'])]
    public function itDeclinesRestrictedScopeReconstructionSilently(string $when, string $deny): void
    {
        mkdir($this->dir . '-outside');
        symlink($this->dir . '-outside', $this->dir . '/lib');
        file_put_contents($this->dir . '/composer.json', '{"autoload":{"classmap":["src","lib"]}}');
        $result = ChildProcess::run([
            \PHP_BINARY,
            '-ddisplay_errors=stderr',
            '-derror_reporting=-1',
            '-r',
            'require "vendor/autoload.php"; $argv[1]::restrictedScope($argv[2], $argv[3], $argv[4]);',
            self::class,
            $this->dir,
            $when,
            $deny,
        ], \dirname(__DIR__, 4));
        self::assertSame(0, $result['exitCode'], $result['stderr'] . $result['stdout']);
        self::assertSame('', $result['stderr'] . $result['stdout']);
    }

    public static function restrictedScope(string $dir, string $when, string $deny): void
    {
        $fixture = PreparedAnalysis::start(AbsolutePath::fromString($dir), [AbsolutePath::fromString($dir . '/src')], ['only_rules' => ['duplication.clone']]);
        $run = $fixture->prepared()->runConfiguration;
        $fixture->close();
        $limits = ['maxEntries' => 1000, 'maxBytes' => 1000000];
        $files = new ProjectFiles(new ProjectWalk(new EntryInspector()), new GeneratedFileFilter());
        $control = new SelectionScope($run, $limits);
        // Exercise the same assertions before the child loses access to the autoloader.
        self::assertFalse($control->confirmed());
        self::assertSame($dir, $run->projectRoot->value());
        $pair = $control->discover($files);
        self::assertInstanceOf(ObservedSelection::class, $pair);
        self::assertNull($pair->evidence->problem);
        self::assertTrue($control->confirmed());
        self::assertCount(1, $pair->files->eligibleFiles);

        // Replay the live answer so only extra scope reads can produce warnings.
        $provider = new class ($pair) implements ProjectFilesInterface, ObservedProjectFilesInterface {
            /** @var list<string> */
            public array $calls = [];

            public function __construct(private ObservedSelection $pair) {}

            public function discover(RunConfiguration $run): DiscoveredProjectFiles
            {
                $this->calls[] = 'ordinary';

                return $this->pair->files;
            }

            public function discoverBounded(RunConfiguration $run, int $maxEntries, int $maxBytes): ObservedSelection
            {
                $this->calls[] = 'bounded';

                return $this->pair;
            }

            public function discoverObserved(RunConfiguration $run): never
            {
                TestCase::fail('Unexpected unbounded discovery');
            }

            public function select(RunConfiguration $run): never
            {
                TestCase::fail('Unexpected selection');
            }
        };
        $scope = new SelectionScope($run, $limits);
        if ($when === 'late') {
            self::assertSame($pair, $scope->discover($provider));
        }
        $allowed = $deny === 'external' ? $dir : $dir . '-outside';
        self::assertSame('', ini_set('open_basedir', $allowed));
        if ($when === 'early') {
            self::assertSame($pair->files, $scope->discover($provider));
        }
        self::assertFalse($scope->confirmed());
        self::assertSame([$when === 'early' ? 'ordinary' : 'bounded'], $provider->calls);
    }

    #[Test]
    public function itRefusesReboundNamedRootsAndNarrowedInventories(): void
    {
        mkdir($this->dir . '/other');
        symlink('src', $this->dir . '/alias');
        $run = $this->configure(['alias', 'other']);
        self::assertTrue(ProjectScopeCoverage::matches($run));
        self::assertFalse(ProjectScopeCoverage::matches($run->withProjectScope($run->projectScope->narrowTo([$run->paths[0]]))));
        unlink($this->dir . '/alias');
        symlink('other', $this->dir . '/alias');
        self::assertFalse(ProjectScopeCoverage::matches($run));
    }

    #[Test]
    public function itChoosesOneOrdinaryWalkBeforeRebuildingAnOversizedDenominator(): void
    {
        file_put_contents($this->dir . '/src/B.php', '<?php class B {}');
        $targets = ['src'];
        for ($i = 1; $i <= 150; ++$i) {
            $targets[] = "lib$i";
            mkdir($this->dir . "/lib$i");
        }
        file_put_contents($this->dir . '/composer.json', json_encode(['autoload' => ['classmap' => $targets]], \JSON_THROW_ON_ERROR));
        $run = $this->configure();
        self::assertCount(151, $run->projectScope->universe->denominator);
        self::assertTrue(ProjectScopeCoverage::matches($run));
        $limits = ['maxEntries' => 500, 'maxBytes' => 50000];
        self::assertFalse(ProjectScopeCoverage::matches($run, $limits));
        $files = $this->files->discover($run);
        self::assertCount(2, $files->eligibleFiles);
        $provider = $this->createMockForIntersectionOfInterfaces([ProjectFilesInterface::class, ObservedProjectFilesInterface::class]);
        $provider->expects(self::once())->method('discover')->with($run)->willReturn($files);
        $provider->expects(self::never())->method('discoverBounded');
        $provider->expects(self::never())->method('discoverObserved');
        $owner = new ObservedPreparation(self::createStub(DeclarationAttemptsInterface::class), 500, graphLimits: $limits);
        $selection = new SelectionReconciliation($run, $owner);
        self::assertSame($files, $selection->discover($provider));
        $measured = $run->projectScope->withDiscoveredFiles($files);
        self::assertFalse(ProjectScopeCoverage::admits($measured, ...$limits));
        self::assertTrue(ProjectScopeCoverage::admits($measured, 100000, 10000000));
    }

    #[Test]
    public function itFitsASmallProjectBelowADeepRootAndRechecksAtHandoff(): void
    {
        $path = 'src/' . str_repeat('deep/', 20) . 'end';
        mkdir($this->dir . '/' . $path, 0o700, true);
        file_put_contents($this->dir . '/' . $path . '/A.php', '<?php class A {}');
        file_put_contents($this->dir . '/composer.json', '{"autoload":{"psr-4":{"App\\\\":"src/"}}}');
        $run = $this->configure([$path]);
        $limits = ['maxEntries' => 500, 'maxBytes' => 100000];
        self::assertTrue(ProjectScopeCoverage::matches($run, $limits));
        $owner = new ObservedPreparation(self::createStub(DeclarationAttemptsInterface::class), 500, graphLimits: $limits);
        $selection = new SelectionReconciliation($run, $owner);
        $files = $selection->discover($this->files);
        $measured = $run->projectScope->withDiscoveredFiles($files);
        self::assertTrue(ProjectScopeCoverage::admits($measured, ...$limits));
        $result = DiscoveryResult::fromDiscovery($run, $measured, $files, [], []);
        self::assertTrue($selection->canCollect($result));
        rename($this->dir . '/' . $path, $this->dir . '/renamed');
        self::assertNull($selection->finish($result, new CollectionEvidence([], [], [])));
    }

    #[Test]
    public function itUsesOrdinaryDiscoveryOnceWhenObservationIsUnsupported(): void
    {
        $run = $this->configure();
        $files = $this->files->discover($run);
        $provider = $this->createMock(ProjectFilesInterface::class);
        $provider->expects(self::once())->method('discover')->with($run)->willReturn($files);
        $join = new SelectionReconciliation($run);
        self::assertSame($files, $join->discover($provider));
        $result = DiscoveryResult::fromDiscovery($run, $run->projectScope->withDiscoveredFiles($files), $files, [], []);
        $collection = new CollectionEvidence([], [], []);
        self::assertSame($collection, $join->finish($result, $collection));
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function itRefusesTheOtherPolicyEvenForAnOrdinaryFile(bool $include): void
    {
        $run = $this->configure(include: $include);
        [$prepared, $scope] = $this->preparation->prepare($run, shouldObserveSources: true);
        $collection = $prepared->observations?->collection;
        self::assertNotNull($collection);
        self::assertFalse($collection->outcomes[0]->proof?->generated);
        $pair = $this->files->discoverObserved($run);
        $result = DiscoveryResult::fromDiscovery($run, $scope, $pair->files, [$collection->outcomes[0]->slot->publishedPath], []);
        $other = $include ? GeneratedFilePolicy::Exclude : GeneratedFilePolicy::Include;
        $refused = PreparedSelection::reconcile($other, $pair->evidence, $result, $collection, null);
        self::assertSame('inconsistent-collection', $refused->problem);
        self::assertSame($pair->evidence->candidates, $refused->candidates);
    }

    #[Test]
    public function itCompactsOnlyACompleteMatchingRoster(): void
    {
        file_put_contents($this->dir . '/src/B.php', '<?php class B {}');
        $run = $this->configure();
        [$prepared, $scope] = $this->preparation->prepare($run, shouldObserveSources: true);
        $collection = $prepared->observations?->collection;
        self::assertNotNull($collection);
        $pair = $this->files->discoverObserved($run);
        $paths = array_map(static fn(SourceOutcome $row) => $row->slot->publishedPath, $collection->outcomes);
        $result = DiscoveryResult::fromDiscovery($run, $scope, $pair->files, $paths, []);
        $rows = $collection->outcomes;
        $proof = $rows[1]->proof;
        self::assertNotNull($proof);
        $generated = SourceOutcome::forResult($rows[1]->slot, null, new SourceProof($proof->sha256, $proof->length, true, $proof->binding));
        self::assertNotNull($generated);
        foreach ([[$rows[0]], [...$rows, $rows[1]], array_reverse($rows), [$rows[0], $generated]] as $bad) {
            $refused = PreparedSelection::reconcile($run->generatedFilePolicy, $pair->evidence, $result, new CollectionEvidence($bad, [], []), null);
            self::assertSame('inconsistent-collection', $refused->problem);
            self::assertSame($pair->evidence->candidates, $refused->candidates);
        }
        unset($refused);
        $reference = WeakReference::create($pair->evidence->candidates[0]);
        $verified = PreparedSelection::reconcile($run->generatedFilePolicy, $pair->evidence, $result, $collection, null);
        unset($pair);
        self::assertSame([0, 1], $verified->candidates);
        self::assertNull($reference->get());
    }
}
