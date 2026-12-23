<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Console\Functional;

use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\ProjectManifest\Contract\ManifestSnapshotControlInterface;
use Qualimetrix\Analysis\Run\Contract\Observation\ObservedAnalysisInterface;
use Qualimetrix\Core\ProductIdentity;
use Qualimetrix\Infrastructure\Console\RunSetup\Input\AnalysisPreflight;
use Qualimetrix\Infrastructure\Console\Snapshot\Export\SnapshotExportCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\History\SnapshotShowCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\SnapshotAnalysis;
use Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory;
use Qualimetrix\Subprocess\ChildProcess;
use ReflectionProperty;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Filesystem\Filesystem;

require_once \dirname(__DIR__, 4) . '/scripts/subprocess/ChildProcess.php';

#[CoversClass(SnapshotExportCommand::class)]
final class SnapshotGraphExportTest extends TestCase
{
    private string $tempDir;
    private string $originalMemoryLimit;
    private string $originalCwd;
    private int $calls = 0;
    private AnalysisPreflight $preflight;
    private ?SnapshotExportCommand $command = null;
    private ManifestSnapshotControlInterface $manifest;

    protected function setUp(): void
    {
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
        (new Filesystem())->remove([$this->tempDir, $this->tempDir . '-cache']);
    }

    #[Test]
    public function itExportsDependencyGraphToDotFormat(): void
    {
        $classA = $this->tempDir . '/ClassA.php';
        file_put_contents($classA, '<?php namespace Test; class ClassA { public function useB(ClassB $b) {} }');

        $classB = $this->tempDir . '/ClassB.php';
        file_put_contents($classB, '<?php namespace Test; class ClassB {}');

        $commandTester = $this->createCommandTester();
        $commandTester->execute([
            '--format' => 'dot',
            '--path' => [$this->tempDir],
        ]);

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
        $result = ChildProcess::run([
            \PHP_BINARY, \dirname(__DIR__, 4) . '/bin/qmx', 'snapshot:export', '--path=.', '--workers=0', '--format=json',
        ], $this->tempDir);
        self::assertSame(0, $result['exitCode'], $result['stderr'] . $result['stdout']);
        preg_match_all('/mixed spelling: [^\r\n]+/', $result['stderr'], $warnings);
        self::assertSame([
            'mixed spelling: App\Service, app\service → App\Service',
            'mixed spelling: App, app → App',
            'mixed spelling: Vendor\Deep\Thing, vendor\deep\thing → Vendor\Deep\Thing',
        ], $warnings[0]);
        $graph = json_decode($result['stdout'], true, flags: \JSON_THROW_ON_ERROR);
        $observed = array_filter($graph['nodes'], static fn(array $node): bool => $node['observedName'] !== null);
        $names = array_column($observed, 'name', 'observedName');
        self::assertSame('App\Service', $names['App\Service']);
        self::assertSame('App\Service', $names['app\service']);
        self::assertCount(3, array_unique(array_column($graph['nodes'], 'name')));
        self::assertSame(['Vendor\Deep\Thing', 'vendor\deep\thing'], array_column($graph['edges'], 'observedTarget'));
        self::assertSame(['Vendor\Deep\Thing', 'Vendor\Deep\Thing'], array_column($graph['edges'], 'target'));
    }

    #[Test]
    public function itExportsAQuietGraphWithNoProgressOption(): void
    {
        file_put_contents($this->tempDir . '/composer.json', '{}');
        file_put_contents(
            $this->tempDir . '/Source.php',
            '<?php namespace App; final class Source { public function use(Model $model): void {} }',
        );

        $tester = $this->createCommandTester();
        $exit = $tester->execute([
            '--path' => [$this->tempDir], '--format' => 'dot', '--no-progress' => true,
        ], ['capture_stderr_separately' => true]);

        self::assertSame(0, $exit, $tester->getErrorOutput());
        self::assertMatchesRegularExpression('~\\A// [^\\n]+\\ndigraph Dependencies \\{~', $tester->getDisplay());
        self::assertStringContainsString('Source', $tester->getDisplay());
        self::assertSame('', $tester->getErrorOutput());
    }

    #[Test]
    public function itExportsGraphToFile(): void
    {
        $classA = $this->tempDir . '/ClassA.php';
        file_put_contents($classA, '<?php namespace Test; class ClassA { public function use(ClassB $b) {} }');

        $classB = $this->tempDir . '/ClassB.php';
        file_put_contents($classB, '<?php namespace Test; class ClassB {}');

        $outputFile = $this->tempDir . '/graph.dot';

        $commandTester = $this->createCommandTester();
        $commandTester->execute([
            '--format' => 'dot',
            '--path' => [$this->tempDir],
            '--output' => $outputFile,
        ]);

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

        $commandTester = $this->createCommandTester();
        $commandTester->execute([
            '--format' => 'dot',
            '--path' => [$emptyDir],
        ], ['capture_stderr_separately' => true]);

        // The empty graph is still an authoritative complete result.
        self::assertSame(0, $commandTester->getStatusCode());
        $output = $commandTester->getDisplay();
        self::assertStringContainsString('digraph', $output);
        self::assertStringContainsString('No classes to display', $output);
        $this->assertEmptyCoverage($output, []);
        self::assertStringContainsString('No PHP files', $commandTester->getErrorOutput());
    }

    #[Test]
    public function itSupportsNamespaceFiltering(): void
    {
        $classA = $this->tempDir . '/ClassA.php';
        file_put_contents($classA, '<?php namespace App\\Service; use App\\Controller\\ClassB; class ClassA { public function use(ClassB $b) {} }');

        $classB = $this->tempDir . '/ClassB.php';
        file_put_contents($classB, '<?php namespace App\\Controller; class ClassB {}');

        $commandTester = $this->createCommandTester();
        $commandTester->execute([
            '--format' => 'dot',
            '--path' => [$this->tempDir],
            '--namespace' => ['subtree:App\\Service'],
        ]);

        self::assertSame(0, $commandTester->getStatusCode());
        $output = $commandTester->getDisplay();

        // Verify only Service namespace is included
        self::assertStringContainsString('ClassA', $output);
        self::assertStringNotContainsString('ClassB', $output);
    }

    #[Test]
    public function itSupportsDirectionOption(): void
    {
        $classA = $this->tempDir . '/ClassA.php';
        file_put_contents($classA, '<?php namespace Test; class ClassA { public function use(ClassB $b) {} }');

        $classB = $this->tempDir . '/ClassB.php';
        file_put_contents($classB, '<?php namespace Test; class ClassB {}');

        $commandTester = $this->createCommandTester();
        $commandTester->execute([
            '--format' => 'dot',
            '--path' => [$this->tempDir],
            '--direction' => 'TB',
        ]);

        self::assertSame(0, $commandTester->getStatusCode());
        $output = $commandTester->getDisplay();
        self::assertStringContainsString('rankdir=TB', $output);
    }

    #[Test]
    public function itSupportsNoClustersOption(): void
    {
        $classA = $this->tempDir . '/ClassA.php';
        file_put_contents($classA, '<?php namespace Test; class ClassA { public function use(ClassB $b) {} }');

        $classB = $this->tempDir . '/ClassB.php';
        file_put_contents($classB, '<?php namespace Test; class ClassB {}');

        $commandTester = $this->createCommandTester();
        $commandTester->execute([
            '--format' => 'dot',
            '--path' => [$this->tempDir],
            '--no-clusters' => true,
        ]);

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

        $command = $this->containerCommand();
        self::assertStringContainsString(ProductIdentity::pointerText(), $command->getHelp());
        $tester = new CommandTester($command);
        self::assertSame(0, $tester->execute(['--path' => [$this->tempDir], '--format' => 'dot']));
        self::assertStringNotContainsString('Docs:', $tester->getDisplay());
        $jsonTester = $this->createCommandTester();
        self::assertSame(0, $jsonTester->execute(['--path' => [$this->tempDir], '--format' => 'json']));
        self::assertStringNotContainsString('Docs:', $jsonTester->getDisplay());
        $data = json_decode($jsonTester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(ProductIdentity::llmsTxtUrl(), $data['meta']['llmsTxt']);
    }

    #[Test]
    public function itExportsDependencyGraphAsJsonToStdout(): void
    {
        file_put_contents(
            $this->tempDir . '/Service.php',
            '<?php namespace App; final class Service { public function use(Model $model): void {} }',
        );

        $tester = $this->createCommandTester();
        $tester->execute(['--path' => [$this->tempDir], '--format' => 'json']);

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
        self::assertSame(0, $default->execute(['--format' => 'dot', '--path' => [$this->tempDir]]));
        self::assertStringNotContainsString('Generated', $default->getDisplay());

        file_put_contents('generated.yaml', "include_generated: true\n");
        $included = $this->createCommandTester();
        self::assertSame(0, $included->execute(['--format' => 'dot', '--path' => [$this->tempDir], '--config' => 'generated.yaml']));
        self::assertStringContainsString('Generated', $included->getDisplay());
    }

    #[Test]
    public function itExportsAnEmptyGraphForACompleteNamedExclusion(): void
    {
        mkdir($this->tempDir . '/src');
        file_put_contents($this->tempDir . '/src/Legacy.php', '<?php namespace App; final class Legacy {}');
        file_put_contents($this->tempDir . '/qmx.yaml', "paths: [src]\nexclude: [{subtree: src}]\ncache: {enabled: false}\n");

        $tester = new CommandTester($this->containerCommand());
        $tester->execute(['--format' => 'dot', '--config' => $this->tempDir . '/qmx.yaml'], ['capture_stderr_separately' => true]);

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        self::assertMatchesRegularExpression('~\\A// [^\\n]+\\ndigraph Dependencies \\{~', $tester->getDisplay());
        $this->assertEmptyCoverage($tester->getDisplay(), ['src']);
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
        $tester->execute(['--format' => 'dot', '--config' => $this->tempDir . '/qmx.yaml', '--output' => $destination], ['capture_stderr_separately' => true]);

        self::assertSame(4, $tester->getStatusCode());
        self::assertSame('sentinel', file_get_contents($destination));
        $this->assertIncomplete($tester, 'dot', 0, 'src/Broken.php');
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
            self::assertSame(0, $tester->execute(['--format' => 'dot']), $tester->getDisplay());
            self::assertMatchesRegularExpression('~\\A// [^\\n]+\\ndigraph Dependencies \\{~', $tester->getDisplay());
            self::assertStringContainsString('Present', $tester->getDisplay());
            self::assertStringNotContainsString('Excluded', $tester->getDisplay());
            self::assertStringNotContainsString('Outside', $tester->getDisplay());

            $check = (new ContainerFactory())->create()->get(\Qualimetrix\Infrastructure\Console\Check\CheckCommand::class);
            self::assertInstanceOf(\Qualimetrix\Infrastructure\Console\Check\CheckCommand::class, $check);
            $checked = new CommandTester($check);
            self::assertSame(0, $checked->execute(['--workers' => '0', '--no-snapshot' => true]));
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
        self::assertSame(0, $tester->execute(['--format' => 'dot', '--config' => $this->tempDir . '/qmx.yaml']));
        self::assertDirectoryExists($cacheDir);
        (new Filesystem())->remove($cacheDir);
        file_put_contents('qmx.yaml', "memory_limit: 768M\n", \FILE_APPEND);
        $tester = $this->createCommandTester();

        self::assertSame(0, $tester->execute([
            '--format' => 'dot',
            '--config' => $this->tempDir . '/qmx.yaml',
            '--preset' => ['strict'],
            '--no-cache' => true,
            '--workers' => '0',
        ]), $tester->getDisplay());
        self::assertDirectoryDoesNotExist($cacheDir);
        self::assertSame('768M', \ini_get('memory_limit'));
        $runtime = (new ReflectionProperty(AnalysisPreflight::class, 'runtimeConfigurator'))->getValue($this->preflight);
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
        $tester = $this->createCommandTester();
        self::assertSame(0, $tester->execute(['--format' => 'dot', '--config' => $this->tempDir . '/qmx.yaml']));
        self::assertDirectoryDoesNotExist($cacheDir);
    }

    #[Test]
    public function itRefusesAMissingPathBesideAValidSourceBeforeAnalysis(): void
    {
        file_put_contents($this->tempDir . '/Present.php', '<?php final class Present {}');
        $tester = $this->createCommandTester();
        self::assertSame(3, $tester->execute(['--format' => 'dot', '--path' => [$this->tempDir, $this->tempDir . '/missing']], ['capture_stderr_separately' => true]));
        self::assertSame(0, $this->calls);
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
            '--path' => [$this->tempDir],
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
        $arguments = ['--path' => [$this->tempDir], '--format' => $format];
        if ($toFile) {
            $arguments['--output'] = $destination;
        }

        $tester = $this->createCommandTester();
        $tester->execute($arguments, ['capture_stderr_separately' => true]);

        self::assertSame(4, $tester->getStatusCode());
        self::assertFileDoesNotExist($destination);
        $message = $this->assertIncomplete($tester, $format, 0, 'Broken.php');
        self::assertStringContainsString('1 of 1', $message);
        self::assertStringContainsString('Broken.php', $message);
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
            '--path' => [$this->tempDir],
            '--format' => 'json',
            '--output' => $destination,
        ], ['capture_stderr_separately' => true]);

        self::assertSame(4, $tester->getStatusCode());
        self::assertSame("existing bytes\n", file_get_contents($destination));
        $message = $this->assertIncomplete($tester, 'json', 1, 'Broken.php');
        self::assertStringContainsString('1 of 2', $message);
    }

    #[Test]
    public function itHoldsAPrivateGraphSiblingBeforeAnalysisAndDiscardsItOnFailure(): void
    {
        file_put_contents('Source.php', '<?php final class Source {}');
        file_put_contents('graph.json', 'OLD GRAPH');
        $observed = null;
        $analyzer = self::createStub(ObservedAnalysisInterface::class);
        $analyzer->method('analyzeObserved')->willReturnCallback(function () use (&$observed): never {
            $observed = scandir($this->tempDir);
            self::assertSame('OLD GRAPH', file_get_contents('graph.json'));
            throw new LogicException('Stop during analysis.');
        });
        $tester = new CommandTester($this->containerCommand($analyzer));
        $tester->execute(['--path' => ['Source.php'], '--format' => 'json', '--output' => 'graph.json']);
        self::assertSame(5, $tester->getStatusCode(), $tester->getDisplay());
        self::assertIsArray($observed);
        self::assertCount(1, array_diff($observed, ['.', '..', 'Source.php', 'graph.json']));
        self::assertSame('OLD GRAPH', file_get_contents('graph.json'));
        self::assertSame(['.', '..', 'Source.php', 'graph.json'], scandir($this->tempDir));
    }

    #[Test]
    public function itRefusesABogusDirectionOrFormatWithoutRunningAnalysis(): void
    {
        file_put_contents(
            $this->tempDir . '/ClassA.php',
            '<?php namespace Test; class ClassA { public function use(ClassB $b) {} }',
        );

        foreach ([['--direction' => 'NE'], ['--format' => 'yaml']] as $badOption) {
            $tester = $this->createCommandTester();
            $exit = $tester->execute(
                ['--path' => [$this->tempDir], '--format' => 'dot', ...$badOption],
                ['capture_stderr_separately' => true],
            );

            self::assertSame(3, $exit, (string) json_encode($badOption));
            if (isset($badOption['--direction'])) {
                self::assertStringContainsString('Unknown direction "NE"', $tester->getErrorOutput());
            }
            self::assertSame(0, $this->calls, 'the analyzer must not run for a refused ' . array_key_first($badOption));
        }

        // The positive control: the same spy, given valid input, does run —
        // proving the assertions above test a refusal, not a spy that never
        // fires.
        $tester = $this->createCommandTester();
        $exit = $tester->execute(['--format' => 'dot', '--path' => [$this->tempDir]]);
        self::assertSame(0, $exit);
        self::assertSame(1, $this->calls);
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
            '--path' => [$this->tempDir],
            '--direction' => 'bogus',
            '--format' => 'json',
        ]);

        self::assertSame(3, $exit);
        $decoded = json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('error', $decoded);
        self::assertStringContainsString('Graph projection options require --format=dot.', $decoded['error']);
        self::assertSame(3, $decoded['exit_code']);
    }

    #[Test]
    public function itRefusesAnUnwritableOutputPathBeforeAnalysis(): void
    {
        file_put_contents($this->tempDir . '/ClassA.php', '<?php namespace Test; class ClassA {}');
        $unwritableDir = $this->tempDir . '/locked';
        mkdir($unwritableDir, 0o555);

        $tester = $this->createCommandTester();
        $exit = $tester->execute(
            ['--format' => 'dot', '--path' => [$this->tempDir], '--output' => $unwritableDir . '/graph.dot'],
            ['capture_stderr_separately' => true],
        );

        self::assertSame(3, $exit);
        self::assertSame(0, $this->calls);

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

        $tester = $this->createCommandTester();
        $exit = $tester->execute(
            ['--format' => 'dot', '--path' => [$this->tempDir], '--output' => $this->tempDir . '/out'],
            ['capture_stderr_separately' => true],
        );

        self::assertSame(3, $exit, $tester->getErrorOutput());
        self::assertSame(0, $this->calls);
        self::assertStringContainsString('is a directory', $tester->getErrorOutput());
    }

    /** `build/graphs/` names a directory to put the graph in, which the write cannot become. */
    #[Test]
    public function itRefusesAnOutputPathEndingInASlashBeforeAnalysis(): void
    {
        file_put_contents($this->tempDir . '/ClassA.php', '<?php namespace Test; class ClassA {}');

        $tester = $this->createCommandTester();
        $exit = $tester->execute(
            ['--format' => 'dot', '--path' => [$this->tempDir], '--output' => $this->tempDir . '/nodir/'],
            ['capture_stderr_separately' => true],
        );

        self::assertSame(3, $exit, $tester->getErrorOutput());
        self::assertSame(0, $this->calls);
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

        $tester = $this->createCommandTester();
        $exit = $tester->execute(
            ['--format' => 'dot', '--path' => [$this->tempDir], '--output' => $this->tempDir . '/current.dot'],
            ['capture_stderr_separately' => true],
        );

        self::assertSame(0, $exit, $tester->getErrorOutput());
        self::assertTrue(is_link($this->tempDir . '/current.dot'), 'The link was replaced by a file.');
        self::assertMatchesRegularExpression('~\\A// [^\\n]+\\ndigraph Dependencies \\{~', (string) file_get_contents($this->tempDir . '/v2/graph.dot'));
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
            '--path' => [$this->tempDir],
            '--format' => $format,
            '--namespace' => ['subtree:Zzz\\Nope'],
        ], ['capture_stderr_separately' => true]);

        self::assertSame(3, $missExit);
        self::assertStringNotContainsString('digraph Dependencies', $miss->getDisplay());
        self::assertStringNotContainsString('"nodes"', $miss->getDisplay());

        $hit = $this->createCommandTester();
        $hitExit = $hit->execute([
            '--path' => [$this->tempDir],
            '--format' => $format,
            '--namespace' => ['subtree:Acme\\Deep'],
        ]);

        if ($format === 'json') {
            self::assertSame(3, $hitExit);
            self::assertSame(0, $this->calls);
            self::assertStringContainsString('require --format=dot', self::refusalText($miss, $format));
            self::assertStringContainsString('require --format=dot', self::refusalText($hit, $format));
            return;
        }
        self::assertSame(0, $hitExit);
        self::assertStringContainsString('Deep', $hit->getDisplay());
        self::assertStringNotContainsString('Other', $hit->getDisplay());

        // The control for the assertion above: `Other` is in the fixture and
        // is rendered when nothing filters it out, so its absence under
        // `--namespace` is the filter working rather than the fixture being
        // half-empty.
        $unfiltered = $this->createCommandTester();
        self::assertSame(0, $unfiltered->execute(['--path' => [$this->tempDir], '--format' => $format]));
        self::assertStringContainsString('Other', $unfiltered->getDisplay());
    }

    #[Test]
    public function itRefusesABareNamespaceBeforeProjection(): void
    {
        $this->writeTwoNamespaceFixture();

        $tester = $this->createCommandTester();
        $exit = $tester->execute([
            '--format' => 'dot',
            '--path' => [$this->tempDir],
            '--namespace' => ['Acme\\Deep'],
        ]);

        self::assertSame(3, $exit);
        self::assertStringContainsString('must use KIND:VALUE', $tester->getDisplay());
        self::assertSame(0, $this->calls);
    }

    #[Test]
    public function itNamesEveryUnboundIncludeNamespaceInDotDiagnostics(): void
    {
        $this->writeTwoNamespaceFixture();

        $tester = $this->createCommandTester();
        $exit = $tester->execute([
            '--path' => [$this->tempDir],
            '--format' => 'dot',
            '--namespace' => ['subtree:Acme\Deep', 'subtree:Zzz\Nope', 'subtree:Aaa\None'],
        ], ['capture_stderr_separately' => true]);

        self::assertSame(3, $exit);
        self::assertSame('', $tester->getDisplay());
        self::assertStringContainsString('Zzz\Nope', $tester->getErrorOutput());
        self::assertStringContainsString('Aaa\None', $tester->getErrorOutput());
        self::assertStringNotContainsString('Acme\Deep', $tester->getErrorOutput());
    }

    #[Test]
    #[DataProvider('provideExportFormats')]
    public function itRefusesAnUnboundNamespaceWithoutCreatingAnOutputFile(string $format): void
    {
        $this->writeTwoNamespaceFixture();
        $destination = $this->tempDir . '/graph.' . $format;

        $tester = $this->createCommandTester();
        $exit = $tester->execute([
            '--path' => [$this->tempDir],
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
            '--path' => [$this->tempDir],
            '--format' => $format,
            '--exclude-namespace' => ['subtree:Zzz\\Nope'],
        ], ['capture_stderr_separately' => true]));
        if ($format === 'json') {
            self::assertSame(0, $this->calls);
            self::assertStringContainsString('require --format=dot', self::refusalText($missed, $format));
            return;
        }
        self::assertStringContainsString('Zzz\\Nope', self::refusalText($missed, $format));

        $wrongCase = $this->createCommandTester();
        self::assertSame(3, $wrongCase->execute([
            '--path' => [$this->tempDir],
            '--format' => $format,
            '--exclude-namespace' => ['subtree:acme\\deep'],
        ], ['capture_stderr_separately' => true]));
        $refusal = self::refusalText($wrongCase, $format);
        self::assertStringContainsString('did you mean "Acme\\Deep"', $refusal);

        $correctCase = $this->createCommandTester();
        self::assertSame(0, $correctCase->execute([
            '--path' => [$this->tempDir],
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
        self::assertSame(3, $decoded['exit_code']);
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

    /** @param list<string> $excluded */
    private function assertEmptyCoverage(string $dot, array $excluded): void
    {
        self::assertSame(1, preg_match('~\A// (\S+) ~', $dot, $match));
        $tester = $this->createCommandTester();
        self::assertSame(0, $tester->execute(['id' => $match[1], '--format' => 'json']));
        $graph = json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertTrue($graph['complete']);
        self::assertSame([], $graph['nodes']);
        self::assertSame([], $graph['edges']);
        self::assertSame(['analyzedFiles' => [], 'generatedExcludedFiles' => [], 'excluded' => $excluded], $graph['coverage']);
    }

    private function assertIncomplete(CommandTester $tester, string $format, int $analyzed, string $failed): string
    {
        if ($format === 'json') {
            $refusal = json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
            self::assertSame(4, $refusal['exit_code']);
            self::assertArrayNotHasKey('nodes', $refusal);
            self::assertArrayNotHasKey('edges', $refusal);
            $message = $refusal['error'];
        } else {
            self::assertSame('', $tester->getDisplay());
            $message = $tester->getErrorOutput();
        }
        self::assertSame(1, preg_match('/Snapshot (\S+) is incomplete/', $message, $match), $message);
        self::assertStringContainsString('snapshot:show', $message);
        $show = (new ContainerFactory())->create()->get(SnapshotShowCommand::class);
        self::assertInstanceOf(SnapshotShowCommand::class, $show);
        $read = new CommandTester($show);
        self::assertSame(0, $read->execute(['id' => $match[1], '--format' => 'json'], ['capture_stderr_separately' => true]), $read->getDisplay());
        $summary = json_decode($read->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertFalse($summary['complete']);
        self::assertSame($analyzed, $summary['files']);
        self::assertSame([['parse', $failed]], $summary['failures']);

        return $message;
    }

    private function createCommandTester(): CommandTester
    {
        return new CommandTester($this->containerCommand());
    }

    private function containerCommand(?ObservedAnalysisInterface $analysis = null): SnapshotExportCommand
    {
        if ($this->command !== null) {
            $this->manifest->beginInvocation();

            return $this->command;
        }
        $container = (new ContainerFactory())->configure();
        $container->getAlias(ObservedAnalysisInterface::class)->setPublic(true);
        $container->getDefinition(AnalysisPreflight::class)->setPublic(true);
        if ($analysis === null) {
            $analysis = self::createStub(ObservedAnalysisInterface::class);
            $analysis->method('analyzeObserved')->willReturnCallback(function (...$arguments) use ($container) {
                ++$this->calls;
                $pipeline = $container->get(ObservedAnalysisInterface::class);
                self::assertInstanceOf(ObservedAnalysisInterface::class, $pipeline);

                return $pipeline->analyzeObserved(...$arguments);
            });
        }
        $container->set('test.export.analysis', $analysis);
        $container->getDefinition(SnapshotAnalysis::class)->setArgument('$analysis', new Reference('test.export.analysis'));
        $container->compile();
        $command = $container->get(SnapshotExportCommand::class);
        self::assertInstanceOf(SnapshotExportCommand::class, $command);
        $preflight = $container->get(AnalysisPreflight::class);
        self::assertInstanceOf(AnalysisPreflight::class, $preflight);
        $this->preflight = $preflight;
        $manifest = $container->get(ManifestSnapshotControlInterface::class);
        self::assertInstanceOf(ManifestSnapshotControlInterface::class, $manifest);
        $this->manifest = $manifest;
        $this->command = $command;
        $manifest->beginInvocation();

        return $command;
    }
}
