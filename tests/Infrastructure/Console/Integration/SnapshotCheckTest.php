<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Console\Integration;

use Closure;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Configuration\Pipeline\Stage\ComposerDiscoveryStage;
use Qualimetrix\Analysis\ProjectManifest\Contract\ComposerManifestFacts;
use Qualimetrix\Analysis\ProjectManifest\Contract\ComposerManifestReaderInterface;
use Qualimetrix\Analysis\ProjectManifest\Contract\ManifestSnapshotControlInterface;
use Qualimetrix\Analysis\Run\Configuration\ProjectScopeCoverage;
use Qualimetrix\Analysis\Run\Contract\Configuration\RunConfiguration;
use Qualimetrix\Analysis\Run\Contract\Movement\MovementRequest;
use Qualimetrix\Analysis\Run\Contract\Pipeline\AnalysisPipelineInterface;
use Qualimetrix\Analysis\Run\Contract\Pipeline\AnalysisResult;
use Qualimetrix\Analysis\Run\Contract\Pipeline\MetricRequirement;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\AnalysisObservation;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\CaptureRefusal;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallLimits;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Composer\ComposerManifestReader;
use Qualimetrix\Infrastructure\Console\Application\Application;
use Qualimetrix\Infrastructure\Console\Application\ConsoleDiagnostics;
use Qualimetrix\Infrastructure\Console\Check\CheckCommand;
use Qualimetrix\Infrastructure\Console\RunSetup\ProjectSourceConfigurator;
use Qualimetrix\Infrastructure\Console\Snapshot\CaptureInvocation;
use Qualimetrix\Infrastructure\Console\Snapshot\SnapshotAnalysis;
use Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory;
use Qualimetrix\Subprocess\ChildProcess;
use Qualimetrix\Tests\Infrastructure\Console\Support\SplitStreamConsoleOutput;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Filesystem\Filesystem;

require_once \dirname(__DIR__, 4) . '/scripts/subprocess/ChildProcess.php';

#[CoversClass(SnapshotAnalysis::class)]
#[CoversClass(CaptureInvocation::class)]
final class SnapshotCheckTest extends TestCase
{
    private const array NAMESPACES = ['subtree:Hidden', 'subtree:Excluded'];
    // Three files and two root addresses need 25 physical widths plus lexical paths.
    private const int CONTROL_BYTES = 150_000;

    private string $cwd;
    private string $root;
    private CheckCommand $command;
    private ConsoleDiagnostics $diagnostics;
    private SnapshotCheckAnalyzer $analyzer;
    private SnapshotAnalysis $snapshot;
    private ManifestSnapshotControlInterface $manifest;

    protected function setUp(): void
    {
        $this->cwd = (string) getcwd();
        $this->root = sys_get_temp_dir() . '/qmx-snapshot-check-' . bin2hex(random_bytes(8));
        mkdir($this->root . '/nested', 0o700, true);
        self::assertTrue(chdir($this->root));
        file_put_contents('composer.json', '{"autoload":{"classmap":["nested/"]}}');
        file_put_contents('nested/composer.json', '{');
        file_put_contents('nested/composer.lock', '{"packages":[]}');
        foreach (['Visible', 'Hidden', 'Excluded'] as $name) {
            file_put_contents("nested/$name.php", "<?php namespace $name; class Example { function run() { goto end; end: return; } }");
        }

        $this->configure();
    }

    private function configure(bool $scope = false, bool $namespace = false, bool $discovery = false): ?SwitchableManifestReader
    {
        $this->diagnostics = ConsoleDiagnostics::fresh();
        $container = (new ContainerFactory())->configure($this->diagnostics);
        $container->getDefinition(SnapshotAnalysis::class)->setPublic(true);
        $container->register(SnapshotCheckAnalyzer::class)->setAutowired(true)->setPublic(true);
        $container->getDefinition(CheckCommand::class)->setArgument('$analyzer', new Reference(SnapshotCheckAnalyzer::class));
        if ($scope || $namespace || $discovery) {
            $container->register(SwitchableManifestReader::class)->setAutowired(true)->setPublic(true);
            $reader = new Reference(SwitchableManifestReader::class);
            if ($scope) {
                $container->getDefinition(ProjectScopeCoverage::class)->setArgument('$composerReader', $reader);
            }
            if ($namespace) {
                $container->getDefinition(ProjectSourceConfigurator::class)->setArgument('$manifestReader', $reader);
            }
            if ($discovery) {
                $container->getDefinition(ComposerDiscoveryStage::class)->setArgument('$composerReader', $reader);
            }
        }
        $container->compile();

        $command = $container->get(CheckCommand::class);
        $analyzer = $container->get(SnapshotCheckAnalyzer::class);
        $snapshot = $container->get(SnapshotAnalysis::class);
        $manifest = $container->get(ManifestSnapshotControlInterface::class);
        self::assertInstanceOf(CheckCommand::class, $command);
        self::assertInstanceOf(SnapshotCheckAnalyzer::class, $analyzer);
        self::assertInstanceOf(SnapshotAnalysis::class, $snapshot);
        self::assertInstanceOf(ManifestSnapshotControlInterface::class, $manifest);
        $this->command = $command;
        $this->analyzer = $analyzer;
        $this->snapshot = $snapshot;
        $this->manifest = $manifest;

        if (!$scope && !$namespace && !$discovery) {
            return null;
        }
        $switch = $container->get(SwitchableManifestReader::class);
        self::assertInstanceOf(SwitchableManifestReader::class, $switch);

        return $switch;
    }

    #[Test]
    #[TestWith([true, false, CaptureRefusal::Configuration])]
    #[TestWith([false, true, CaptureRefusal::Configuration])]
    #[TestWith([true, true, CaptureRefusal::Binding])]
    public function itRequiresTheIssuersManifestForScopeAndNamespaces(bool $scope, bool $namespace, CaptureRefusal $expected): void
    {
        $switch = $this->configure($scope, $namespace);
        self::assertNotNull($switch);
        $original = file_get_contents('composer.json');
        self::assertIsString($original);
        foreach ([$original, '{"autoload":{"psr-4":{"Other\\\\":"nested/"}}}'] as $contents) {
            file_put_contents('composer.json', $contents);
            $switch->foreign = (new ComposerManifestReader())->read(AbsolutePath::fromString($this->root));
            file_put_contents('composer.json', $original);
            $ordinary = $this->check();
            self::assertSame($ordinary, $this->check(1024));
            self::assertSame($expected, $this->analyzer->outcome);
            self::assertTrue($this->analyzer->fallback);
            $switch->foreign = null;
            $this->check(1024);
            self::assertInstanceOf(AnalysisObservation::class, $this->analyzer->captured());
            self::assertFalse($this->analyzer->fallback);
        }
    }

    #[Test]
    public function itAcceptsOnlyInferredPathsReproducedByTheMeasuredManifest(): void
    {
        $switch = $this->configure(discovery: true);
        self::assertNotNull($switch);
        $root = AbsolutePath::fromString($this->root);
        mkdir('other');
        file_put_contents('other/Other.php', '<?php class Other {}');
        file_put_contents('composer.json', '{"autoload":{"classmap":["other/"]}}');
        $switch->foreign = (new ComposerManifestReader())->read($root);
        file_put_contents('composer.json', '{"autoload":{"classmap":["nested/"]}}');

        $inferred = ['paths' => []];
        $ordinary = $this->check(options: $inferred);
        self::assertCount(0, $ordinary['violations']);
        self::assertSame($ordinary, $this->check(1024, options: $inferred));
        self::assertSame(CaptureRefusal::Observation, $this->analyzer->captured());
        self::assertFalse($this->analyzer->fallback);

        // An explicit selection supersedes discovery, even when it names the same foreign path.
        $this->check(1024, options: ['paths' => ['other']]);
        self::assertInstanceOf(AnalysisObservation::class, $this->analyzer->captured());
        $switch->foreign = (new ComposerManifestReader())->read($root);
        $result = $this->check(1024, options: $inferred);
        self::assertCount(1, $result['violations']);
        self::assertInstanceOf(AnalysisObservation::class, $this->analyzer->captured());
    }

    protected function tearDown(): void
    {
        chdir($this->cwd);
        (new Filesystem())->remove($this->root);
    }

    #[Test]
    public function itKeepsAdditionalManifestReadsOutOfCheckEvenWithATinyParserLimit(): void
    {
        $ordinary = $this->check();
        self::assertCount(1, $ordinary['violations']);
        self::assertStringContainsString('2 violation(s) suppressed by namespace exclusion patterns', $ordinary['stderr']);
        self::assertSame($ordinary, $this->check(1024));
        $capture = $this->analyzer->outcome;
        self::assertInstanceOf(AnalysisObservation::class, $capture);
        self::assertTrue($capture->scope->literalNamespaceSuppression);
        self::assertSame(self::NAMESPACES, $capture->scope->suppressions['namespaces']);
        $files = $capture->install->metadata['files'];
        self::assertIsArray($files);
        foreach (['composer.json' => '{', 'composer.lock' => '{"packages":[]}'] as $name => $bytes) {
            self::assertContains([realpath("nested/$name"), \strlen($bytes), hash('sha256', $bytes)], $files);
        }

        self::assertSame($ordinary, $this->check(1));
        self::assertInstanceOf(AnalysisObservation::class, $this->analyzer->outcome);
        self::assertFalse($this->analyzer->fallback);
        self::assertSame($ordinary, $this->check(1024));
        self::assertInstanceOf(AnalysisObservation::class, $this->analyzer->captured());
        self::assertSame($ordinary, $this->check());
    }

    #[Test]
    public function itReturnsTheCompletedAnalysisWhenSealingExhaustsTheMetadataAllowance(): void
    {
        file_put_contents('nested/composer.lock', str_repeat(' ', 1_000_001));
        $ordinary = $this->check();
        self::assertSame($ordinary, $this->check(1024, bytes: 1_000_000));
        self::assertSame(CaptureRefusal::InstallationLimit, $this->analyzer->outcome);
        self::assertFalse($this->analyzer->fallback);
        self::assertSame($ordinary, $this->check(1024));
        self::assertInstanceOf(AnalysisObservation::class, $this->analyzer->captured());
    }

    #[Test]
    public function itPrefersMissingFingerprintToSimultaneousInstallationOverflow(): void
    {
        $ordinary = $this->check();
        self::assertSame($ordinary, $this->check(1024, entries: 1));
        self::assertSame(CaptureRefusal::Observation, $this->analyzer->outcome);
        self::assertTrue($this->analyzer->fallback);
        self::assertSame($ordinary, $this->check(1024));
        self::assertFalse($this->analyzer->fallback);
        self::assertInstanceOf(AnalysisObservation::class, $this->analyzer->captured());
    }

    #[Test]
    public function itFallsBackOnceWhenOnlyTheDocumentExceedsTheAllowance(): void
    {
        $this->useIsolatedVendor();
        $this->assertControlCapture();
        file_put_contents('qmx.yaml', "suppress_paths:\n" . str_repeat('  - exact: ' . str_repeat('A', 2000) . "\n", 80));
        $ordinary = $this->check();
        self::assertSame($ordinary, $this->check(1024, bytes: self::CONTROL_BYTES));
        self::assertSame(CaptureRefusal::Observation, $this->analyzer->outcome);
        self::assertTrue($this->analyzer->fallback);
        self::assertSame($ordinary, $this->check(1024));
        self::assertInstanceOf(AnalysisObservation::class, $this->analyzer->captured());
    }

    #[Test]
    public function itPreservesEarlyInstallationOverflowWithAnAdmittedDocument(): void
    {
        $this->useIsolatedVendor();
        $this->assertControlCapture();
        file_put_contents('composer.json', str_repeat(' ', self::CONTROL_BYTES + 1) . file_get_contents('composer.json'));
        $ordinary = $this->check();
        self::assertSame($ordinary, $this->check(1024, bytes: self::CONTROL_BYTES));
        self::assertSame(CaptureRefusal::InstallationLimit, $this->analyzer->outcome);
        self::assertTrue($this->analyzer->fallback);
    }

    #[Test]
    public function itFallsBackOnceWhenOnlyCliSpellingsExceedTheAllowance(): void
    {
        $this->useIsolatedVendor();
        $this->assertControlCapture();
        $options = ['--suppress-path' => array_fill(0, 80, 'exact:' . str_repeat('A', 2000))];
        $ordinary = $this->check(options: $options);
        self::assertSame($ordinary, $this->check(1024, bytes: self::CONTROL_BYTES, options: $options));
        self::assertSame(CaptureRefusal::Observation, $this->analyzer->outcome);
        self::assertTrue($this->analyzer->fallback);
        $this->assertControlCapture();
    }

    /** @param list<string> $replacement */
    #[Test]
    #[TestWith(['suppress-path', ['exact:nested/Visible.php'], 0])]
    #[TestWith(['suppress-namespace', ['subtree:Visible', 'subtree:Excluded'], 1])]
    #[TestWith(['suppress-namespace', [], 3])]
    #[TestWith(['suppress-namespace', ['subtree:Excluded', 'subtree:Hidden'], 1])]
    #[TestWith(['suppress-namespace', [...self::NAMESPACES, 'subtree:Hidden'], 1])]
    public function itDeclinesTransientProjectionChangesEvenWhenReversedBeforeAnalysis(string $option, array $replacement, int $visible): void
    {
        $change = [$option, $replacement];
        $ordinary = $this->check(change: $change);
        self::assertCount($visible, $ordinary['violations']);
        self::assertSame($ordinary, $this->check(1024, change: $change));
        self::assertSame(CaptureRefusal::Configuration, $this->analyzer->outcome);
        self::assertTrue($this->analyzer->fallback);
        $this->check(1024);
        self::assertInstanceOf(AnalysisObservation::class, $this->analyzer->captured());
        self::assertFalse($this->analyzer->fallback);
    }

    #[Test]
    public function itConfirmsRepeatedProjectionSpellingsWithoutDeduplication(): void
    {
        $paths = ['exact:nested/Hidden.php', 'exact:nested/Hidden.php'];
        $namespaces = [...self::NAMESPACES, 'subtree:Hidden'];
        $options = ['--suppress-path' => $paths, '--suppress-namespace' => $namespaces];
        self::assertSame($this->check(options: $options), $this->check(1024, options: $options));
        $capture = $this->analyzer->outcome;
        self::assertInstanceOf(AnalysisObservation::class, $capture);
        self::assertSame(['paths' => $paths, 'namespaces' => $namespaces], $capture->scope->suppressions);
    }

    #[Test]
    public function itUsesTheValidatedCliFlagWhenOnlyTheRawSpellingsFit(): void
    {
        $this->useIsolatedVendor();
        $values = array_fill(0, 49, 'regex:' . str_repeat('A', 2000));
        foreach ([false, true] as $literal) {
            if ($literal) {
                $values[] = 'exact:Hidden';
            }
            $options = ['--suppress-namespace' => $values];
            self::assertSame($this->check(options: $options), $this->check(1024, bytes: self::CONTROL_BYTES, options: $options));
            $capture = $this->analyzer->captured();
            self::assertInstanceOf(AnalysisObservation::class, $capture);
            self::assertSame($literal, $capture->scope->literalNamespaceSuppression);
            self::assertSame($values, $capture->scope->suppressions['namespaces']);
        }
    }

    private function useIsolatedVendor(): void
    {
        // Avoid charging every sibling of the host's temporary directory during vendor lookup.
        $config = ['vendor-dir' => '/qmx-missing-' . bin2hex(random_bytes(8))];
        file_put_contents('composer.json', json_encode(['config' => $config, 'autoload' => ['classmap' => ['nested/']]], \JSON_THROW_ON_ERROR));
        file_put_contents('nested/composer.json', json_encode(['config' => $config], \JSON_THROW_ON_ERROR));
    }

    private function assertControlCapture(): void
    {
        $this->check(1024, bytes: self::CONTROL_BYTES);
        self::assertFalse($this->analyzer->fallback);
        self::assertInstanceOf(AnalysisObservation::class, $this->analyzer->captured());
    }

    /** @param array<string, mixed> $options */
    #[Test]
    #[TestWith([['--suppress-path' => ['bad-path'], '--suppress-namespace' => ['bad-name']], 'bad-path'])]
    #[TestWith([['--suppress-namespace' => ['bad-name']], 'bad-name'])]
    #[TestWith([['--suppress-namespace' => ['exact:Hidden', 'regex:(']], 'regex:('])]
    #[TestWith([['--suppress-path' => [false]], '--suppress-path'])]
    #[TestWith([['--suppress-namespace' => [false]], '--suppress-namespace'])]
    #[TestWith([['--report' => false], '--report'])]
    public function itLeavesTheFirstRefusalAndVerboseDiagnosticsToCheck(array $options, string $first): void
    {
        $ordinary = $this->refusal($options, false);
        self::assertSame(3, $ordinary[0]);
        self::assertStringContainsString($first, $ordinary[1] . $ordinary[2]);
        if ($first === 'bad-name') {
            self::assertStringContainsString('Configuration loaded from:', $ordinary[2]);
        }
        self::assertSame($ordinary, $this->refusal($options, true));
        $this->check(1024);
        self::assertInstanceOf(AnalysisObservation::class, $this->analyzer->captured());
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array{int, string, string}
     */
    private function refusal(array $options, bool $observe): array
    {
        $input = new ArrayInput([
            'command' => 'check', 'paths' => ['nested'], '--format' => 'json',
            '--no-cache' => true, '--workers' => '0', '--only-rule' => ['code-smell.goto'],
            ...$options,
        ]);
        $output = new SplitStreamConsoleOutput(stderrDecorated: false, verbosity: SplitStreamConsoleOutput::VERBOSITY_VERY_VERBOSE);
        $control = self::createStub(ManifestSnapshotControlInterface::class);
        $control->method('beginInvocation')->willReturnCallback(function () use ($input, $observe): void {
            $this->manifest->beginInvocation();
            if ($observe) {
                $this->analyzer->invocation = $this->snapshot->open($input, new InstallLimits(100_000, self::CONTROL_BYTES, 1024));
            }
        });
        $application = new Application($this->diagnostics->errorStream, $this->diagnostics->refusalPresenter, static fn() => $control);
        $application->addCommand($this->command);
        $this->analyzer->calls = 0;
        try {
            $exit = $application->doRun($input, $output);
            self::assertSame($observe, $this->analyzer->invocation !== null);
            self::assertSame(0, $this->analyzer->calls);

            return [$exit, $output->standardOutputContent(), $output->errorOutputContent()];
        } finally {
            $this->analyzer->invocation?->close();
            $this->analyzer->invocation = null;
        }
    }

    #[Test]
    public function itDeclinesAnEmptyStagedReportBeforeAnalysisAndKeepsTheOrdinaryReport(): void
    {
        self::assertSame(0, ChildProcess::run(['git', 'init', '-q'], $this->root)['exitCode']);
        $ordinary = $this->check(git: true);
        self::assertSame($ordinary, $this->check(1024, git: true));
        self::assertTrue($this->analyzer->withoutVersions);
        self::assertSame(CaptureRefusal::Configuration, $this->analyzer->outcome);
        self::assertTrue($this->analyzer->fallback);
    }

    /**
     * @param array<string, list<string>> $options
     * @param array{string, list<string>}|null $change
     *
     * @return array{exit: int, stderr: string, stdout: string, violations: array<mixed>}
     */
    private function check(?int $fileLimit = null, bool $git = false, int $entries = 100_000, int $bytes = 10_000_000, array $options = [], ?array $change = null): array
    {
        $input = new ArrayInput([
            'paths' => ['nested'],
            '--format' => 'json',
            '--no-cache' => true,
            '--workers' => '0',
            '--only-rule' => ['code-smell.goto'],
            '--suppress-namespace' => self::NAMESPACES,
            ...($git ? ['--report' => 'git:staged'] : []),
            ...$options,
        ]);
        $output = new SplitStreamConsoleOutput(stderrDecorated: false, verbosity: SplitStreamConsoleOutput::VERBOSITY_VERY_VERBOSE);
        $diagnostics = null;
        if ($change !== null) {
            [$option, $replacement] = $change;
            $diagnostics = new class ($input, $option, $replacement) extends BufferedOutput {
                /** @param list<string> $replacement */
                public function __construct(private ArrayInput $input, private string $option, private array $replacement)
                {
                    parent::__construct(self::VERBOSITY_VERY_VERBOSE);
                }

                protected function doWrite(string $message, bool $newline): void
                {
                    if (str_contains($message, 'Configuration loaded from:')) {
                        $this->input->setOption($this->option, $this->replacement);
                    }
                    parent::doWrite($message, $newline);
                }
            };
            $output->setErrorOutput($diagnostics);
            $this->analyzer->beforeAnalysis = static function () use ($input, $option, $replacement): void {
                self::assertSame($replacement, $input->getOption($option));
                $input->setOption($option, $option === 'suppress-path' ? [] : self::NAMESPACES);
            };
        }
        $this->manifest->beginInvocation();
        $invocation = null;
        if ($fileLimit !== null) {
            $invocation = $this->snapshot->open($input, new InstallLimits($entries, $bytes, $fileLimit));
            self::assertNotNull($invocation);
        }
        $this->analyzer->invocation = $invocation;
        $this->analyzer->outcome = null;
        $this->analyzer->calls = 0;
        try {
            $exit = $this->command->run($input, $output);
        } finally {
            $invocation?->close();
            $this->analyzer->invocation = null;
            $this->analyzer->beforeAnalysis = null;
        }
        $stderr = preg_replace(
            ['/^\\[\\d{2}:\\d{2}:\\d{2}\\] /m', '/("(?:total_)?duration":")[0-9.]+s"/'],
            ['', '$1<elapsed>"'],
            $diagnostics?->fetch() ?? $output->errorOutputContent(),
        );
        self::assertNotNull($stderr);
        self::assertLessThan(3, $exit, $stderr);
        self::assertSame(1, $this->analyzer->calls);
        self::assertSame([], $this->manifest->observedIssues());
        $stdout = $output->standardOutputContent();
        $report = json_decode($stdout, true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($report['projectScope']);
        self::assertIsArray($report['configurationDiagnostics']);
        self::assertIsArray($report['violations']);
        self::assertIsString($report['meta']['timestamp']);
        $normalized = preg_replace(
            ['/("duration":\s*)[0-9.]+/', '/("timestamp":\s*)"\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d[+-]\d\d:\d\d"/'],
            ['$1<elapsed>', '$1<timestamp>'],
            $stdout,
            1,
        );
        self::assertNotNull($normalized);

        return [
            'exit' => $exit,
            'stderr' => $stderr,
            'stdout' => $normalized,
            'violations' => $report['violations'],
        ];
    }
}

final class SwitchableManifestReader implements ComposerManifestReaderInterface
{
    public ?ComposerManifestFacts $foreign = null;

    public function __construct(private readonly ComposerManifestReaderInterface $current) {}

    public function read(AbsolutePath $root): ComposerManifestFacts
    {
        return $this->foreign ?? $this->current->read($root);
    }
}

final class SnapshotCheckAnalyzer implements AnalysisPipelineInterface
{
    /** @var (Closure(): void)|null */
    public ?Closure $beforeAnalysis = null;
    public int $calls = 0;
    public ?CaptureInvocation $invocation = null;
    public AnalysisObservation|CaptureRefusal|null $outcome = null;
    public bool $fallback = false;
    public bool $withoutVersions = false;

    public function __construct(private readonly AnalysisPipelineInterface $ordinary) {}

    public function captured(): AnalysisObservation|CaptureRefusal|null
    {
        return $this->outcome;
    }

    public function analyze(
        RunConfiguration $configuration,
        MetricRequirement $requirement = MetricRequirement::Required,
        ?MovementRequest $movement = null,
        ?string $explainSubject = null,
    ): AnalysisResult {
        ++$this->calls;
        $this->beforeAnalysis?->__invoke();
        $this->withoutVersions = $configuration->sourceVersions === [];
        $this->fallback = false;
        if ($this->invocation !== null) {
            $capture = $this->invocation->analyze($configuration, $requirement);
            if (\is_array($capture)) {
                [$result, $this->outcome] = $capture;

                return $result;
            }
            $this->outcome = $capture;
            $this->fallback = true;
        }

        return $this->ordinary->analyze($configuration, $requirement, $movement, $explainSubject);
    }
}
