<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Console\Functional;

use Exception;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\ProjectManifest\Contract\ManifestSnapshotControlInterface;
use Qualimetrix\Analysis\Run\Contract\DirectiveAudit\DirectiveAuditInterface;
use Qualimetrix\Analysis\Run\Contract\Observation\ObservedAnalysisInterface;
use Qualimetrix\Analysis\Run\Contract\Pipeline\AnalysisPipelineInterface;
use Qualimetrix\Core\Environment\EnvironmentFailureInterface;
use Qualimetrix\Core\FileTarget\FileTargetFailure;
use Qualimetrix\Core\FileTarget\FileTargetFailureKind;
use Qualimetrix\Infrastructure\Console\Answer\AnswerDelivery;
use Qualimetrix\Infrastructure\Console\Check\CheckCommand;
use Qualimetrix\Infrastructure\Console\Directives\DirectivesCommand;
use Qualimetrix\Infrastructure\Console\Profile\ProfilePresenter;
use Qualimetrix\Infrastructure\Console\Refusal\RefusalPresenter;
use Qualimetrix\Infrastructure\Console\RunSetup\Input\AnalysisPreflight;
use Qualimetrix\Infrastructure\Console\Snapshot\Export\SnapshotExportCommand;
use Qualimetrix\Infrastructure\Console\Terminal\Diagnostics\ErrorStream;
use Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory;
use Qualimetrix\Infrastructure\Profiler\Contract\ProfileReportInterface;
use Qualimetrix\Subprocess\ChildProcess;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\Console\Tester\CommandTester;

require_once \dirname(__DIR__, 4) . '/scripts/subprocess/ChildProcess.php';

#[CoversClass(CheckCommand::class)]
#[CoversClass(SnapshotExportCommand::class)]
#[CoversClass(DirectivesCommand::class)]
final class FileTargetExitRoutingTest extends TestCase
{
    private string $directory;
    private string $cacheDirectory;
    private string $originalCwd;

    protected function setUp(): void
    {
        $cwd = getcwd();
        self::assertNotFalse($cwd);
        $this->originalCwd = $cwd;
        // The shared history root requires a physical parent, including on macOS (/var -> /private/var).
        $this->directory = realpath(sys_get_temp_dir()) . '/qmx-target-exit-' . bin2hex(random_bytes(6));
        $this->cacheDirectory = $this->directory . '-cache';
        mkdir($this->directory, 0o755, true);
        mkdir($this->cacheDirectory, 0o755, true);
        file_put_contents($this->directory . '/Source.php', '<?php namespace Demo; final class Source {}');
        chdir($this->directory);
    }

    protected function tearDown(): void
    {
        chdir($this->originalCwd);
        self::remove($this->directory);
        self::remove($this->cacheDirectory);
    }

    /** @return iterable<string, array{list<string>, string, string}> */
    public static function stagedDoorsWithoutPcntl(): iterable
    {
        yield 'report' => [['check', 'Source.php', '--format=json', '--output=report.json'], 'report.json', 'summary'];
        yield 'profile' => [['check', 'Source.php', '--format=json', '--profile=profile.json'], 'profile.json', 'spans'];
        yield 'graph' => [['snapshot:export', '--path=Source.php', '--format=json', '--output=graph.json'], 'graph.json', 'nodes'];
        yield 'baseline' => [['baseline:generate', 'baseline.json', 'Source.php'], 'baseline.json', 'entries'];
    }

    /** @param list<string> $arguments */
    #[Test]
    #[DataProvider('stagedDoorsWithoutPcntl')]
    public function itPublishesCompleteDocumentsAtEveryStagedDoorWithoutPcntl(array $arguments, string $file, string $key): void
    {
        $root = \dirname(__DIR__, 4);
        $result = ChildProcess::run([
            \PHP_BINARY, '-d', 'disable_functions=pcntl_signal,pcntl_signal_get_handler,pcntl_async_signals',
            $root . '/bin/qmx', ...$arguments, '--no-cache', '--no-progress', '--workers=0',
        ]);
        self::assertSame(0, $result['exitCode'], $result['stderr'] . $result['stdout']);
        $bytes = file_get_contents($this->directory . '/' . $file);
        self::assertIsString($bytes);
        $document = json_decode($bytes, true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($document);
        self::assertArrayHasKey($key, $document);
        self::assertSame([], glob($this->directory . '/.qmx-*'));
    }

    /** @return iterable<string, array{class-string<CheckCommand|SnapshotExportCommand>, string}> */
    public static function provideExposedTargets(): iterable
    {
        yield 'check output' => [CheckCommand::class, '--output'];
        yield 'check profile' => [CheckCommand::class, '--profile'];
        yield 'check log' => [CheckCommand::class, '--log-file'];
        yield 'graph output' => [SnapshotExportCommand::class, '--output'];
    }

    /** @param class-string<CheckCommand|SnapshotExportCommand> $commandClass */
    #[Test]
    #[DataProvider('provideExposedTargets')]
    public function itReportsEachExposedTargetBeforeAnalysis(string $commandClass, string $option): void
    {
        $parent = $this->directory . '/open<tag>';
        mkdir($parent, 0o755);
        chmod($parent, 0o777);
        $target = $parent . '/target.json';
        file_put_contents($target, 'KEEP');
        $observer = new class {
            public ?CommandTester $tester = null;
            public ?string $warnings = null;
        };
        $contract = $commandClass === CheckCommand::class
            ? AnalysisPipelineInterface::class
            : ObservedAnalysisInterface::class;
        $analyzer = self::createStub($contract);
        $analyzer->method($contract === ObservedAnalysisInterface::class ? 'analyzeObserved' : 'analyze')->willReturnCallback(static function () use ($observer): never {
            if ($observer->tester === null) {
                throw new LogicException('Tester must be ready before analysis.');
            }
            $observer->warnings = $observer->tester->getErrorOutput();
            throw new RuntimeException('Stop after observing pre-analysis diagnostics.');
        });
        if ($analyzer instanceof ObservedAnalysisInterface) {
            $command = $this->snapshotExport($analyzer);
        } else {
            $original = (new ContainerFactory())->create()->get(CheckCommand::class);
            self::assertInstanceOf(CheckCommand::class, $original);
            $command = \Qualimetrix\Tests\Infrastructure\Console\Support\CheckCommandFixture::replace($original, ['analyzer' => $analyzer]);
        }
        $tester = new CommandTester($command);
        $observer->tester = $tester;
        $tester->execute([
            ($command instanceof SnapshotExportCommand ? '--path' : 'paths') => [$this->directory . '/Source.php'],
            '--workers' => '0', '--no-cache' => true, '--format' => 'json',
            $option => $target,
        ], ['capture_stderr_separately' => true]);

        self::assertSame(5, $tester->getStatusCode(), $tester->getDisplay() . $tester->getErrorOutput());
        $observed = $observer->warnings;
        self::assertIsString($observed);
        self::assertStringContainsString('Warning:', $observed);
        self::assertStringContainsString($option, $observed);
        self::assertStringContainsString($target, $observed);
        self::assertStringContainsString('open<tag>', $observed);
        self::assertStringContainsString('others', $observed);
    }

    #[Test]
    public function itLeavesOutputLogAndCacheUntouchedWhenTheLateScopeIsInvalid(): void
    {
        $output = $this->directory . '/report.json';
        $log = $this->directory . '/run.log';
        $cacheEntry = $this->cacheDirectory . '/entry.cache';
        file_put_contents($output, 'KEEP REPORT');
        file_put_contents($cacheEntry, 'KEEP CACHE');
        $command = (new ContainerFactory())->create()->get(CheckCommand::class);
        self::assertInstanceOf(CheckCommand::class, $command);
        $tester = new CommandTester($command);
        $tester->execute([
            'paths' => [$this->directory . '/Source.php'],
            '--format' => 'json',
            '--workers' => '0',
            '--output' => $output,
            '--log-file' => $log,
            '--cache-dir' => $this->cacheDirectory,
            '--clear-cache' => true,
            '--report' => 'git:staged',
        ], ['capture_stderr_separately' => true]);

        self::assertSame(3, $tester->getStatusCode(), $tester->getDisplay() . $tester->getErrorOutput());
        $envelope = json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($envelope);
        self::assertStringContainsString('git', $envelope['error']);
        self::assertSame('KEEP REPORT', file_get_contents($output));
        self::assertFileDoesNotExist($log);
        self::assertSame('KEEP CACHE', file_get_contents($cacheEntry));
        self::assertStringNotContainsString('Cache cleared.', $tester->getErrorOutput());
    }

    #[Test]
    public function itClearsAnExistingCacheAndWritesAnUnrelatedReport(): void
    {
        mkdir($this->directory . '/cache2');
        $output = $this->directory . '/cache2/report.json';
        $cacheEntry = $this->cacheDirectory . '/entry.cache';
        file_put_contents($cacheEntry, 'OLD CACHE');
        $ownedKey = str_repeat('a', 64);
        (new \Qualimetrix\Infrastructure\Cache\FileCache(\Qualimetrix\Core\Path\AbsolutePath::fromString($this->cacheDirectory)))->set($ownedKey, []);
        $ownedEntries = glob($this->cacheDirectory . '/ast-v*/aa/' . $ownedKey);
        self::assertIsArray($ownedEntries);
        self::assertCount(1, $ownedEntries);
        $command = (new ContainerFactory())->create()->get(CheckCommand::class);
        self::assertInstanceOf(CheckCommand::class, $command);
        $tester = new CommandTester($command);
        $tester->execute([
            'paths' => [$this->directory . '/Source.php'], '--format' => 'json', '--workers' => '0',
            '--output' => $output, '--cache-dir' => $this->cacheDirectory, '--clear-cache' => true,
            '--no-cache' => true,
        ], ['capture_stderr_separately' => true]);
        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay() . $tester->getErrorOutput());
        self::assertStringContainsString('Cache cleared.', $tester->getErrorOutput());
        self::assertSame('OLD CACHE', file_get_contents($cacheEntry));
        self::assertSame([], glob($this->cacheDirectory . '/ast-v*/aa/' . $ownedKey));
        self::assertIsArray(json_decode((string) file_get_contents($output), true, flags: \JSON_THROW_ON_ERROR));
    }

    /** @return iterable<string, array{bool}> */
    public static function cacheContainmentTargets(): iterable
    {
        yield 'existing report' => [true];
        yield 'absent report and its prepared sibling' => [false];
    }

    #[Test]
    #[DataProvider('cacheContainmentTargets')]
    public function itRefusesToClearTheCacheContainingTheRequestedReport(bool $existing): void
    {
        $output = $this->cacheDirectory . '/report.json';
        $cacheEntry = $this->cacheDirectory . '/entry.cache';
        if ($existing) {
            file_put_contents($output, 'KEEP REPORT');
        }
        file_put_contents($cacheEntry, 'KEEP CACHE');
        $command = (new ContainerFactory())->create()->get(CheckCommand::class);
        self::assertInstanceOf(CheckCommand::class, $command);
        $tester = new CommandTester($command);
        $tester->execute([
            'paths' => [$this->directory . '/Source.php'],
            '--format' => 'json',
            '--workers' => '0',
            '--output' => $output,
            '--cache-dir' => $this->cacheDirectory,
            '--clear-cache' => true,
        ], ['capture_stderr_separately' => true]);

        self::assertSame(3, $tester->getStatusCode(), $tester->getDisplay() . $tester->getErrorOutput());
        self::assertStringContainsString('cache directory contains a claimed output target', $tester->getDisplay() . $tester->getErrorOutput());
        if ($existing) {
            self::assertSame('KEEP REPORT', file_get_contents($output));
        } else {
            self::assertFileDoesNotExist($output);
            self::assertSame(['entry.cache'], array_values(array_diff((array) scandir($this->cacheDirectory), ['.', '..'])));
        }
        self::assertSame('KEEP CACHE', file_get_contents($cacheEntry));
        self::assertStringNotContainsString('Report written', $tester->getErrorOutput());
    }

    #[Test]
    public function itRefusesToClearTheCacheContainingTheResolvedReportReferent(): void
    {
        $referent = $this->cacheDirectory . '/report.json';
        $link = $this->directory . '/report-link.json';
        $cacheEntry = $this->cacheDirectory . '/entry.cache';
        file_put_contents($referent, 'KEEP REPORT');
        file_put_contents($cacheEntry, 'KEEP CACHE');
        symlink($referent, $link);
        $command = (new ContainerFactory())->create()->get(CheckCommand::class);
        self::assertInstanceOf(CheckCommand::class, $command);
        $tester = new CommandTester($command);
        $tester->execute([
            'paths' => [$this->directory . '/Source.php'],
            '--format' => 'json',
            '--workers' => '0',
            '--output' => $link,
            '--cache-dir' => $this->cacheDirectory,
            '--clear-cache' => true,
        ], ['capture_stderr_separately' => true]);

        self::assertSame(3, $tester->getStatusCode(), $tester->getDisplay() . $tester->getErrorOutput());
        self::assertStringContainsString('cache directory contains a claimed output target', $tester->getDisplay() . $tester->getErrorOutput());
        self::assertSame('KEEP REPORT', file_get_contents($referent));
        self::assertSame('KEEP CACHE', file_get_contents($cacheEntry));
        self::assertTrue(is_link($link));
    }

    #[Test]
    public function itClassifiesAnUnsupportedGraphTargetWithoutWritingAReport(): void
    {
        $command = (new ContainerFactory())->create()->get(SnapshotExportCommand::class);
        self::assertInstanceOf(SnapshotExportCommand::class, $command);
        $tester = new CommandTester($command);
        $tester->execute([
            '--path' => [$this->directory . '/Source.php'],
            '--format' => 'json',
            '--output' => 'other-scheme://report.json',
        ], ['capture_stderr_separately' => true]);

        self::assertSame(3, $tester->getStatusCode(), $tester->getDisplay() . $tester->getErrorOutput());
        $envelope = json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($envelope);
        self::assertStringContainsString('--output', $envelope['error']);
        self::assertSame(['Source.php'], array_values(array_diff((array) scandir($this->directory), ['.', '..'])));
    }

    #[Test]
    public function itClassifiesRawFileFailureBeforeCheckReport(): void
    {
        $analyzer = self::createStub(AnalysisPipelineInterface::class);
        $analyzer->method('analyze')->willThrowException(self::fileFailure());
        $original = (new ContainerFactory())->create()->get(CheckCommand::class);
        self::assertInstanceOf(CheckCommand::class, $original);
        $property = static fn(string $name): mixed => (new ReflectionProperty(CheckCommand::class, $name))->getValue($original);
        $command = \Qualimetrix\Tests\Infrastructure\Console\Support\CheckCommandFixture::replace($original, [
            'analyzer' => $analyzer,
            'runtimeConfigurator' => $property('runtimeConfigurator'),
            'checkScopeResolver' => $property('checkScopeResolver'),
            'configurationInputAdapter' => $property('configurationInputAdapter'),
            'configurationResolvers' => $property('configurationResolvers'),
            'runTargetSession' => $property('runTargetSession'),
        ]);

        $this->assertRefusalRoutes($command, ['--workers' => '0', '--no-cache' => true]);
    }

    #[Test]
    public function itPreservesTheAnalysisFailureWhenTheProfileIsALateInput(): void
    {
        $target = $this->directory . '/installed.json';
        file_put_contents($target, '[]');
        $stat = stat($target);
        self::assertIsArray($stat);
        $original = (new ContainerFactory())->create()->get(CheckCommand::class);
        self::assertInstanceOf(CheckCommand::class, $original);
        $stream = (new ReflectionProperty(CheckCommand::class, 'errorStream'))->getValue($original);
        self::assertInstanceOf(ErrorStream::class, $stream);
        $analyzer = self::createStub(AnalysisPipelineInterface::class);
        $analyzer->method('analyze')->willReturnCallback(static function () use ($stream, $stat): never {
            $stream->channels()->protectedFiles->observeInput($stat['dev'], $stat['ino']);
            throw new RuntimeException('Primary analysis failure');
        });
        $command = \Qualimetrix\Tests\Infrastructure\Console\Support\CheckCommandFixture::replace($original, ['analyzer' => $analyzer]);
        $tester = new CommandTester($command);
        $tester->execute([
            'paths' => ['Source.php'],
            '--format' => 'json',
            '--profile' => $target,
            '--workers' => '0',
            '--no-cache' => true,
        ], ['capture_stderr_separately' => true]);
        self::assertSame('[]', file_get_contents($target));
        self::assertSame(5, $tester->getStatusCode(), $tester->getDisplay() . $tester->getErrorOutput());
        self::assertStringContainsString('Primary analysis failure', $tester->getDisplay());
        self::assertStringContainsString('Composer installation input', $tester->getErrorOutput());
        self::assertStringContainsString('"' . $target . '"', $tester->getErrorOutput());
    }

    #[Test]
    public function itClassifiesEnvironmentFailureBeforeCheckReport(): void
    {
        $target = $this->directory . '/profile.json';
        file_put_contents($target, 'OLD PROFILE');
        $profile = self::createStub(ProfileReportInterface::class);
        $profile->method('isEnabled')->willReturn(true);
        $profile->method('export')->willThrowException(self::fileFailure($target));
        $original = (new ContainerFactory())->create()->get(CheckCommand::class);
        self::assertInstanceOf(CheckCommand::class, $original);
        $delivery = (new ReflectionProperty(CheckCommand::class, 'reportDelivery'))->getValue($original);
        self::assertInstanceOf(\Qualimetrix\Infrastructure\Console\CheckReport\CheckReportDelivery::class, $delivery);
        $part = static fn(string $name): mixed => (new ReflectionProperty($delivery::class, $name))->getValue($delivery);
        $errorStream = (new ReflectionProperty(CheckCommand::class, 'errorStream'))->getValue($original);
        self::assertInstanceOf(ErrorStream::class, $errorStream);
        $profilePresenter = $part('profile');
        $profiler = (new ReflectionProperty($profilePresenter::class, 'profiler'))->getValue($profilePresenter);
        $replacement = new \Qualimetrix\Infrastructure\Console\CheckReport\CheckReportDelivery($part('contexts'), $part('projection'), $part('renderer'), $part('publication'), new ProfilePresenter($profile, $errorStream, $profiler));
        $dependency = static fn(string $name): mixed => (new ReflectionProperty(CheckCommand::class, $name))->getValue($original);
        $command = \Qualimetrix\Tests\Infrastructure\Console\Support\CheckCommandFixture::replace($original, [
            'analyzer' => $dependency('analyzer'),
            'runtimeConfigurator' => $dependency('runtimeConfigurator'),
            'checkScopeResolver' => $dependency('checkScopeResolver'),
            'configurationInputAdapter' => $dependency('configurationInputAdapter'),
            'configurationResolvers' => $dependency('configurationResolvers'),
            'runTargetSession' => $dependency('runTargetSession'),
            'reportDelivery' => $replacement,
        ]);
        $tester = new CommandTester($command);
        $tester->execute([
            'paths' => [$this->directory . '/Source.php'],
            '--format' => 'json',
            '--workers' => '0',
            '--no-cache' => true,
            '--profile' => $target,
        ], ['capture_stderr_separately' => true]);

        self::assertSame(3, $tester->getStatusCode(), $tester->getDisplay() . $tester->getErrorOutput());
        $report = json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($report);
        self::assertArrayHasKey('error', $report);
        self::assertArrayNotHasKey('summary', $report);
        self::assertStringContainsString('Environment error:', $report['error']);
        self::assertStringContainsString($target, $report['error']);
        self::assertSame('', $tester->getErrorOutput());
        self::assertSame('OLD PROFILE', file_get_contents($target));
    }

    #[Test]
    public function itReportsProfileExportAndCleanupFailuresBeforeJsonReport(): void
    {
        if (\function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('Directory permissions do not bind root.');
        }

        $profileDirectory = $this->directory . '/profile';
        mkdir($profileDirectory, 0o755);
        $target = $profileDirectory . '/profile.json';
        file_put_contents($target, 'OLD PROFILE');
        $sourceRoot = \dirname(__DIR__, 4);
        $script = <<<'PHP'
            require $argv[1];

            $parent = $argv[2];
            $target = $argv[3];
            $container = (new \Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory())->create();
            $original = $container->get(\Qualimetrix\Infrastructure\Console\Check\CheckCommand::class);
            $part = static fn(string $name): mixed => (new \ReflectionProperty(\Qualimetrix\Infrastructure\Console\Check\CheckCommand::class, $name))->getValue($original);
            $delivery = $part('reportDelivery');
            $deliveryPart = static fn(string $name): mixed => (new \ReflectionProperty($delivery::class, $name))->getValue($delivery);
            $errorStream = $part('errorStream');
            $profilePresenter = $deliveryPart('profile');
            $profiler = (new \ReflectionProperty($profilePresenter::class, 'profiler'))->getValue($profilePresenter);
            $profile = new class ($parent, $target) implements \Qualimetrix\Infrastructure\Profiler\Contract\ProfileReportInterface {
                public function __construct(private readonly string $parent, private readonly string $target) {}

                public function isEnabled(): bool { return true; }

                public function summary(): \Qualimetrix\Infrastructure\Profiler\Contract\ProfileSummary
                {
                    throw new \LogicException('Profile summary was not requested');
                }

                public function export(\Qualimetrix\Infrastructure\Profiler\Contract\ProfileFormat $format): string
                {
                    $staged = array_filter((array) scandir($this->parent), static fn(string $name): bool => str_starts_with($name, '.qmx-'));
                    if (\count($staged) !== 1 || !chmod($this->parent, 0o555)) {
                        throw new \LogicException('Claimed profile target was not prepared');
                    }

                    throw new \Qualimetrix\Core\FileTarget\FileTargetFailure(
                        \Qualimetrix\Core\FileTarget\FileTargetFailureKind::Unopenable,
                        $this->target,
                        'primary profile delivery failure',
                    );
                }
            };
            $replacement = new \Qualimetrix\Infrastructure\Console\CheckReport\CheckReportDelivery($deliveryPart('contexts'), $deliveryPart('projection'), $deliveryPart('renderer'), $deliveryPart('publication'), new \Qualimetrix\Infrastructure\Console\Profile\ProfilePresenter($profile, $errorStream, $profiler));
            $command = \Qualimetrix\Tests\Infrastructure\Console\Support\CheckCommandFixture::replace($original, ['reportDelivery' => $replacement]);
            $app = new \Qualimetrix\Infrastructure\Console\Application\Application(
                $errorStream,
                $container->get(\Qualimetrix\Infrastructure\Console\Refusal\RefusalPresenter::class),
                static fn() => new \Qualimetrix\Infrastructure\Composer\ComposerManifestReader(),
            );
            $app->addCommand($command);
            exit($app->run(
                new \Symfony\Component\Console\Input\ArgvInput([
                    'qmx', 'check', 'Source.php', '--format=json', '--workers=0', '--no-cache', '--profile=' . $target,
                ]),
                new \Symfony\Component\Console\Output\ConsoleOutput(),
            ));
            PHP;

        try {
            $run = ChildProcess::run([
                \PHP_BINARY,
                '-r',
                $script,
                '--',
                $sourceRoot . '/vendor/autoload.php',
                $profileDirectory,
                $target,
            ], $this->directory);

            self::assertSame(3, $run['exitCode'], $run['stdout'] . $run['stderr']);
            self::assertJson($run['stdout'], 'The profile failure must publish one JSON refusal.');
            /** @var array<string, mixed> $report */
            $report = json_decode($run['stdout'], true, flags: \JSON_THROW_ON_ERROR);
            self::assertArrayHasKey('error', $report);
            self::assertArrayNotHasKey('summary', $report);
            self::assertStringContainsString('primary profile delivery failure', $run['stderr']);
            self::assertStringContainsString('cannot remove the temporary file', $report['error']);
            self::assertStringContainsString('unlink(', $report['error']);
            self::assertSame('OLD PROFILE', file_get_contents($target));
            $entries = scandir($profileDirectory);
            self::assertIsArray($entries);
            self::assertCount(1, array_filter($entries, static fn(string $name): bool => str_starts_with($name, '.qmx-')));
        } finally {
            chmod($profileDirectory, 0o755);
        }
    }

    #[Test]
    public function itClassifiesRawFileFailureAtGraphExit(): void
    {
        $analyzer = $this->createMock(ObservedAnalysisInterface::class);
        $analyzer->expects(self::exactly(2))->method('analyzeObserved')->willThrowException(self::fileFailure());
        $this->assertRefusalRoutes($analyzer, humanFormat: 'dot');
    }

    private function snapshotExport(ObservedAnalysisInterface $analysis): SnapshotExportCommand
    {
        $container = (new ContainerFactory())->configure();
        $container->removeAlias(ObservedAnalysisInterface::class);
        $container->register(ObservedAnalysisInterface::class)->setSynthetic(true)->setPublic(true);
        $container->compile();
        $container->set(ObservedAnalysisInterface::class, $analysis);
        $manifest = $container->get(ManifestSnapshotControlInterface::class);
        self::assertInstanceOf(ManifestSnapshotControlInterface::class, $manifest);
        $manifest->beginInvocation();
        $command = $container->get(SnapshotExportCommand::class);
        self::assertInstanceOf(SnapshotExportCommand::class, $command);

        return $command;
    }

    #[Test]
    public function itKeepsAnExplicitStandardOutputGraphAsOneJsonDocumentWhenCleanupFails(): void
    {
        $sourceRoot = \dirname(__DIR__, 4);
        $script = <<<'PHP'
            require $argv[1];

            $container = (new \Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory())->create();
            $original = $container->get(\Qualimetrix\Infrastructure\Console\Snapshot\Export\SnapshotExportCommand::class);
            $part = static fn(string $name): mixed => (new \ReflectionProperty(\Qualimetrix\Infrastructure\Console\Snapshot\Export\SnapshotExportCommand::class, $name))->getValue($original);
            $errorStream = $part('diagnostics');
            $presenter = new \Qualimetrix\Infrastructure\Console\Refusal\RefusalPresenter($errorStream);
            $factory = new class implements \Qualimetrix\Infrastructure\Logging\Contract\LoggerFactoryInterface {
                public function create(\Symfony\Component\Console\Output\OutputInterface $diagnostics, ?string $logFile, ?string $level): \Psr\Log\LoggerInterface
                {
                    return new \Psr\Log\NullLogger();
                }

                public function attachFileTarget(\Qualimetrix\Core\FileTarget\Publication\HeldTarget $target, ?\Closure $canAppend = null): void {}

                public function settle(): void {}

                public function reset(): void
                {
                    throw new \InvalidArgumentException('graph cleanup failed');
                }
            };
            $session = new \Qualimetrix\Infrastructure\Console\RunTarget\RunTargetSession(
                new \Qualimetrix\Infrastructure\Console\RunTarget\RunTargets($factory, \Qualimetrix\Infrastructure\Console\Exhaustion\OutOfMemoryHint::register()),
                $presenter,
            );
            $command = new \Qualimetrix\Infrastructure\Console\Snapshot\Export\SnapshotExportCommand(
                $part('session'),
                $session,
                $part('projection'),
                $presenter,
                $errorStream,
            );
            $app = new \Qualimetrix\Infrastructure\Console\Application\Application(
                $errorStream,
                $presenter,
                static fn() => $container->get(\Qualimetrix\Analysis\ProjectManifest\Contract\ManifestSnapshotControlInterface::class),
            );
            $app->addCommand($command);
            exit($app->run(
                new \Symfony\Component\Console\Input\ArgvInput([
                    'qmx', 'snapshot:export', '--path=Source.php', '--format=json', '--output=php://stdout', '--workers=0', '--no-cache',
                ]),
                new \Symfony\Component\Console\Output\ConsoleOutput(),
            ));
            PHP;

        $run = ChildProcess::run([
            \PHP_BINARY,
            '-r',
            $script,
            '--',
            $sourceRoot . '/vendor/autoload.php',
        ], $this->directory);

        self::assertSame(5, $run['exitCode'], $run['stdout'] . $run['stderr']);
        self::assertJson($run['stdout'], 'A second JSON refusal followed the completed graph.');
        /** @var array<string, mixed> $graph */
        $graph = json_decode($run['stdout'], true, flags: \JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('meta', $graph);
        self::assertArrayHasKey('nodes', $graph);
        self::assertArrayNotHasKey('error', $graph);
        self::assertStringContainsString('Internal error:', $run['stderr']);
        self::assertStringContainsString('graph cleanup failed', $run['stderr']);
    }

    #[Test]
    public function itClassifiesRawFileFailureAtDirectivesExit(): void
    {
        $audit = self::createStub(DirectiveAuditInterface::class);
        $audit->method('auditDirectives')->willThrowException(new class ('storage unavailable') extends Exception implements EnvironmentFailureInterface {});
        $original = (new ContainerFactory())->create()->get(DirectivesCommand::class);
        self::assertInstanceOf(DirectivesCommand::class, $original);
        $preflight = (new ReflectionProperty(DirectivesCommand::class, 'preflight'))->getValue($original);
        self::assertInstanceOf(AnalysisPreflight::class, $preflight);
        $errorStream = new ErrorStream();

        $this->assertRefusalRoutes(new DirectivesCommand($audit, $preflight, new AnswerDelivery(new RefusalPresenter($errorStream))));
    }

    /** @param array<string, mixed> $options */
    private function assertRefusalRoutes(\Symfony\Component\Console\Command\Command|ObservedAnalysisInterface $subject, array $options = [], string $humanFormat = 'text'): void
    {
        foreach (['json', $humanFormat] as $format) {
            $command = $subject instanceof ObservedAnalysisInterface ? $this->snapshotExport($subject) : $subject;
            $tester = new CommandTester($command);
            $tester->execute([
                ($command instanceof SnapshotExportCommand ? '--path' : 'paths') => [$this->directory . '/Source.php'],
                '--format' => $format,
                ...$options,
            ], ['capture_stderr_separately' => true]);

            self::assertSame(3, $tester->getStatusCode(), $tester->getDisplay() . $tester->getErrorOutput());
            if ($format === 'json') {
                self::assertSame('', $tester->getErrorOutput());
                $envelope = json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
                self::assertSame(3, $envelope['exit_code']);
                self::assertStringContainsString('Environment error:', $envelope['error']);
                self::assertNull($envelope['source']);
            } else {
                self::assertSame('', $tester->getDisplay());
                self::assertStringContainsString('Environment error:', $tester->getErrorOutput());
            }
        }
    }

    private static function fileFailure(string $spelling = 'report.json'): FileTargetFailure
    {
        return new FileTargetFailure(FileTargetFailureKind::Unopenable, $spelling, 'storage unavailable');
    }

    private static function remove(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            foreach (array_diff((array) scandir($path), ['.', '..']) as $entry) {
                self::remove($path . '/' . $entry);
            }
            rmdir($path);

            return;
        }
        unlink($path);
    }
}
