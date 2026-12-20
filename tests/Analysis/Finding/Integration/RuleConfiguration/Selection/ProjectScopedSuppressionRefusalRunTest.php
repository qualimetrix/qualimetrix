<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Finding\Integration\RuleConfiguration\Selection;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Finding\RuleConfiguration\Selection\RuleEnablementResolver;
use Qualimetrix\Infrastructure\Console\Baseline\Generation\BaselineGenerateCommand;
use Qualimetrix\Infrastructure\Console\Check\CheckCommand;
use Qualimetrix\Infrastructure\Console\Directives\DirectivesCommand;
use Qualimetrix\Infrastructure\Console\GraphExport\GraphExportCommand;
use Qualimetrix\Infrastructure\Console\RuleListing\RulesCommand;
use Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * A per-rule `suppress_namespaces` / `suppress_paths` list on a producer whose
 * channels are all project-scoped, through the real container and the commands
 * that resolve the finding configuration.
 *
 * The refusal lives in the configuration stage, so a test of the judgement
 * alone would pass with the file scope never wired into the resolver.
 */
#[CoversClass(RuleEnablementResolver::class)]
final class ProjectScopedSuppressionRefusalRunTest extends TestCase
{
    private string $fixture = '';

    protected function setUp(): void
    {
        $this->fixture = sys_get_temp_dir() . '/qmx-project-scoped-suppression-' . bin2hex(random_bytes(6));
        mkdir($this->fixture . '/src', 0o755, true);
        file_put_contents(
            $this->fixture . '/composer.json',
            json_encode(['autoload' => ['psr-4' => ['Sample\\' => 'src/']]], \JSON_THROW_ON_ERROR),
        );
        file_put_contents($this->fixture . '/src/Service.php', "<?php\n\nnamespace Sample;\n\nclass Service {}\n");
    }

    protected function tearDown(): void
    {
        foreach (['/src/Service.php', '/composer.json', '/qmx.yaml', '/baseline.json', '/baseline.json.lock'] as $file) {
            @unlink($this->fixture . $file);
        }
        foreach (['/src', ''] as $dir) {
            @rmdir($this->fixture . $dir);
        }
    }

    /** @return iterable<string, array{class-string<Command>, array<string, mixed>}> */
    public static function commands(): iterable
    {
        yield 'check' => [CheckCommand::class, ['paths' => ['src'], '--workers' => '0', '--no-cache' => true]];
        yield 'directives' => [DirectivesCommand::class, ['paths' => ['src']]];
        yield 'baseline:generate' => [BaselineGenerateCommand::class, ['baseline' => 'baseline.json', 'paths' => ['src'], '--workers' => '0', '--no-cache' => true]];
    }

    /**
     * @param class-string<Command> $command
     * @param array<string, mixed> $arguments
     */
    #[Test]
    #[DataProvider('commands')]
    public function itRefusesProjectOnlySuppressionAtEveryCommandThatResolvesTheConfiguration(string $command, array $arguments): void
    {
        $tester = $this->execute($command, $arguments, "rules:\n  baseline.unused-entry:\n    suppress_namespaces:\n      - {subtree: Sample}\n");

        $output = $tester->getDisplay() . $tester->getErrorOutput();
        self::assertSame(3, $tester->getStatusCode(), $output);
        self::assertStringContainsString('Option "suppress_namespaces" for rule "baseline.unused-entry"', $output);
        self::assertStringContainsString('project-level', $output);
        self::assertFileDoesNotExist($this->fixture . '/baseline.json');
    }

    /**
     * `rules` judges the document from its own call site and lets the refusal
     * reach the application's exit-code ladder instead of returning a status.
     */
    #[Test]
    public function itRefusesProjectOnlySuppressionInTheRuleListing(): void
    {
        $this->expectException(ConfigurationRefusal::class);
        $this->expectExceptionMessage('Option "suppress_namespaces" for rule "baseline.unused-entry"');

        $this->execute(RulesCommand::class, [], "rules:\n  baseline.unused-entry:\n    suppress_namespaces:\n      - {subtree: Sample}\n");
    }

    /** The graph export never interprets rule options, so the same file is accepted there. */
    #[Test]
    public function itLeavesGraphExportUnaffected(): void
    {
        $tester = $this->execute(
            GraphExportCommand::class,
            ['paths' => ['src'], '--workers' => '0', '--no-cache' => true],
            "rules:\n  baseline.unused-entry:\n    suppress_namespaces:\n      - {subtree: Sample}\n",
        );

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay() . $tester->getErrorOutput());
    }

    #[Test]
    public function itAlsoRefusesPathSuppressionForAProjectOnlyProducer(): void
    {
        $tester = $this->execute(CheckCommand::class, ['paths' => ['src'], '--workers' => '0', '--no-cache' => true], "rules:\n  baseline.unused-entry:\n    suppress_paths:\n      - {subtree: src}\n");

        $output = $tester->getDisplay() . $tester->getErrorOutput();
        self::assertSame(3, $tester->getStatusCode(), $output);
        self::assertStringContainsString('Option "suppress_paths" for rule "baseline.unused-entry"', $output);
    }

    #[Test]
    public function itRefusesTheOptionWrittenThroughRuleOpt(): void
    {
        $tester = $this->execute(
            CheckCommand::class,
            ['paths' => ['src'], '--workers' => '0', '--no-cache' => true, '--rule-opt' => ['baseline.unused-entry:suppress-namespaces=subtree:Sample']],
            "cache:\n  enabled: false\n",
        );

        $output = $tester->getDisplay() . $tester->getErrorOutput();
        self::assertSame(3, $tester->getStatusCode(), $output);
        self::assertStringContainsString('Option "suppress_namespaces" for rule "baseline.unused-entry"', $output);
    }

    /** The mixed producer keeps its keys: one of its channels is about a class. */
    #[Test]
    public function itAcceptsAProducerThatHasAFileScopedChannel(): void
    {
        $tester = $this->execute(CheckCommand::class, ['paths' => ['src'], '--workers' => '0', '--no-cache' => true], "rules:\n  cohesion.lcom:\n    suppress_namespaces:\n      - {subtree: Sample}\n");

        self::assertNotSame(3, $tester->getStatusCode(), $tester->getDisplay() . $tester->getErrorOutput());
    }

    #[Test]
    public function itSuppressesSitesBySourceWhileKeepingTheComponent(): void
    {
        file_put_contents($this->fixture . '/src/Service.php', <<<'PHP'
            <?php
            namespace Sample;
            class Service { public \Elsewhere\Client $client; }
            namespace Elsewhere;
            class Client { public \Sample\Service $service; }
            PHP);
        $tester = $this->execute(CheckCommand::class, [
            'paths' => ['src'], '--workers' => '0', '--no-cache' => true,
            '--format' => 'json', '--only-rule' => ['architecture.circular-dependency'],
        ], "rules:\n  architecture.circular-dependency:\n    suppress_namespaces:\n      - {subtree: Sample}\n");
        self::assertSame(2, $tester->getStatusCode(), $tester->getErrorOutput());
        $rows = json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR)['violations'];
        self::assertEqualsCanonicalizing(['architecture.circular-dependency', 'architecture.cycle-edge'], array_column($rows, 'channel'));
        self::assertSame('Elsewhere\Client', array_column($rows, 'symbol', 'channel')['architecture.cycle-edge']);
    }

    #[Test]
    public function itAcceptsAnEmptyList(): void
    {
        $tester = $this->execute(CheckCommand::class, ['paths' => ['src'], '--workers' => '0', '--no-cache' => true], "rules:\n  baseline.unused-entry:\n    suppress_namespaces: []\n    suppress_paths: null\n");

        self::assertNotSame(3, $tester->getStatusCode(), $tester->getDisplay() . $tester->getErrorOutput());
    }

    /**
     * @param class-string<Command> $commandClass
     * @param array<string, mixed> $arguments
     */
    private function execute(string $commandClass, array $arguments, string $yaml): CommandTester
    {
        file_put_contents($this->fixture . '/qmx.yaml', $yaml);
        $command = (new ContainerFactory())->create()->get($commandClass);
        self::assertInstanceOf($commandClass, $command);
        $tester = new CommandTester($command);
        $previous = (string) getcwd();
        chdir($this->fixture);

        try {
            $tester->execute(
                $arguments,
                ['capture_stderr_separately' => true],
            );
        } finally {
            chdir($previous);
        }

        return $tester;
    }
}
