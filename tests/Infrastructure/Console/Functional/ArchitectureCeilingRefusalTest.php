<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Console\Functional;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Infrastructure\Console\Baseline\Generation\BaselineGenerateCommand;
use Qualimetrix\Infrastructure\Console\Check\CheckCommand;
use Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory;
use Qualimetrix\Tests\TestSupport\WorkingDirectory\RunsFromRepositoryRoot;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Exceeding `architecture.max_expanded_layers` raises
 * {@see \Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal}.
 * Both `CheckCommand` and `BaselineGenerateCommand` must classify it as a
 * configuration error and return exit code 3.
 *
 * The fixture reuses {@see \Qualimetrix\Tests\Analysis\Policy\Architecture\Integration\LayerTemplateExpansionIntegrationTest}'s
 * `TemplateSample` tree (3 modules) with the ceiling set to 1, which that
 * test already proves throws {@see \Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal}
 * at the pipeline level; this file's job is only the CLI-boundary fact —
 * which exit code and which stream each command turns that throw into.
 */
#[CoversClass(CheckCommand::class)]
#[CoversClass(BaselineGenerateCommand::class)]
final class ArchitectureCeilingRefusalTest extends TestCase
{
    use RunsFromRepositoryRoot;

    private const string FIXTURE_PATH = __DIR__ . '/../../../Analysis/Policy/Architecture/Fixtures/TemplateSample';

    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/qmx-arch-ceiling-' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0o755, true);
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->tempDir)) {
            return;
        }
        $files = glob($this->tempDir . '/*');
        foreach ($files === false ? [] : $files as $file) {
            @unlink($file);
        }
        @rmdir($this->tempDir);
    }

    #[Test]
    public function itRefusesAnExceededTemplateExpansionCeilingOnCheck(): void
    {
        $config = $this->writeCeilingConfig();

        $container = (new ContainerFactory())->create();
        $command = $container->get(CheckCommand::class);
        self::assertInstanceOf(CheckCommand::class, $command);

        $tester = new CommandTester($command);
        $tester->execute([
            'paths' => [self::FIXTURE_PATH],
            '--config' => $config,
            '--format' => 'json',
        ], ['capture_stderr_separately' => true]);

        self::assertSame(3, $tester->getStatusCode());
        $envelope = json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($envelope);
        self::assertSame(3, $envelope['exit_code']);
        self::assertStringContainsString('cumulative 2 across all templates', (string) $envelope['error']);
        self::assertStringContainsString('architecture.max_expanded_layers ceiling of 1', (string) $envelope['error']);
    }

    /**
     * The route M6 recorded as exit 1 on stdout: this command's own ladder
     * has since collapsed onto the same `ConfigurationRefusal` clause as
     * `check`, so the live outcome is exit 3, not the historical 1.
     */
    #[Test]
    public function itRefusesAnExceededTemplateExpansionCeilingOnBaselineGenerate(): void
    {
        $config = $this->writeCeilingConfig();
        $baseline = $this->tempDir . '/baseline.json';

        $container = (new ContainerFactory())->create();
        $command = $container->get(BaselineGenerateCommand::class);
        self::assertInstanceOf(BaselineGenerateCommand::class, $command);

        $tester = new CommandTester($command);
        $tester->execute([
            'baseline' => $baseline,
            'paths' => [self::FIXTURE_PATH],
            '--config' => $config,
        ], ['capture_stderr_separately' => true]);

        self::assertSame(3, $tester->getStatusCode());
        self::assertSame('', $tester->getDisplay());
        self::assertStringContainsString('Stopped at the first excess.', $tester->getErrorOutput());
        self::assertStringContainsString(
            'architecture.max_expanded_layers ceiling of 1',
            $tester->getErrorOutput(),
        );
        self::assertFalse(is_file($baseline), 'A refused run must not write a baseline file.');
    }

    /**
     * Ceiling = 1 against a 3-module fixture: {@see \Qualimetrix\Tests\Analysis\Policy\Architecture\Integration\LayerTemplateExpansionIntegrationTest::itFailsFastWhenTheCeilingIsBelowTheObservedCount()}
     * already proves this throws at the pipeline level; the config here is
     * the same shape as that test's `baseTemplateConfig()`, expressed as YAML
     * for the CLI boundary.
     */
    private function writeCeilingConfig(): string
    {
        $path = $this->tempDir . '/qmx.yaml';
        file_put_contents($path, <<<'YAML'
            architecture:
              layers:
                - name: shared
                  patterns: ['Fixtures\TemplateSample\Shared\**']
                - name: domain-{module}
                  patterns: ['Fixtures\TemplateSample\Module\{module}\Domain\**']
              allow:
                domain-*: ['shared']
                shared: []
              coverage: ignore
              max_expanded_layers: 1
            disabled_rules: ['coupling.*', 'health.*', 'maintainability.*', 'complexity.*', 'code-smell.*', 'design.*', 'cohesion.*', 'security.*', 'duplication.*']
            YAML);

        return $path;
    }
}
