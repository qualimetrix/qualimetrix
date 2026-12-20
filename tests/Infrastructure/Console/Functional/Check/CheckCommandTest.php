<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Console\Functional\Check;

use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\ProjectManifest\Contract\ManifestSnapshotControlInterface;
use Qualimetrix\Core\ProductIdentity;
use Qualimetrix\Infrastructure\Console\Baseline\Generation\BaselineGenerateCommand;
use Qualimetrix\Infrastructure\Console\Check\CheckCommand;
use Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory;
use RuntimeException;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ContainerBuilder;

#[CoversClass(CheckCommand::class)]
final class CheckCommandTest extends TestCase
{
    private static ?ContainerBuilder $container = null;

    public static function tearDownAfterClass(): void
    {
        self::$container = null;
    }

    private static function container(): ContainerBuilder
    {
        $container = self::$container ??= (new ContainerFactory())->create();
        $manifest = $container->get(ManifestSnapshotControlInterface::class);
        if (!$manifest instanceof ManifestSnapshotControlInterface) {
            throw new LogicException('The command fixture has no manifest snapshot lifetime owner.');
        }
        $manifest->beginInvocation();

        return $container;
    }
    private string $tempDir;
    private string $originalWorkingDirectory;

    protected function setUp(): void
    {
        // Create temporary directory for test files
        $this->tempDir = sys_get_temp_dir() . '/qmx-test-' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0777, true);
        $workingDirectory = getcwd();
        if ($workingDirectory === false || !chdir($this->tempDir)) {
            throw new RuntimeException('Cannot enter the fixture working directory');
        }
        $this->originalWorkingDirectory = $workingDirectory;

    }

    protected function tearDown(): void
    {
        if (!chdir($this->originalWorkingDirectory)) {
            throw new RuntimeException('Cannot restore the working directory');
        }

        // Clean up temporary directory
        if (is_dir($this->tempDir)) {
            $this->removeDirectory($this->tempDir);
        }
    }

    #[Test]
    public function itRefusesOnlyTheFileWithConflictingTraitComposition(): void
    {
        file_put_contents($this->tempDir . '/Broken.php', '<?php trait First { public function shared() {} } trait Second { public function shared() {} } class Broken { use First, Second; }');
        file_put_contents($this->tempDir . '/Valid.php', '<?php class Valid { public function valid() { goto done; done: return; } }');
        $tester = $this->createCommandTester();
        $tester->execute(['paths' => [$this->tempDir], '--format' => 'json', '--no-cache' => true, '--workers' => '0', '--only-rule' => ['code-smell.goto']]);
        self::assertSame(4, $tester->getStatusCode(), $tester->getDisplay());
        $report = json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(1, $report['summary']['filesAnalyzed']);
        self::assertStringContainsString('Broken.php', $tester->getDisplay());
        self::assertStringContainsString('Broken', $tester->getDisplay());
        self::assertStringContainsString('Conflicting trait methods', $tester->getDisplay());
        self::assertStringContainsString('code-smell.goto', $tester->getDisplay());
        self::assertStringNotContainsString('Configuration error', $tester->getDisplay());
    }

    #[Test]
    public function itRefusesInvalidTraitConsumersInDeclarationOrderRegardlessOfCalls(): void
    {
        file_put_contents($this->tempDir . '/02.php', '<?php enum A { use T { x as y; } }');
        file_put_contents($this->tempDir . '/03.php', '<?php trait T {} enum B { use T { x as y; } }');
        foreach (['', 'B::ping();'] as $body) {
            file_put_contents($this->tempDir . '/01.php', '<?php class Caller { function f() { ' . $body . ' } }');
            $tester = $this->createCommandTester();
            $tester->execute(['paths' => [$this->tempDir], '--format' => 'json', '--no-cache' => true, '--workers' => '0', '--only-rule' => ['code-smell.goto']]);
            self::assertSame(4, $tester->getStatusCode(), $tester->getDisplay());
            $report = json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
            self::assertSame(1, $report['summary']['filesAnalyzed']);
            self::assertSame(
                ['A: Unknown trait alias method x', 'B: Unknown trait alias method x'],
                array_column($report['coverage']['failures'], 'message'),
            );
        }
    }

    #[Test]
    public function itRefusesAnAmbiguousClassSelectionWithBothDeclarations(): void
    {
        file_put_contents($this->tempDir . '/First.php', '<?php class Repeated {}');
        file_put_contents($this->tempDir . '/Second.php', '<?php class Repeated {}');
        foreach (['json', 'summary'] as $format) {
            $tester = $this->createCommandTester();
            $tester->execute(['paths' => [$this->tempDir], '--format' => $format, '--no-cache' => true, '--workers' => '0', '--class' => 'Repeated']);
            self::assertSame(3, $tester->getStatusCode(), $tester->getDisplay());
            self::assertStringContainsString('First.php', $tester->getDisplay());
            self::assertStringContainsString('Second.php', $tester->getDisplay());
            self::assertStringContainsString('Analyse one of these files alone to select its declaration: `First.php`, `Second.php`.', $tester->getDisplay());
            self::assertStringNotContainsString('Internal error', $tester->getDisplay());
        }
    }

    #[Test]
    public function itExplainsWhenOneFileCannotDisambiguateAClassSelection(): void
    {
        file_put_contents($this->tempDir . '/Repeated.php', '<?php if (true) { class Repeated {} } else { class Repeated {} }');
        $tester = $this->createCommandTester();
        $tester->execute(['paths' => [$this->tempDir], '--format' => 'summary', '--no-cache' => true, '--workers' => '0', '--class' => 'Repeated']);

        self::assertSame(3, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('Exact selection is unavailable when one file declares the class more than once; analyse the file without --class or rename one declaration.', $tester->getDisplay());
        self::assertStringNotContainsString('alone to select', $tester->getDisplay());
    }

    #[Test]
    public function itDoesNotSuggestAFileWhenEveryDeclaringFileRemainsAmbiguous(): void
    {
        file_put_contents($this->tempDir . '/First.php', '<?php if (true) { class Repeated {} } else { class Repeated {} }');
        file_put_contents($this->tempDir . '/Second.php', '<?php if (true) { class Repeated {} } else { class Repeated {} }');
        $tester = $this->createCommandTester();
        $tester->execute(['paths' => [$this->tempDir], '--format' => 'summary', '--no-cache' => true, '--workers' => '0', '--class' => 'Repeated']);

        self::assertSame(3, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('Every declaring file contains the class more than once; analyse without --class or rename declarations.', $tester->getDisplay());
        self::assertStringNotContainsString('alone to select', $tester->getDisplay());
    }

    #[Test]
    public function itSuggestsADeclaringFileWhenOneFileSelectsASingleDeclaration(): void
    {
        file_put_contents($this->tempDir . '/Ambiguous.php', '<?php if (true) { class Repeated {} } else { class Repeated {} }');
        file_put_contents($this->tempDir . '/Singleton.php', '<?php class Repeated {}');
        $tester = $this->createCommandTester();
        $tester->execute(['paths' => [$this->tempDir], '--format' => 'summary', '--no-cache' => true, '--workers' => '0', '--class' => 'Repeated']);

        self::assertSame(3, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('Analyse `Singleton.php` alone to select its declaration.', $tester->getDisplay());
        self::assertStringNotContainsString('Every declaring file contains the class more than once', $tester->getDisplay());
    }

    #[Test]
    public function itSuggestsOnlyTheSingletonFileForTheNamespacedDuplicate(): void
    {
        file_put_contents($this->tempDir . '/one.php', '<?php namespace App; class Dup {}');
        file_put_contents($this->tempDir . '/two.php', '<?php namespace App; if (true) { class Dup {} } else { class Dup {} }');
        $tester = $this->createCommandTester();
        $tester->execute(['paths' => [$this->tempDir], '--format' => 'summary', '--no-cache' => true, '--workers' => '0', '--class' => 'App\\Dup']);

        self::assertSame(3, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('Analyse `one.php` alone to select its declaration.', $tester->getDisplay());
        self::assertStringNotContainsString('`two.php`', $tester->getDisplay());
    }

    #[Test]
    public function itCapsDeclaringFileAdviceAtFiveSortedNames(): void
    {
        foreach (['G', 'F', 'E', 'D', 'C', 'B', 'A'] as $name) {
            file_put_contents($this->tempDir . '/' . $name . '.php', '<?php class Repeated {}');
        }
        $tester = $this->createCommandTester();
        $tester->execute(['paths' => [$this->tempDir], '--format' => 'summary', '--no-cache' => true, '--workers' => '0', '--class' => 'Repeated']);

        self::assertSame(3, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('Analyse one of these files alone to select its declaration: `A.php`, `B.php`, `C.php`, `D.php`, `E.php`, and 2 more.', $tester->getDisplay());
        self::assertStringNotContainsString('`F.php`', $tester->getDisplay());
        self::assertStringNotContainsString('`G.php`', $tester->getDisplay());
    }

    #[Test]
    public function itKeepsPopulationBoundariesAndUnconfiguredArchitectureOutOfTheIncompleteWarning(): void
    {
        mkdir($this->tempDir . '/Child');
        file_put_contents($this->tempDir . '/Child/Simple.php', '<?php namespace App\\Child; interface Contract {} enum Status { case Active; } trait SharedBehavior { public function shared(): void {} } class Simple { public function method(): void {} }');
        $tester = $this->createCommandTester();
        $tester->execute([
            'paths' => [$this->tempDir],
            '--format' => 'summary',
            '--no-cache' => true,
            '--workers' => '0',
            '--fail-on' => 'warning',
        ]);
        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringNotContainsString('Rule population incomplete', $tester->getDisplay());
    }

    #[Test]
    public function itAnalyzesSimplePhpFile(): void
    {
        // Create a simple PHP file
        $testFile = $this->tempDir . '/SimpleClass.php';
        file_put_contents($testFile, '<?php class SimpleClass { public function method(): int { return 42; } }');

        // Create command from DI container
        $commandTester = $this->createCommandTester();
        $commandTester->execute([
            'paths' => [$this->tempDir],
            '--format' => 'text',
            '--no-progress' => true,
            '--disable-rule' => ['computed', 'health.*', 'architecture.layer-violation', 'coupling.class-rank'],
        ]);

        // Assert success (exit code 0 - no findings)
        self::assertSame(0, $commandTester->getStatusCode());
        $output = $commandTester->getDisplay();
        // Text format shows "0 error(s), 0 warning(s) in X file(s)"
        self::assertStringContainsString('0 error(s), 0 warning(s)', $output);
    }

    /**
     * `check`'s own output is entirely the formatter's — the formatters
     * already carry the pointer — so this command adds no tail of its own,
     * only the `Help:` line.
     */
    #[Test]
    public function itAdvertisesTheDocsAddressInItsHelp(): void
    {
        $container = self::container();
        $command = $container->get(CheckCommand::class);
        self::assertInstanceOf(CheckCommand::class, $command);

        self::assertStringContainsString('Docs: ' . ProductIdentity::llmsTxtUrl(), $command->getHelp());
    }

    #[Test]
    public function itDetectsComplexityFindings(): void
    {
        // Create a PHP file with high complexity
        $complexCode = '<?php
class ComplexClass {
    public function complexMethod($a, $b, $c) {
        if ($a > 0) {
            if ($b > 0) {
                if ($c > 0) {
                    for ($i = 0; $i < 10; $i++) {
                        if ($i % 2 == 0) {
                            echo "even";
                        } else {
                            echo "odd";
                        }
                    }
                } else {
                    echo "c negative";
                }
            } else {
                echo "b negative";
            }
        } else {
            echo "a negative";
        }
        return $a + $b + $c;
    }
}';
        $testFile = $this->tempDir . '/ComplexClass.php';
        file_put_contents($testFile, $complexCode);

        // Create command from DI container
        $commandTester = $this->createCommandTester();
        $commandTester->execute([
            'paths' => [$this->tempDir],
            '--format' => 'text',
            '--no-progress' => true,
        ]);

        // Assert warnings (exit code 1 or 2 - has warnings or errors)
        self::assertContains($commandTester->getStatusCode(), [1, 2]);
        $output = $commandTester->getDisplay();
        // Output format: "X error(s), Y warning(s) in Z file(s)"
        self::assertMatchesRegularExpression('/\d+ (error|warning)\(s\)/', $output);
        self::assertStringContainsString('ComplexClass', $output);
    }

    #[Test]
    public function itSupportsJsonFormat(): void
    {
        // Create a simple PHP file
        $testFile = $this->tempDir . '/SimpleClass.php';
        file_put_contents($testFile, '<?php class SimpleClass {}');

        // Create command from DI container
        $commandTester = $this->createCommandTester();
        $commandTester->execute([
            'paths' => [$this->tempDir],
            '--format' => 'json',
            '--no-progress' => true,
            '--disable-rule' => ['computed', 'health.*', 'architecture.layer-violation', 'coupling.class-rank'],
        ]);

        // Assert success
        self::assertSame(0, $commandTester->getStatusCode());
        $output = $commandTester->getDisplay();

        // Verify JSON output (config warnings may precede the document in stdout)
        $json = json_decode(self::extractJsonObject($output), true);
        self::assertIsArray($json);
        // JSON format uses summary structure with meta, health, worst offenders, and findings
        self::assertArrayHasKey('meta', $json);
        self::assertArrayHasKey('summary', $json);
        self::assertArrayHasKey('violations', $json);
    }

    #[Test]
    public function itRespectsExcludeOption(): void
    {
        // Create directory structure
        $srcDir = $this->tempDir . '/src';
        $vendorDir = $this->tempDir . '/vendor';
        mkdir($srcDir);
        mkdir($vendorDir);

        // Create files in both directories
        file_put_contents($srcDir . '/Class.php', '<?php class MyClass {}');
        file_put_contents($vendorDir . '/Dependency.php', '<?php class Dependency {}');

        // Create command from DI container
        $commandTester = $this->createCommandTester();
        $workingDirectory = getcwd();
        self::assertNotFalse($workingDirectory);
        try {
            chdir($this->tempDir);
            $commandTester->execute([
                'paths' => ['.'],
                '--exclude' => ['exact:vendor'],
                '--format' => 'text',
                '--no-progress' => true,
                '--disable-rule' => ['computed', 'health.*', 'architecture.layer-violation', 'coupling.class-rank'],
            ]);
        } finally {
            chdir($workingDirectory);
        }

        // Assert success
        self::assertSame(0, $commandTester->getStatusCode());
        $output = $commandTester->getDisplay();
        // Output shows "0 error(s), 0 warning(s) in 1 file(s)"
        self::assertStringContainsString('0 error(s), 0 warning(s)', $output);
        // Files analyzed should only be from src/
        self::assertStringContainsString('1 file', $output);
    }

    #[Test]
    public function itSupportsBaselineGeneration(): void
    {
        // Create a PHP file with finding
        $complexCode = '<?php
class ComplexClass {
    public function complexMethod($a) {
        if ($a > 0) {
            if ($a > 1) {
                if ($a > 2) {
                    if ($a > 3) {
                        if ($a > 4) {
                            return "very high";
                        }
                    }
                }
            }
        }
        return "low";
    }
}';
        $testFile = $this->tempDir . '/ComplexClass.php';
        file_put_contents($testFile, $complexCode);

        $baselinePath = $this->tempDir . '/baseline.json';

        // Capture is `baseline:generate`'s job; `check` only reads a baseline.
        $commandTester = $this->createBaselineGenerateTester();
        $commandTester->execute([
            'baseline' => $baselinePath,
            'paths' => [$this->tempDir],
        ]);

        // Assert baseline was generated
        self::assertFileExists($baselinePath);
        $output = $commandTester->getDisplay();
        self::assertStringContainsString('Baseline', $output);
        self::assertStringContainsString('written to', $output);
    }

    #[Test]
    public function itUsesBaseline(): void
    {
        // Create a PHP file with finding
        $complexCode = '<?php
class ComplexClass {
    public function complexMethod($a) {
        if ($a > 0) {
            if ($a > 1) {
                if ($a > 2) {
                    if ($a > 3) {
                        if ($a > 4) {
                            return "very high";
                        }
                    }
                }
            }
        }
        return "low";
    }
}';
        $testFile = $this->tempDir . '/ComplexClass.php';
        file_put_contents($testFile, $complexCode);

        $baselinePath = $this->tempDir . '/baseline.json';

        // First, generate baseline
        $commandTester = $this->createBaselineGenerateTester();
        $commandTester->execute([
            'baseline' => $baselinePath,
            'paths' => [$this->tempDir],
        ]);

        // Now analyze with baseline - should show no new findings.
        // The layer rule is disabled for the same reason its siblings in this
        // file disable it: the command discovers this repository's own
        // qmx.yaml, whose declared layers cannot match a one-file temp
        // project. Those diagnostics report a configuration error, so they
        // are neither baselineable nor gated by fail_on — which is correct
        // for a real project and pure noise for a fixture that is not the
        // project the layers describe.
        $commandTester2 = $this->createCommandTester();
        $commandTester2->execute([
            'paths' => [$this->tempDir],
            '--baseline' => $baselinePath,
            '--no-progress' => true,
            '--disable-rule' => ['architecture.layer-violation'],
        ]);

        // Assert no findings (all in baseline)
        $output = $commandTester2->getDisplay();
        self::assertSame(0, $commandTester2->getStatusCode(), "Baseline should suppress all violations. Output:\n" . $output);
    }

    #[Test]
    public function itSupportsCheckstyleFormat(): void
    {
        $testFile = $this->tempDir . '/SimpleClass.php';
        file_put_contents($testFile, '<?php class SimpleClass { public function method(): int { return 42; } }');

        $commandTester = $this->createCommandTester();
        $commandTester->execute([
            'paths' => [$this->tempDir],
            '--format' => 'checkstyle',
            '--no-progress' => true,
            '--disable-rule' => ['computed', 'health.*', 'architecture.layer-violation', 'coupling.class-rank'],
        ]);

        self::assertSame(0, $commandTester->getStatusCode());
        $output = $commandTester->getDisplay();
        self::assertStringContainsString('<?xml', $output);
        self::assertStringContainsString('<checkstyle', $output);
    }

    #[Test]
    public function itSupportsSarifFormat(): void
    {
        $testFile = $this->tempDir . '/SimpleClass.php';
        file_put_contents($testFile, '<?php class SimpleClass { public function method(): int { return 42; } }');

        $commandTester = $this->createCommandTester();
        $commandTester->execute([
            'paths' => [$this->tempDir],
            '--format' => 'sarif',
            '--no-progress' => true,
            '--disable-rule' => ['computed', 'health.*', 'architecture.layer-violation', 'coupling.class-rank'],
        ]);

        self::assertSame(0, $commandTester->getStatusCode());
        $output = $commandTester->getDisplay();
        $json = json_decode(self::extractJsonObject($output), true);
        self::assertIsArray($json);
        self::assertArrayHasKey('$schema', $json);
        self::assertSame('2.1.0', $json['version']);
        self::assertArrayHasKey('runs', $json);
    }

    #[Test]
    public function itSupportsGitlabFormat(): void
    {
        $testFile = $this->tempDir . '/SimpleClass.php';
        file_put_contents($testFile, '<?php class SimpleClass { public function method(): int { return 42; } }');

        $commandTester = $this->createCommandTester();
        $commandTester->execute([
            'paths' => [$this->tempDir],
            '--format' => 'gitlab',
            '--no-progress' => true,
            '--disable-rule' => ['computed', 'health.*', 'architecture.layer-violation', 'coupling.class-rank'],
        ]);

        self::assertSame(0, $commandTester->getStatusCode());
        $output = $commandTester->getDisplay();
        // GitLab format outputs a JSON array (empty when no findings)
        $json = json_decode(self::extractJsonArrayOrObject($output), true);
        self::assertIsArray($json);
    }

    #[Test]
    public function itSupportsHealthFormat(): void
    {
        $testFile = $this->tempDir . '/SimpleClass.php';
        file_put_contents($testFile, '<?php class SimpleClass { public function method(): int { return 42; } }');

        $commandTester = $this->createCommandTester();
        $commandTester->execute([
            'paths' => [$this->tempDir],
            '--format' => 'health',
            '--no-progress' => true,
            '--disable-rule' => ['computed', 'health.*', 'architecture.layer-violation', 'coupling.class-rank'],
        ]);

        self::assertSame(0, $commandTester->getStatusCode());
        $output = $commandTester->getDisplay();
        self::assertStringContainsString('Health Report', $output);
    }

    #[Test]
    public function itSupportsSummaryFormat(): void
    {
        $testFile = $this->tempDir . '/SimpleClass.php';
        file_put_contents($testFile, '<?php class SimpleClass { public function method(): int { return 42; } }');

        $commandTester = $this->createCommandTester();
        $commandTester->execute([
            'paths' => [$this->tempDir],
            '--format' => 'summary',
            '--no-progress' => true,
            '--disable-rule' => ['computed', 'health.*', 'architecture.layer-violation', 'coupling.class-rank'],
        ]);

        self::assertSame(0, $commandTester->getStatusCode());
        $output = $commandTester->getDisplay();
        // Summary format shows file count and finding summary
        self::assertStringContainsString('1 file', $output);
    }

    #[Test]
    public function itSupportsGithubActionsFormat(): void
    {
        // GitHub Actions format only produces output when there are findings
        $testFile = $this->tempDir . '/SimpleClass.php';
        file_put_contents($testFile, '<?php class SimpleClass { public function method(): int { return 42; } }');

        $commandTester = $this->createCommandTester();
        $commandTester->execute([
            'paths' => [$this->tempDir],
            '--format' => 'github',
            '--no-progress' => true,
            '--disable-rule' => ['computed', 'health.*', 'architecture.layer-violation', 'coupling.class-rank'],
        ]);

        // No findings -> empty output, exit code 0
        self::assertSame(0, $commandTester->getStatusCode());
    }

    #[Test]
    public function itSupportsGithubActionsFormatWithFindings(): void
    {
        $complexCode = '<?php
class ComplexClass {
    public function complexMethod($a, $b, $c) {
        if ($a > 0) {
            if ($b > 0) {
                if ($c > 0) {
                    for ($i = 0; $i < 10; $i++) {
                        if ($i % 2 == 0) {
                            echo "even";
                        } else {
                            echo "odd";
                        }
                    }
                }
            }
        }
        return $a + $b + $c;
    }
}';
        $testFile = $this->tempDir . '/ComplexClass.php';
        file_put_contents($testFile, $complexCode);

        $commandTester = $this->createCommandTester();
        $commandTester->execute([
            'paths' => [$this->tempDir],
            '--format' => 'github',
            '--no-progress' => true,
        ]);

        self::assertContains($commandTester->getStatusCode(), [1, 2]);
        $output = $commandTester->getDisplay();
        // GitHub Actions format uses ::warning or ::error prefix
        self::assertMatchesRegularExpression('/::(warning|error)\s/', $output);
    }

    #[Test]
    public function itRunsHealthFormatWithComputedMetrics(): void
    {
        // End-to-end test: full pipeline with health scores computed
        $testFile = $this->tempDir . '/SimpleClass.php';
        file_put_contents($testFile, '<?php
namespace App;

class SimpleClass {
    private int $value;

    public function getValue(): int { return $this->value; }
    public function setValue(int $v): void { $this->value = $v; }
}');

        $commandTester = $this->createCommandTester();
        $commandTester->execute([
            'paths' => [$this->tempDir],
            '--format' => 'health',
            '--no-progress' => true,
            // Do NOT disable the computed-metric family — test full pipeline
        ]);

        $output = $commandTester->getDisplay();
        self::assertStringContainsString('Health Report', $output);
        // Health dimensions should be present
        self::assertMatchesRegularExpression('/Complexity|Cohesion|Coupling|Maintainability|Overall/i', $output);
    }

    #[Test]
    public function itAppliesSymbolHealthSuppressionWithoutHidingSiblingDimensions(): void
    {
        $testFile = $this->tempDir . '/PoorHealth.php';
        file_put_contents($testFile, <<<'PHP'
<?php

namespace App;

/**
 * @qmx-ignore health.cohesion -- Independent projections are intentional.
 */
final class PoorHealth
{
    private $one;
    private $two;
    private $three;
    private $four;
    private $five;
    private $six;

    public function one() { return $this->one; }
    public function two() { return $this->two; }
    public function three() { return $this->three; }
    public function four() { return $this->four; }
    public function five() { return $this->five; }
    public function six() { return $this->six; }
}
PHP);
        $configPath = $this->tempDir . '/qmx.yaml';
        file_put_contents($configPath, <<<'YAML'
rules:
  health.cohesion:
    enabled: true
YAML);

        $commandTester = $this->createCommandTester();
        $commandTester->execute([
            'paths' => [$this->tempDir],
            '--config' => $configPath,
            '--format' => 'json',
            '--workers' => 0,
            '--no-cache' => true,
            '--no-progress' => true,
            '--only-rule' => ['health.*'],
        ]);

        /** @var array{violations: list<array{symbol: string, code: string}>} $report */
        $report = json_decode(self::extractJsonObject($commandTester->getDisplay()), true, 512, \JSON_THROW_ON_ERROR);
        $classCodes = array_column(array_values(array_filter(
            $report['violations'],
            static fn(array $finding): bool => $finding['symbol'] === 'App\\PoorHealth',
        )), 'code');

        self::assertNotContains('health.cohesion', $classCodes);
        self::assertContains('health.typing', $classCodes);
    }

    /**
     * Creates a CommandTester for CheckCommand from DI container.
     */
    private function createCommandTester(): CommandTester
    {
        $container = self::container();

        /** @var CheckCommand $command */
        $command = $container->get(CheckCommand::class);

        $application = new Application();
        $application->addCommand($command);

        return new CommandTester($command);
    }

    private function createBaselineGenerateTester(): CommandTester
    {
        $container = self::container();

        /** @var BaselineGenerateCommand $command */
        $command = $container->get(BaselineGenerateCommand::class);

        $application = new Application();
        $application->addCommand($command);

        return new CommandTester($command);
    }

    /**
     * Extracts a JSON object document from the captured stdout. Configuration
     * warnings (e.g. architecture wildcard-self-allow notices) are written to the same
     * stream before the document; we anchor on the first byte offset from which
     * {@see json_decode} succeeds.
     */
    private static function extractJsonObject(string $output): string
    {
        return self::firstParseableJsonFragment($output, ['{']);
    }

    /**
     * Like {@see extractJsonObject()} but tolerant of either a `{...}` document
     * or a `[...]` array (used by the GitLab Code Quality format).
     */
    private static function extractJsonArrayOrObject(string $output): string
    {
        return self::firstParseableJsonFragment($output, ['{', '[']);
    }

    /**
     * Scans every occurrence of an opening token in {@code $output} and returns
     * the suffix starting at the first position that produces valid JSON. This
     * naturally skips a `[` inside a `[12:34:56]` warning timestamp because the
     * remainder of the line will not parse as JSON.
     *
     * @param list<string> $openers
     */
    private static function firstParseableJsonFragment(string $output, array $openers): string
    {
        foreach (str_split($output) as $offset => $char) {
            if (!\in_array($char, $openers, true)) {
                continue;
            }
            $candidate = substr($output, $offset);
            json_decode($candidate, true);
            if (json_last_error() === \JSON_ERROR_NONE) {
                return $candidate;
            }
        }
        return $output;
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
}
