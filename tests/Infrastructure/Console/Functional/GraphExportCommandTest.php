<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Console\Functional;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Qualimetrix\Analysis\Run\Contract\DependencyGraph\DependencyGraphAnalysisResult;
use Qualimetrix\Analysis\Run\Contract\DependencyGraph\DependencyGraphAnalyzerInterface;
use Qualimetrix\Core\ProductIdentity;
use Qualimetrix\Infrastructure\Console\GraphExport\GraphExportCommand;
use Qualimetrix\Infrastructure\Console\Refusal\RefusalPresenter;
use Qualimetrix\Infrastructure\Console\RunSetup\Input\AnalysisPreflight;
use Qualimetrix\Infrastructure\Console\RunTarget\RunTargets;
use Qualimetrix\Infrastructure\Console\RunTarget\RunTargetSession;
use Qualimetrix\Infrastructure\Console\Terminal\Diagnostics\ErrorStream;
use Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory;
use Qualimetrix\Infrastructure\Logging\LoggerFactory;
use Qualimetrix\Reporting\GraphProjection\DependencyGraphProjector;
use Qualimetrix\Tests\TestSupport\Logging\Support\RecordingLogger;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Exception\InvalidOptionException;
use Symfony\Component\Console\Tester\CommandTester;

#[CoversClass(GraphExportCommand::class)]
final class GraphExportCommandTest extends TestCase
{
    private string $tempDir;
    private ?GraphExportCommand $containerCommand = null;
    private string $originalMemoryLimit;

    private string $originalCwd;

    protected function setUp(): void
    {
        // Create temporary directory for test files
        $this->tempDir = sys_get_temp_dir() . '/qmx-test-' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0777, true);
        $this->originalMemoryLimit = (string) \ini_get('memory_limit');
        $cwd = getcwd();
        self::assertNotFalse($cwd);
        $this->originalCwd = $cwd;
        chdir($this->tempDir);
    }

    protected function tearDown(): void
    {
        ini_set('memory_limit', $this->originalMemoryLimit);
        chdir($this->originalCwd);
        // Clean up temporary directory
        if (is_dir($this->tempDir)) {
            $this->removeDirectory($this->tempDir);
        }
        if (is_dir($this->tempDir . '-cache')) {
            $this->removeDirectory($this->tempDir . '-cache');
        }
    }

    #[Test]
    public function itExportsDependencyGraphToDotFormat(): void
    {
        // Create test PHP files with dependencies
        $classA = $this->tempDir . '/ClassA.php';
        file_put_contents($classA, '<?php namespace Test; class ClassA { public function useB(ClassB $b) {} }');

        $classB = $this->tempDir . '/ClassB.php';
        file_put_contents($classB, '<?php namespace Test; class ClassB {}');

        // Create command
        $command = new GraphExportCommand(
            $this->createAnalyzer(),
            new DependencyGraphProjector(),
            $this->preflight(),
            new ErrorStream(),
            new RunTargetSession(new RunTargets(new LoggerFactory(), \Qualimetrix\Infrastructure\Console\Exhaustion\OutOfMemoryHint::register()), new RefusalPresenter(new ErrorStream())),
            new NullLogger(),
        );

        $application = new Application();
        $application->addCommand($command);

        $commandTester = new CommandTester($command);
        $commandTester->execute([
            'paths' => [$this->tempDir],
        ]);

        // Assert success
        self::assertSame(0, $commandTester->getStatusCode());
        $output = $commandTester->getDisplay();

        // Verify DOT format output
        self::assertStringContainsString('digraph', $output);
        self::assertStringContainsString('ClassA', $output);
        self::assertStringContainsString('ClassB', $output);
    }

    #[Test]
    public function itReportsMixedSpellingEvidenceFromTheGraphAnalysis(): void
    {
        file_put_contents($this->tempDir . '/First.php', '<?php namespace App; final class Service {}');
        file_put_contents($this->tempDir . '/Second.php', '<?php namespace app; final class service {}');
        file_put_contents($this->tempDir . '/Docs.php', <<<'PHP'
            <?php
            namespace App;
            final class Docs {
                /** @return array{\Vendor\Deep\Thing, \vendor\deep\thing} */
                public function items(): array { return []; }
            }
            PHP);
        $logger = new RecordingLogger();
        $command = new GraphExportCommand(
            $this->createAnalyzer(),
            new DependencyGraphProjector(),
            $this->preflight(),
            new ErrorStream(),
            new RunTargetSession(new RunTargets(new LoggerFactory(), \Qualimetrix\Infrastructure\Console\Exhaustion\OutOfMemoryHint::register()), new RefusalPresenter(new ErrorStream())),
            $logger,
        );
        (new Application())->addCommand($command);

        $tester = new CommandTester($command);
        $exit = $tester->execute(['paths' => [$this->tempDir]]);

        self::assertSame(0, $exit);
        $contexts = array_column($logger->records, 'context', 'message');
        self::assertSame(['classes' => 3, 'namespaces' => 3, 'dependencies' => 2], $contexts['Dependency graph built']);
        $warnings = array_values(array_filter($logger->records, static fn(array $record): bool => $record['level'] === 'warning'));
        self::assertSame(
            ['mixed spelling: App\\Service, app\\service → App\\Service', 'mixed spelling: Vendor\Deep\Thing, vendor\deep\thing → Vendor\Deep\Thing'],
            array_column($warnings, 'message'),
        );
    }

    #[Test]
    public function itExportsAQuietGraphWithNoProgressOption(): void
    {
        file_put_contents(
            $this->tempDir . '/Source.php',
            '<?php namespace App; final class Source { public function use(Model $model): void {} }',
        );

        $tester = $this->createCommandTester();
        try {
            $exit = $tester->execute([
                'paths' => [$this->tempDir],
                '--no-progress' => true,
            ], ['capture_stderr_separately' => true]);
        } catch (InvalidOptionException $exception) {
            self::assertSame('The "--no-progress" option does not exist.', $exception->getMessage());
            self::fail('Graph export must accept --no-progress.');
        }

        self::assertSame(0, $exit, $tester->getErrorOutput());
        self::assertStringStartsWith('digraph', $tester->getDisplay());
        self::assertStringContainsString('Source', $tester->getDisplay());
        self::assertSame('', $tester->getErrorOutput());
    }

    #[Test]
    public function itExportsGraphToFile(): void
    {
        // Create test PHP files with dependencies
        // Note: classes without dependencies are not included in the graph
        $classA = $this->tempDir . '/ClassA.php';
        file_put_contents($classA, '<?php namespace Test; class ClassA { public function use(ClassB $b) {} }');

        $classB = $this->tempDir . '/ClassB.php';
        file_put_contents($classB, '<?php namespace Test; class ClassB {}');

        $outputFile = $this->tempDir . '/graph.dot';

        // Create command
        $command = new GraphExportCommand(
            $this->createAnalyzer(),
            new DependencyGraphProjector(),
            $this->preflight(),
            new ErrorStream(),
            new RunTargetSession(new RunTargets(new LoggerFactory(), \Qualimetrix\Infrastructure\Console\Exhaustion\OutOfMemoryHint::register()), new RefusalPresenter(new ErrorStream())),
            new NullLogger(),
        );

        $application = new Application();
        $application->addCommand($command);

        $commandTester = new CommandTester($command);
        $commandTester->execute([
            'paths' => [$this->tempDir],
            '--output' => $outputFile,
        ]);

        // Assert success
        self::assertSame(0, $commandTester->getStatusCode());
        self::assertFileExists($outputFile);
        self::assertSame('', $commandTester->getDisplay(), 'A file export must leave the report stream empty.');

        $content = file_get_contents($outputFile);
        self::assertIsString($content);
        self::assertStringContainsString('digraph', $content);
        self::assertStringContainsString('ClassA', $content);
    }

    #[Test]
    public function itExportsAnEmptyGraphWhenNoFilesFound(): void
    {
        // Create empty directory
        $emptyDir = $this->tempDir . '/empty';
        mkdir($emptyDir);

        // Create command
        $command = new GraphExportCommand(
            $this->createAnalyzer(),
            new DependencyGraphProjector(),
            $this->preflight(),
            new ErrorStream(),
            new RunTargetSession(new RunTargets(new LoggerFactory(), \Qualimetrix\Infrastructure\Console\Exhaustion\OutOfMemoryHint::register()), new RefusalPresenter(new ErrorStream())),
            new NullLogger(),
        );

        $application = new Application();
        $application->addCommand($command);

        $commandTester = new CommandTester($command);
        $commandTester->execute([
            'paths' => [$emptyDir],
        ], ['capture_stderr_separately' => true]);

        // The empty graph is still an authoritative complete result.
        self::assertSame(0, $commandTester->getStatusCode());
        $output = $commandTester->getDisplay();
        self::assertStringContainsString('digraph', $output);
        self::assertStringContainsString('No PHP files', $commandTester->getErrorOutput());
    }

    #[Test]
    public function itSupportsNamespaceFiltering(): void
    {
        // Create test PHP files in different namespaces with dependencies
        // Note: classes without dependencies are not included in the graph
        $classA = $this->tempDir . '/ClassA.php';
        file_put_contents($classA, '<?php namespace App\\Service; use App\\Controller\\ClassB; class ClassA { public function use(ClassB $b) {} }');

        $classB = $this->tempDir . '/ClassB.php';
        file_put_contents($classB, '<?php namespace App\\Controller; class ClassB {}');

        // Create command
        $command = new GraphExportCommand(
            $this->createAnalyzer(),
            new DependencyGraphProjector(),
            $this->preflight(),
            new ErrorStream(),
            new RunTargetSession(new RunTargets(new LoggerFactory(), \Qualimetrix\Infrastructure\Console\Exhaustion\OutOfMemoryHint::register()), new RefusalPresenter(new ErrorStream())),
            new NullLogger(),
        );

        $application = new Application();
        $application->addCommand($command);

        $commandTester = new CommandTester($command);
        $commandTester->execute([
            'paths' => [$this->tempDir],
            '--namespace' => ['subtree:App\\Service'],
        ]);

        // Assert success
        self::assertSame(0, $commandTester->getStatusCode());
        $output = $commandTester->getDisplay();

        // Verify only Service namespace is included
        self::assertStringContainsString('ClassA', $output);
        self::assertStringNotContainsString('ClassB', $output);
    }

    #[Test]
    public function itSupportsDirectionOption(): void
    {
        // Create test PHP files with dependency
        // Note: classes without dependencies are not included in the graph
        $classA = $this->tempDir . '/ClassA.php';
        file_put_contents($classA, '<?php namespace Test; class ClassA { public function use(ClassB $b) {} }');

        $classB = $this->tempDir . '/ClassB.php';
        file_put_contents($classB, '<?php namespace Test; class ClassB {}');

        // Create command
        $command = new GraphExportCommand(
            $this->createAnalyzer(),
            new DependencyGraphProjector(),
            $this->preflight(),
            new ErrorStream(),
            new RunTargetSession(new RunTargets(new LoggerFactory(), \Qualimetrix\Infrastructure\Console\Exhaustion\OutOfMemoryHint::register()), new RefusalPresenter(new ErrorStream())),
            new NullLogger(),
        );

        $application = new Application();
        $application->addCommand($command);

        $commandTester = new CommandTester($command);
        $commandTester->execute([
            'paths' => [$this->tempDir],
            '--direction' => 'TB',
        ]);

        // Assert success
        self::assertSame(0, $commandTester->getStatusCode());
        $output = $commandTester->getDisplay();
        self::assertStringContainsString('rankdir=TB', $output);
    }

    #[Test]
    public function itSupportsNoClustersOption(): void
    {
        // Create test PHP files with dependency
        // Note: classes without dependencies are not included in the graph
        $classA = $this->tempDir . '/ClassA.php';
        file_put_contents($classA, '<?php namespace Test; class ClassA { public function use(ClassB $b) {} }');

        $classB = $this->tempDir . '/ClassB.php';
        file_put_contents($classB, '<?php namespace Test; class ClassB {}');

        // Create command
        $command = new GraphExportCommand(
            $this->createAnalyzer(),
            new DependencyGraphProjector(),
            $this->preflight(),
            new ErrorStream(),
            new RunTargetSession(new RunTargets(new LoggerFactory(), \Qualimetrix\Infrastructure\Console\Exhaustion\OutOfMemoryHint::register()), new RefusalPresenter(new ErrorStream())),
            new NullLogger(),
        );

        $application = new Application();
        $application->addCommand($command);

        $commandTester = new CommandTester($command);
        $commandTester->execute([
            'paths' => [$this->tempDir],
            '--no-clusters' => true,
        ]);

        // Assert success
        self::assertSame(0, $commandTester->getStatusCode());
        $output = $commandTester->getDisplay();

        // When no clusters, there should be no "subgraph cluster_" in output
        self::assertStringNotContainsString('subgraph cluster_', $output);
    }

    /**
     * stdout here is the artifact a downstream tool (Graphviz, a JSON
     * consumer) reads, not a report — a trailing pointer line would corrupt
     * the DOT document, so this command carries none. `Help:` is where an
     * agent finds the address instead.
     */
    #[Test]
    public function itAdvertisesTheDocsAddressOnlyInHelpNeverInStdout(): void
    {
        file_put_contents($this->tempDir . '/ClassA.php', '<?php namespace Test; class ClassA {}');

        $command = new GraphExportCommand(
            $this->createAnalyzer(),
            new DependencyGraphProjector(),
            $this->preflight(),
            new ErrorStream(),
            new RunTargetSession(new RunTargets(new LoggerFactory(), \Qualimetrix\Infrastructure\Console\Exhaustion\OutOfMemoryHint::register()), new RefusalPresenter(new ErrorStream())),
            new NullLogger(),
        );

        self::assertStringContainsString('Docs: ' . ProductIdentity::llmsTxtUrl(), $command->getHelp());

        $tester = new CommandTester($command);
        $tester->execute(['paths' => [$this->tempDir]]);
        self::assertStringNotContainsString('Docs:', $tester->getDisplay());

        $jsonTester = new CommandTester($command);
        $jsonTester->execute(['paths' => [$this->tempDir], '--format' => 'json']);
        self::assertStringNotContainsString('Docs:', $jsonTester->getDisplay());
        json_decode($jsonTester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
    }

    #[Test]
    public function itExportsDependencyGraphAsJsonToStdout(): void
    {
        file_put_contents(
            $this->tempDir . '/Service.php',
            '<?php namespace App; final class Service { public function use(Model $model): void {} }',
        );

        $tester = $this->createCommandTester();
        $tester->execute(['paths' => [$this->tempDir], '--format' => 'json']);

        self::assertSame(0, $tester->getStatusCode());
        self::assertJson($tester->getDisplay());
        self::assertStringContainsString('App\\\\Service', $tester->getDisplay());
    }

    #[Test]
    public function itAppliesGeneratedFilePolicyFromThePreparedRun(): void
    {
        file_put_contents($this->tempDir . '/Target.php', '<?php namespace App; final class Target {}');
        file_put_contents($this->tempDir . '/Generated.php', "<?php\n// @generated\nnamespace App; final class Generated { public function use(Target \$target): void {} }");

        $default = $this->createCommandTester();
        self::assertSame(0, $default->execute(['paths' => [$this->tempDir]]));
        self::assertStringNotContainsString('Generated', $default->getDisplay());

        $included = $this->createCommandTester();
        self::assertSame(0, $included->execute(['paths' => [$this->tempDir], '--include-generated' => true]));
        self::assertStringContainsString('Generated', $included->getDisplay());
    }

    #[Test]
    public function itExportsAnEmptyGraphForACompleteNamedExclusion(): void
    {
        mkdir($this->tempDir . '/src');
        file_put_contents($this->tempDir . '/src/Legacy.php', '<?php namespace App; final class Legacy {}');
        file_put_contents($this->tempDir . '/qmx.yaml', "paths: [src]\nexclude: [{subtree: src}]\ncache: {enabled: false}\n");

        $tester = new CommandTester($this->containerCommand());
        $tester->execute(['--config' => $this->tempDir . '/qmx.yaml'], ['capture_stderr_separately' => true]);

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringStartsWith('digraph', $tester->getDisplay());
        self::assertStringContainsString('1 named path(s) left out by exclude patterns', $tester->getErrorOutput());
    }

    #[Test]
    public function itLeavesTheGraphArtifactUntouchedWhenAnotherNamedPathFails(): void
    {
        mkdir($this->tempDir . '/src');
        file_put_contents($this->tempDir . '/src/Legacy.php', '<?php namespace App; final class Legacy {}');
        file_put_contents($this->tempDir . '/src/Broken.php', '<?php final class Broken {');
        file_put_contents($this->tempDir . '/qmx.yaml', "paths: [src]\nexclude: [{exact: src/Legacy.php}]\ncache: {enabled: false}\n");
        $destination = $this->tempDir . '/graph.dot';
        file_put_contents($destination, 'sentinel');

        $tester = new CommandTester($this->containerCommand());
        $tester->execute(['--config' => $this->tempDir . '/qmx.yaml', '--output' => $destination], ['capture_stderr_separately' => true]);

        self::assertSame(4, $tester->getStatusCode());
        self::assertSame('sentinel', file_get_contents($destination));
        self::assertStringContainsString('Analysis incomplete', $tester->getErrorOutput());
    }

    #[Test]
    public function itUsesConfiguredDefaultsAndExclusionsWithoutReadingTheReportFormat(): void
    {
        mkdir($this->tempDir . '/src/Legacy', 0o755, true);
        file_put_contents($this->tempDir . '/src/Present.php', '<?php namespace App; final class Present {}');
        file_put_contents($this->tempDir . '/src/Legacy/Excluded.php', '<?php namespace App; final class Excluded {}');
        file_put_contents($this->tempDir . '/Outside.php', '<?php namespace App; final class Outside {}');
        file_put_contents($this->tempDir . '/qmx.yaml', "paths: [src]\nexclude: [{subtree: src/Legacy}]\nformat: json\ncache: {enabled: false}\n");

        $previous = getcwd();
        self::assertNotFalse($previous);
        chdir($this->tempDir);
        try {
            $tester = new CommandTester($this->containerCommand());
            self::assertSame(0, $tester->execute([]), $tester->getDisplay());
            self::assertStringStartsWith('digraph', $tester->getDisplay());
            self::assertStringContainsString('Present', $tester->getDisplay());
            self::assertStringNotContainsString('Excluded', $tester->getDisplay());
            self::assertStringNotContainsString('Outside', $tester->getDisplay());

            $check = (new ContainerFactory())->create()->get(\Qualimetrix\Infrastructure\Console\Check\CheckCommand::class);
            self::assertInstanceOf(\Qualimetrix\Infrastructure\Console\Check\CheckCommand::class, $check);
            $checked = new CommandTester($check);
            self::assertSame(0, $checked->execute(['--workers' => '0']));
            $report = json_decode($checked->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
            self::assertSame(1, $report['coverage']['analyzed']);
            self::assertSame(1, $report['summary']['filesAnalyzed']);
        } finally {
            chdir($previous);
        }
    }

    #[Test]
    public function itCommitsGraphRuntimeOptionsToTheSameStoresItsAnalyzerReads(): void
    {
        $cacheDir = $this->tempDir . '-cache';
        file_put_contents($this->tempDir . '/Sample.php', '<?php namespace App; final class Sample {}');
        file_put_contents($this->tempDir . '/qmx.yaml', "paths: ['{$this->tempDir}']\ncache: {dir: '{$cacheDir}', enabled: true}\nparallel: {workers: 2}\ncoupling: {framework_namespaces: [{subtree: Framework}]}\n");
        $tester = new CommandTester($this->containerCommand());
        self::assertSame(0, $tester->execute(['--config' => $this->tempDir . '/qmx.yaml']));
        self::assertDirectoryExists($cacheDir);
        $this->removeDirectory($cacheDir);

        self::assertSame(0, $tester->execute([
            '--config' => $this->tempDir . '/qmx.yaml',
            '--preset' => ['strict'],
            '--no-cache' => true,
            '--workers' => '0',
            '--memory-limit' => '768M',
        ]), $tester->getDisplay());
        self::assertDirectoryDoesNotExist($cacheDir);
        self::assertSame('768M', \ini_get('memory_limit'));
        $runtime = (new ReflectionProperty(AnalysisPreflight::class, 'runtimeConfigurator'))->getValue($this->preflight());
        $parallel = (new ReflectionProperty($runtime, 'parallelConfigurationStore'))->getValue($runtime);
        self::assertSame(0, $parallel->current()->workers);
        $cacheFactory = (new ReflectionProperty($runtime, 'cacheFactory'))->getValue($runtime);
        $cacheStore = (new ReflectionProperty($cacheFactory, 'configurationStore'))->getValue($cacheFactory);
        self::assertFalse($cacheStore->current()->enabled);
        $analysisRuntime = (new ReflectionProperty($runtime, 'analysisRuntimeConfigurator'))->getValue($runtime);
        $coupling = (new ReflectionProperty($analysisRuntime, 'couplingConfigurator'))->getValue($analysisRuntime);
        self::assertInstanceOf(\Qualimetrix\Analysis\Evidence\Coupling\CouplingAnalysis::class, $coupling);
        self::assertTrue($coupling->isFramework('Framework\\Library'));
        self::assertFalse($coupling->isFramework('App\\Sample'));

        file_put_contents($this->tempDir . '/qmx.yaml', "paths: ['{$this->tempDir}']\ncache: {dir: '{$cacheDir}', enabled: false}\n");
        self::assertSame(0, $tester->execute(['--config' => $this->tempDir . '/qmx.yaml']));
        self::assertDirectoryDoesNotExist($cacheDir);
    }

    #[Test]
    public function itRefusesAMissingPathBesideAValidSourceBeforeAnalysis(): void
    {
        file_put_contents($this->tempDir . '/Present.php', '<?php final class Present {}');
        $analyzer = new CountingDependencyGraphAnalyzer($this->createAnalyzer());
        $tester = $this->createCommandTesterWithAnalyzer($analyzer);
        self::assertSame(3, $tester->execute(['paths' => [$this->tempDir, $this->tempDir . '/missing']], ['capture_stderr_separately' => true]));
        self::assertSame(0, $analyzer->calls);
        self::assertStringContainsString('missing', $tester->getErrorOutput());
    }

    #[Test]
    public function itExportsDependencyGraphAsJsonToFile(): void
    {
        file_put_contents(
            $this->tempDir . '/Service.php',
            '<?php namespace App; final class Service { public function use(Model $model): void {} }',
        );
        $destination = $this->tempDir . '/graph.json';

        $tester = $this->createCommandTester();
        $tester->execute([
            'paths' => [$this->tempDir],
            '--format' => 'json',
            '--output' => $destination,
        ]);

        self::assertSame(0, $tester->getStatusCode());
        self::assertFileExists($destination);
        self::assertJson((string) file_get_contents($destination));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function provideIncompleteExportCases(): iterable
    {
        yield 'DOT stdout' => ['dot', false];
        yield 'JSON stdout' => ['json', false];
        yield 'DOT output file' => ['dot', true];
        yield 'JSON output file' => ['json', true];
    }

    #[Test]
    #[DataProvider('provideIncompleteExportCases')]
    public function itRefusesAllFailedAnalysisWithoutCreatingAnArtifact(string $format, bool $toFile): void
    {
        file_put_contents($this->tempDir . '/Broken.php', '<?php broken syntax');
        $destination = $this->tempDir . '/graph.' . $format;
        $arguments = ['paths' => [$this->tempDir], '--format' => $format];
        if ($toFile) {
            $arguments['--output'] = $destination;
        }

        $tester = $this->createCommandTester();
        $tester->execute($arguments, ['capture_stderr_separately' => true]);

        self::assertSame(4, $tester->getStatusCode());
        self::assertSame('', $tester->getDisplay());
        self::assertStringContainsString('Analysis incomplete: 1 of 1', $tester->getErrorOutput());
        self::assertStringContainsString('Broken.php:', $tester->getErrorOutput());
        self::assertFileDoesNotExist($destination);
    }

    #[Test]
    public function itPreservesExistingOutputBytesOnPartialAnalysis(): void
    {
        file_put_contents(
            $this->tempDir . '/Good.php',
            '<?php namespace App; final class Good { public function use(Model $model): void {} }',
        );
        file_put_contents($this->tempDir . '/Broken.php', '<?php broken syntax');
        $destination = $this->tempDir . '/graph.json';
        file_put_contents($destination, "existing bytes\n");

        $tester = $this->createCommandTester();
        $tester->execute([
            'paths' => [$this->tempDir],
            '--format' => 'json',
            '--output' => $destination,
        ], ['capture_stderr_separately' => true]);

        self::assertSame(4, $tester->getStatusCode());
        self::assertSame("existing bytes\n", file_get_contents($destination));
        self::assertStringContainsString('Analysis incomplete: 1 of 2', $tester->getErrorOutput());
    }

    #[Test]
    public function itHoldsAPrivateGraphSiblingBeforeAnalysisAndDiscardsItOnFailure(): void
    {
        file_put_contents($this->tempDir . '/Source.php', '<?php final class Source {}');
        $destination = $this->tempDir . '/graph.json';
        file_put_contents($destination, 'OLD GRAPH');
        $observed = null;
        $analyzer = self::createStub(DependencyGraphAnalyzerInterface::class);
        $analyzer->method('analyze')->willReturnCallback(function () use (&$observed, $destination): never {
            $entries = scandir($this->tempDir);
            self::assertIsArray($entries);
            $observed = array_values(array_diff($entries, ['.', '..', 'Source.php', 'graph.json']));
            self::assertSame('OLD GRAPH', file_get_contents($destination));
            throw new RuntimeException('Stop after observing the staged graph.');
        });
        $tester = $this->createCommandTesterWithAnalyzer($analyzer);
        $tester->execute(['paths' => [$this->tempDir . '/Source.php'], '--format' => 'json', '--output' => $destination]);

        self::assertSame(5, $tester->getStatusCode());
        self::assertIsArray($observed);
        self::assertCount(1, $observed, 'Graph output must hold a private sibling while analysis runs.');
        self::assertSame('OLD GRAPH', file_get_contents($destination));
        self::assertSame(['Source.php', 'graph.json'], array_values(array_diff((array) scandir($this->tempDir), ['.', '..'])));
    }

    /**
     * `--direction`/`--format` are refused before `analyzeDependencyGraph()`
     * runs at all: the evidence is a call counter on a substituted analyzer,
     * not a timing comparison.
     * The positive case at the end of this test is what makes the counter
     * meaningful: a spy that is never shown to fire proves nothing.
     */
    #[Test]
    public function itRefusesABogusDirectionOrFormatWithoutRunningAnalysis(): void
    {
        file_put_contents(
            $this->tempDir . '/ClassA.php',
            '<?php namespace Test; class ClassA { public function use(ClassB $b) {} }',
        );

        $analyzer = new CountingDependencyGraphAnalyzer($this->createAnalyzer());

        foreach ([['--direction' => 'NE'], ['--format' => 'yaml']] as $badOption) {
            $tester = $this->createCommandTesterWithAnalyzer($analyzer);
            $exit = $tester->execute(
                ['paths' => [$this->tempDir], ...$badOption],
                ['capture_stderr_separately' => true],
            );

            self::assertSame(3, $exit, (string) json_encode($badOption));
            self::assertSame(0, $analyzer->calls, 'the analyzer must not run for a refused ' . array_key_first($badOption));
        }

        // The positive control: the same spy, given valid input, does run —
        // proving the assertions above test a refusal, not a spy that never
        // fires.
        $tester = $this->createCommandTesterWithAnalyzer($analyzer);
        $exit = $tester->execute(['paths' => [$this->tempDir]]);
        self::assertSame(0, $exit);
        self::assertSame(1, $analyzer->calls);
    }

    /**
     * `--direction=bogus --format=json` must give a parseable envelope on
     * stdout, not zero bytes. The assertion verifies the refusal envelope,
     * not just the exit code.
     */
    #[Test]
    public function itRefusesABogusDirectionWithAParseableJsonEnvelope(): void
    {
        file_put_contents($this->tempDir . '/ClassA.php', '<?php namespace Test; class ClassA {}');

        $tester = $this->createCommandTester();
        $exit = $tester->execute([
            'paths' => [$this->tempDir],
            '--direction' => 'bogus',
            '--format' => 'json',
        ]);

        self::assertSame(3, $exit);
        $decoded = json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('error', $decoded);
        self::assertStringContainsString('Unknown direction "bogus"', $decoded['error']);
        self::assertSame(3, $decoded['exit_code']);
    }

    #[Test]
    public function itRefusesAnUnwritableOutputPathBeforeAnalysis(): void
    {
        file_put_contents($this->tempDir . '/ClassA.php', '<?php namespace Test; class ClassA {}');
        $unwritableDir = $this->tempDir . '/locked';
        mkdir($unwritableDir, 0o555);

        $analyzer = new CountingDependencyGraphAnalyzer($this->createAnalyzer());
        $tester = $this->createCommandTesterWithAnalyzer($analyzer);
        $exit = $tester->execute(
            ['paths' => [$this->tempDir], '--output' => $unwritableDir . '/graph.dot'],
            ['capture_stderr_separately' => true],
        );

        self::assertSame(3, $exit);
        self::assertSame(0, $analyzer->calls);

        chmod($unwritableDir, 0o755);
    }

    /**
     * A directory passes a check that only asks whether the path is writable,
     * and the write then fails after the whole analysis.
     */
    #[Test]
    public function itRefusesADirectoryOutputPathBeforeAnalysis(): void
    {
        file_put_contents($this->tempDir . '/ClassA.php', '<?php namespace Test; class ClassA {}');
        mkdir($this->tempDir . '/out');

        $analyzer = new CountingDependencyGraphAnalyzer($this->createAnalyzer());
        $tester = $this->createCommandTesterWithAnalyzer($analyzer);
        $exit = $tester->execute(
            ['paths' => [$this->tempDir], '--output' => $this->tempDir . '/out'],
            ['capture_stderr_separately' => true],
        );

        self::assertSame(3, $exit, $tester->getErrorOutput());
        self::assertSame(0, $analyzer->calls);
        self::assertStringContainsString('is a directory', $tester->getErrorOutput());
    }

    /** `build/graphs/` names a directory to put the graph in, which the write cannot become. */
    #[Test]
    public function itRefusesAnOutputPathEndingInASlashBeforeAnalysis(): void
    {
        file_put_contents($this->tempDir . '/ClassA.php', '<?php namespace Test; class ClassA {}');

        $analyzer = new CountingDependencyGraphAnalyzer($this->createAnalyzer());
        $tester = $this->createCommandTesterWithAnalyzer($analyzer);
        $exit = $tester->execute(
            ['paths' => [$this->tempDir], '--output' => $this->tempDir . '/nodir/'],
            ['capture_stderr_separately' => true],
        );

        self::assertSame(3, $exit, $tester->getErrorOutput());
        self::assertSame(0, $analyzer->calls);
        self::assertStringContainsString('is a directory', $tester->getErrorOutput());
    }

    /** A `current.dot -> v2/graph.dot` link is how CI publishes the latest graph; the link survives the export. */
    #[Test]
    public function itExportsThroughASymlinkAndKeepsTheLink(): void
    {
        file_put_contents($this->tempDir . '/ClassA.php', '<?php namespace Test; class ClassA {}');
        mkdir($this->tempDir . '/v2');
        file_put_contents($this->tempDir . '/v2/graph.dot', 'old');
        symlink('v2/graph.dot', $this->tempDir . '/current.dot');

        $tester = $this->createCommandTesterWithAnalyzer(new CountingDependencyGraphAnalyzer($this->createAnalyzer()));
        $exit = $tester->execute(
            ['paths' => [$this->tempDir], '--output' => $this->tempDir . '/current.dot'],
            ['capture_stderr_separately' => true],
        );

        self::assertSame(0, $exit, $tester->getErrorOutput());
        self::assertTrue(is_link($this->tempDir . '/current.dot'), 'The link was replaced by a file.');
        self::assertStringStartsWith('digraph', (string) file_get_contents($this->tempDir . '/v2/graph.dot'));
    }

    /** @return iterable<string, array{string}> */
    public static function provideExportFormats(): iterable
    {
        yield 'dot' => ['dot'];
        yield 'json' => ['json'];
    }

    /**
     * The pair that makes the verdict readable: without the observed hit, an
     * empty projection is indistinguishable from a fixture that renders
     * nothing at all.
     */
    #[Test]
    #[DataProvider('provideExportFormats')]
    public function itRefusesAnIncludeNamespaceThatMatchesNoClass(string $format): void
    {
        $this->writeTwoNamespaceFixture();

        $miss = $this->createCommandTester();
        $missExit = $miss->execute([
            'paths' => [$this->tempDir],
            '--format' => $format,
            '--namespace' => ['subtree:Zzz\\Nope'],
        ], ['capture_stderr_separately' => true]);

        self::assertSame(3, $missExit);
        self::assertStringNotContainsString('digraph Dependencies', $miss->getDisplay());
        self::assertStringNotContainsString('"nodes"', $miss->getDisplay());

        $hit = $this->createCommandTester();
        $hitExit = $hit->execute([
            'paths' => [$this->tempDir],
            '--format' => $format,
            '--namespace' => ['subtree:Acme\\Deep'],
        ]);

        self::assertSame(0, $hitExit);
        self::assertStringContainsString('Deep', $hit->getDisplay());
        self::assertStringNotContainsString('Other', $hit->getDisplay());

        // The control for the assertion above: `Other` is in the fixture and
        // is rendered when nothing filters it out, so its absence under
        // `--namespace` is the filter working rather than the fixture being
        // half-empty.
        $unfiltered = $this->createCommandTester();
        self::assertSame(0, $unfiltered->execute(['paths' => [$this->tempDir], '--format' => $format]));
        self::assertStringContainsString('Other', $unfiltered->getDisplay());
    }

    #[Test]
    public function itRefusesABareNamespaceBeforeProjection(): void
    {
        $this->writeTwoNamespaceFixture();

        $analyzer = new CountingDependencyGraphAnalyzer($this->createAnalyzer());
        $tester = $this->createCommandTesterWithAnalyzer($analyzer);
        $exit = $tester->execute([
            'paths' => [$this->tempDir],
            '--namespace' => ['Acme\\Deep'],
        ]);

        self::assertSame(3, $exit);
        self::assertStringContainsString('must use KIND:VALUE', $tester->getDisplay());
        self::assertSame(0, $analyzer->calls);
    }

    #[Test]
    public function itNamesEveryUnboundIncludeNamespaceInAJsonEnvelope(): void
    {
        $this->writeTwoNamespaceFixture();

        $tester = $this->createCommandTester();
        $exit = $tester->execute([
            'paths' => [$this->tempDir],
            '--format' => 'json',
            '--namespace' => ['subtree:Acme\\Deep', 'subtree:Zzz\\Nope', 'subtree:Aaa\\None'],
        ]);

        self::assertSame(3, $exit);
        $decoded = json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(3, $decoded['exit_code']);
        self::assertStringContainsString('Zzz\\Nope', $decoded['error']);
        self::assertStringContainsString('Aaa\\None', $decoded['error']);
        self::assertStringNotContainsString('Acme\\Deep', $decoded['error']);
    }

    #[Test]
    #[DataProvider('provideExportFormats')]
    public function itRefusesAnUnboundNamespaceWithoutCreatingAnOutputFile(string $format): void
    {
        $this->writeTwoNamespaceFixture();
        $destination = $this->tempDir . '/graph.' . $format;

        $tester = $this->createCommandTester();
        $exit = $tester->execute([
            'paths' => [$this->tempDir],
            '--format' => $format,
            '--output' => $destination,
            '--namespace' => ['subtree:Zzz\\Nope'],
        ], ['capture_stderr_separately' => true]);

        self::assertSame(3, $exit);
        self::assertFileDoesNotExist($destination);
    }

    #[Test]
    #[DataProvider('provideExportFormats')]
    public function itRefusesAMissedExcludeNamespaceAndSuggestsTheExactCase(string $format): void
    {
        $this->writeTwoNamespaceFixture();

        $missed = $this->createCommandTester();
        self::assertSame(3, $missed->execute([
            'paths' => [$this->tempDir],
            '--format' => $format,
            '--exclude-namespace' => ['subtree:Zzz\\Nope'],
        ], ['capture_stderr_separately' => true]));
        self::assertStringContainsString('Zzz\\Nope', self::refusalText($missed, $format));

        $wrongCase = $this->createCommandTester();
        self::assertSame(3, $wrongCase->execute([
            'paths' => [$this->tempDir],
            '--format' => $format,
            '--exclude-namespace' => ['subtree:acme\\deep'],
        ], ['capture_stderr_separately' => true]));
        $refusal = self::refusalText($wrongCase, $format);
        self::assertStringContainsString('did you mean "Acme\\Deep"', $refusal);

        $correctCase = $this->createCommandTester();
        self::assertSame(0, $correctCase->execute([
            'paths' => [$this->tempDir],
            '--format' => $format,
            '--exclude-namespace' => ['subtree:Acme\\Deep'],
        ]));
        self::assertStringNotContainsString('Deep', $correctCase->getDisplay());
    }

    private static function refusalText(CommandTester $tester, string $format): string
    {
        if ($format !== 'json') {
            return $tester->getErrorOutput();
        }

        $decoded = json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertIsString($decoded['error'] ?? null);

        return $decoded['error'];
    }

    private function writeTwoNamespaceFixture(): void
    {
        file_put_contents(
            $this->tempDir . '/Deep.php',
            '<?php namespace Acme\\Deep; class Deep { public function use(\\Acme\\Other\\Other $o) {} }',
        );
        file_put_contents(
            $this->tempDir . '/Other.php',
            '<?php namespace Acme\\Other; class Other {}',
        );
    }

    /**
     * Recursively remove a directory.
     */
    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $files = array_diff((scandir($dir) !== false ? scandir($dir) : []), ['.', '..']);
        foreach ($files as $file) {
            $path = $dir . '/' . $file;
            is_dir($path) ? $this->removeDirectory($path) : unlink($path);
        }
        rmdir($dir);
    }

    private function containerCommand(): GraphExportCommand
    {
        if ($this->containerCommand === null) {
            $command = (new ContainerFactory())->create()->get(GraphExportCommand::class);
            self::assertInstanceOf(GraphExportCommand::class, $command);
            $this->containerCommand = $command;
        }

        return $this->containerCommand;
    }

    private function createAnalyzer(): DependencyGraphAnalyzerInterface
    {
        $command = $this->containerCommand();
        $analyzer = (new ReflectionProperty(GraphExportCommand::class, 'analyzer'))->getValue($command);
        \assert($analyzer instanceof DependencyGraphAnalyzerInterface);

        return $analyzer;
    }

    private function createCommandTester(): CommandTester
    {
        return $this->createCommandTesterWithAnalyzer($this->createAnalyzer());
    }

    private function createCommandTesterWithAnalyzer(DependencyGraphAnalyzerInterface $analyzer): CommandTester
    {
        $command = new GraphExportCommand(
            $analyzer,
            new DependencyGraphProjector(),
            $this->preflight(),
            new ErrorStream(),
            new RunTargetSession(new RunTargets(new LoggerFactory(), \Qualimetrix\Infrastructure\Console\Exhaustion\OutOfMemoryHint::register()), new RefusalPresenter(new ErrorStream())),
            new NullLogger(),
        );
        $application = new Application();
        $application->addCommand($command);

        return new CommandTester($command);
    }

    private function preflight(): AnalysisPreflight
    {
        $command = $this->containerCommand();
        $preflight = (new ReflectionProperty(GraphExportCommand::class, 'preflight'))->getValue($command);
        \assert($preflight instanceof AnalysisPreflight);

        return $preflight;
    }
}

/**
 * Counts `analyze()` calls without changing what it returns — the DoD's
 * evidence for "refused before analysis runs" is a call count, not a timing
 * comparison.
 *
 * @internal
 */
final class CountingDependencyGraphAnalyzer implements DependencyGraphAnalyzerInterface
{
    public int $calls = 0;

    public function __construct(private readonly DependencyGraphAnalyzerInterface $delegate) {}

    public function analyze(
        \Qualimetrix\Analysis\Run\Contract\Configuration\RunConfiguration $configuration,
    ): DependencyGraphAnalysisResult {
        ++$this->calls;

        return $this->delegate->analyze($configuration);
    }
}
