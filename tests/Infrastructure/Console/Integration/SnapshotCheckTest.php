<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Console\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\ProjectManifest\Contract\ManifestSnapshotControlInterface;
use Qualimetrix\Analysis\Run\Contract\Configuration\RunConfiguration;
use Qualimetrix\Analysis\Run\Contract\Movement\MovementRequest;
use Qualimetrix\Analysis\Run\Contract\Pipeline\AnalysisPipelineInterface;
use Qualimetrix\Analysis\Run\Contract\Pipeline\AnalysisResult;
use Qualimetrix\Analysis\Run\Contract\Pipeline\MetricRequirement;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\AnalysisObservation;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\CaptureRefusal;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallLimits;
use Qualimetrix\Infrastructure\Console\Check\CheckCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\CaptureInvocation;
use Qualimetrix\Infrastructure\Console\Snapshot\SnapshotAnalysis;
use Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory;
use Qualimetrix\Subprocess\ChildProcess;
use Qualimetrix\Tests\Infrastructure\Console\Support\SplitStreamConsoleOutput;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Filesystem\Filesystem;

require_once \dirname(__DIR__, 4) . '/scripts/subprocess/ChildProcess.php';

#[CoversClass(SnapshotAnalysis::class)]
#[CoversClass(CaptureInvocation::class)]
final class SnapshotCheckTest extends TestCase
{
    private const array NAMESPACES = ['subtree:Hidden', 'subtree:Excluded'];

    private string $cwd;
    private string $root;
    private CheckCommand $command;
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

        $container = (new ContainerFactory())->configure();
        $container->getDefinition(SnapshotAnalysis::class)->setPublic(true);
        $container->register(SnapshotCheckAnalyzer::class)->setAutowired(true)->setPublic(true);
        $container->getDefinition(CheckCommand::class)->setArgument('$analyzer', new Reference(SnapshotCheckAnalyzer::class));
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
    public function itFallsBackOnceWhenRepeatableOptionsExhaustObservationBeforeAnalysis(): void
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
    public function itDeclinesAnEmptyStagedReportBeforeAnalysisAndKeepsTheOrdinaryReport(): void
    {
        self::assertSame(0, ChildProcess::run(['git', 'init', '-q'], $this->root)['exitCode']);
        $ordinary = $this->check(git: true);
        self::assertSame($ordinary, $this->check(1024, git: true));
        self::assertTrue($this->analyzer->withoutVersions);
        self::assertSame(CaptureRefusal::Configuration, $this->analyzer->outcome);
        self::assertTrue($this->analyzer->fallback);
    }

    /** @return array{exit: int, stderr: string, projectScope: array<mixed>, configurationDiagnostics: array<mixed>, violations: array<mixed>} */
    private function check(?int $fileLimit = null, bool $git = false, int $entries = 100_000, int $bytes = 10_000_000): array
    {
        $input = new ArrayInput([
            'paths' => ['nested'],
            '--format' => 'json',
            '--no-cache' => true,
            '--workers' => '0',
            '--only-rule' => ['code-smell.goto'],
            '--suppress-namespace' => self::NAMESPACES,
            ...($git ? ['--report' => 'git:staged'] : []),
        ]);
        $output = new SplitStreamConsoleOutput(stderrDecorated: false, verbosity: SplitStreamConsoleOutput::VERBOSITY_VERY_VERBOSE);
        $this->manifest->beginInvocation();
        $invocation = null;
        if ($fileLimit !== null) {
            $invocation = $this->snapshot->open($input, new InstallLimits($entries, $bytes, $fileLimit));
            self::assertNotNull($invocation);
        }
        $this->analyzer->invocation = $invocation;
        $this->analyzer->outcome = null;
        try {
            $exit = $this->command->run($input, $output);
        } finally {
            $invocation?->close();
            $this->analyzer->invocation = null;
        }
        $stderr = preg_replace(
            ['/^\\[\\d{2}:\\d{2}:\\d{2}\\] /m', '/("(?:total_)?duration":")[0-9.]+s"/'],
            ['', '$1<elapsed>"'],
            $output->errorOutputContent(),
        );
        self::assertNotNull($stderr);
        self::assertLessThan(3, $exit, $stderr);
        self::assertSame([], $this->manifest->observedIssues());
        $report = json_decode($output->standardOutputContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($report['projectScope']);
        self::assertIsArray($report['configurationDiagnostics']);
        self::assertIsArray($report['violations']);

        return [
            'exit' => $exit,
            'stderr' => $stderr,
            'projectScope' => $report['projectScope'],
            'configurationDiagnostics' => $report['configurationDiagnostics'],
            'violations' => $report['violations'],
        ];
    }
}

final class SnapshotCheckAnalyzer implements AnalysisPipelineInterface
{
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
    ): AnalysisResult {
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

        return $this->ordinary->analyze($configuration, $requirement, $movement);
    }
}
