<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Console\Functional\Command;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Infrastructure\Console\Application\Application;
use Qualimetrix\Infrastructure\Console\Check\CheckCommand;
use Qualimetrix\Infrastructure\Console\Refusal\RefusalPresenter;
use Qualimetrix\Infrastructure\Console\Terminal\Diagnostics\ErrorStream;
use Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory;
use RuntimeException;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Process\Process;

/**
 * A finding about the project survives a report narrowed to a git range —
 * observed where a user observes it, as the exit code of `check`.
 *
 * The unit sweep in
 * {@see \Qualimetrix\Tests\Reporting\Integration\FindingProjection\ProjectScopedChannelProjectionTest}
 * pins the same promise per stage. This class exists because the defect was
 * only visible end to end: `architecture.unassigned-class` was exempt from
 * `suppress_paths` and `suppress_namespaces` and silently dropped by the git
 * scope, so `--report=git:staged` turned the gate a user had switched on into
 * a green build with nothing printed to say what had happened.
 *
 * The repository starts with nothing staged so a test can request an empty scope.
 */
final class CheckCommandProjectScopedGateTest extends TestCase
{
    private const int EXIT_ERROR = 2;

    private const string PROJECT_SCOPED_CHANNEL = 'architecture.unassigned-class';

    private const string FILE_SCOPED_CHANNEL = 'complexity.ccn';

    private string $tempDir;

    private string $originalCwd;

    protected function setUp(): void
    {
        $this->originalCwd = (string) getcwd();

        $tempDir = realpath(sys_get_temp_dir()) . '/qmx-project-scoped-gate-' . bin2hex(random_bytes(6));
        mkdir($tempDir . '/src', 0777, true);
        $this->tempDir = $tempDir;

        // One layer covering `Demo\A` only: `Demo\B` is then unassigned while
        // every declared layer is reached, so the only finding about the
        // project is the one under test — no `architecture.unreachable-layer`,
        // which is a configuration error and would gate on its own.
        file_put_contents($tempDir . '/qmx.yaml', <<<'YAML'
            architecture:
              coverage: ignore
              layers:
                - name: covered
                  patterns: ['Demo\A']
              allow: {}
            rules: {}

            YAML);

        $this->writeClass('A', '        return 1;');
        $this->writeClass('B', <<<'PHP_BODY'
                    if ($value > 1) {
                        return 1;
                    }

                    if ($value > 2) {
                        return 2;
                    }

                    return 0;
            PHP_BODY);

        $this->initRepository();
        chdir($tempDir);
    }

    protected function tearDown(): void
    {
        chdir($this->originalCwd);
        self::removeDirectory($this->tempDir);
    }

    /**
     * The gate the user asked for fires, and the finding is printed rather
     * than only counted — a red build with no stated cause is the other half
     * of the same defect.
     */
    #[Test]
    public function itFailsAndReportsThroughAReportNarrowedToAnEmptyGitScope(): void
    {
        $tester = $this->runCheck(['--report' => 'git:staged']);

        self::assertSame(self::EXIT_ERROR, $tester->getStatusCode());
        self::assertStringContainsString(self::PROJECT_SCOPED_CHANNEL, $tester->getDisplay());
    }

    /**
     * The gate answers to its own switch, not its neighbour's. The shared
     * layer walk reads both producers' gates, and under `coverage: ignore`
     * only this one decides whether the classes outside every layer are
     * collected at all. Both gates reach the walk as the generic options
     * contract, so wiring each into the other's slot type-checks and silences
     * this channel exactly here.
     */
    #[Test]
    public function itFailsAndReportsWithTheLayerViolationRuleSwitchedOff(): void
    {
        $tester = $this->runCheck(['--rule-opt' => [
            'architecture.unassigned-class:mode=error',
            'architecture.layer-violation:enabled=false',
        ]]);

        self::assertSame(self::EXIT_ERROR, $tester->getStatusCode());
        self::assertStringContainsString('Unassigned declarations: Demo\\B', $tester->getDisplay());
    }

    /**
     * The counterweight: the same run must still narrow what narrowing is
     * for. Without it the test above would pass just as well against a git
     * scope that filtered nothing at all.
     */
    #[Test]
    public function itStillDropsAFileScopedFindingFromTheSameRun(): void
    {
        $unscoped = $this->runCheck([]);
        self::assertStringContainsString(self::FILE_SCOPED_CHANNEL, $unscoped->getDisplay());

        $scoped = $this->runCheck(['--report' => 'git:staged']);
        self::assertStringNotContainsString(self::FILE_SCOPED_CHANNEL, $scoped->getDisplay());
    }

    #[Test]
    public function itKeepsTheUnusedDirectionInAnEmptyGitReport(): void
    {
        file_put_contents('composer.json', '{"autoload":{"psr-4":{"Demo\\\\":"src/"}}}');
        file_put_contents('qmx.yaml', <<<'YAML'
            architecture:
              layers:
                - {name: client, patterns: ['Demo\A']}
                - {name: api, patterns: ['Demo\B']}
              allow: {client: [api]}
              required_roots: {src: [client, api]}
              require_use:
                directions: [{from: client, to: api, roots: [src]}]
            YAML);
        $options = [
            'paths' => [], '--only-rule' => ['architecture.direction-use'], '--format' => 'json',
            '--rule-opt' => [], '--fail-on' => 'none',
        ];
        $keys = [];
        foreach ([[], ['--report' => 'git:staged', '--report-strict' => true]] as $report) {
            $tester = $this->runCheck($options + $report);
            self::assertSame(self::EXIT_ERROR, $tester->getStatusCode(), $tester->getDisplay() . $tester->getErrorOutput());
            $result = json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
            self::assertSame(['architecture.direction-use'], array_column($result['violations'], 'channel'));
            $keys[] = $result['violations'][0]['occurrence'];
        }
        self::assertNotEmpty($keys[0]);
        self::assertSame($keys[0], $keys[1]);
    }

    #[Test]
    public function itJudgesWorkingCopyPlacementAcrossPartialStagingAndHistoricalReports(): void
    {
        file_put_contents('qmx.yaml', <<<'YAML'
            paths: [src]
            architecture:
              layers:
                - {name: covered, patterns: ['Demo\A']}
                - {name: other, patterns: ['Demo\B']}
              required_roots: {src: [covered]}
            YAML);
        foreach ([
            ['add', 'src'],
            ['commit', '-m', 'Initial classes'],
        ] as $arguments) {
            (new Process(['git', ...$arguments], $this->tempDir))->mustRun();
        }
        $this->writeClass('A', '        return 2;');
        (new Process(['git', 'commit', '-am', 'Change A'], $this->tempDir))->mustRun();
        $this->writeClass('B', '        return 3;');
        (new Process(['git', 'add', 'src/B.php'], $this->tempDir))->mustRun();
        $this->writeClass('B', '        return 4;');

        $keys = [];
        foreach ([[], ['--report' => 'git:staged'], ['--report' => 'git:HEAD~1..HEAD', '--report-strict' => true]] as $options) {
            $tester = $this->runCheck($options + ['--only-rule' => ['architecture.required-root'], '--format' => 'json', '--rule-opt' => [], '--fail-on' => 'none']);
            self::assertSame(self::EXIT_ERROR, $tester->getStatusCode(), $tester->getDisplay() . $tester->getErrorOutput());
            $result = json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
            self::assertSame(['architecture.required-root'], array_column($result['violations'], 'channel'));
            self::assertStringContainsString('src/B.php', $result['violations'][0]['message']);
            $keys[] = $result['violations'][0]['occurrence'];
        }
        self::assertNotEmpty($keys[0]);
        self::assertSame([$keys[0], $keys[0], $keys[0]], $keys);
        $movement = $this->runCheck(['--report' => 'git:staged', '--format' => 'json', '--rule-opt' => [], '--fail-on' => 'none']);
        self::assertSame(4, $movement->getStatusCode());
        $report = json_decode($movement->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(1, $report['policy']['evaluated']);
        self::assertSame($keys[0], $report['violations'][0]['occurrence']);
    }

    private function writeClass(string $name, string $body): void
    {
        file_put_contents($this->tempDir . '/src/' . $name . '.php', <<<PHP_SOURCE
            <?php

            declare(strict_types=1);

            namespace Demo;

            final class {$name}
            {
                public function value(int \$value): int
                {
            {$body}
                }
            }

            PHP_SOURCE);
    }

    private function initRepository(): void
    {
        $commands = ['git init', 'git config user.email "test@example.com"', 'git config user.name "Test User"'];
        foreach ($commands as $command) {
            $process = Process::fromShellCommandline($command, $this->tempDir);
            $process->run();

            if (!$process->isSuccessful()) {
                throw new RuntimeException(\sprintf('Command failed: %s', $process->getErrorOutput()));
            }
        }
    }

    /**
     * @param array<string, mixed> $options
     */
    private function runCheck(array $options): CommandTester
    {
        $container = (new ContainerFactory())->create();
        /** @var CheckCommand $command */
        $command = $container->get(CheckCommand::class);
        /** @var RefusalPresenter $refusalPresenter */
        $refusalPresenter = $container->get(RefusalPresenter::class);
        $application = new Application(new ErrorStream(), $refusalPresenter, static fn() => new \Qualimetrix\Infrastructure\Composer\ComposerManifestReader());
        $application->addCommand($command);

        $tester = new CommandTester($command);
        $tester->execute([
            'paths' => [$this->tempDir . '/src'],
            '--config' => $this->tempDir . '/qmx.yaml',
            '--workers' => '0',
            '--no-cache' => true,
            '--detail' => true,
            '--rule-opt' => [
                'architecture.unassigned-class:mode=error',
                'complexity.ccn:threshold=1',
            ],
            ...$options,
        ], ['capture_stderr_separately' => true]);

        return $tester;
    }

    private static function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $entries = scandir($dir);
        if ($entries === false) {
            return;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $dir . '/' . $entry;
            is_dir($path) ? self::removeDirectory($path) : unlink($path);
        }

        rmdir($dir);
    }
}
