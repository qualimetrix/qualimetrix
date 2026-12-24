<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Architecture\Support;

use PHPUnit\Framework\Assert;
use Qualimetrix\Analysis\ProjectManifest\Contract\ManifestSnapshotControlInterface;
use Qualimetrix\Infrastructure\Console\Baseline\Generation\BaselineGenerateCommand;
use Qualimetrix\Infrastructure\Console\Check\CheckCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\Export\SnapshotExportCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\Views\SnapshotAssignmentCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\Views\SnapshotExplainCommand;
use Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final readonly class ControlCaseRun
{
    /** @param non-empty-list<string> $rules */
    public function __construct(
        private ?string $report = null,
        private string $path = 'src',
        private array $rules = ['architecture.*'],
        private int $workers = 0,
        private bool $strict = false,
        private ?string $failOn = null,
    ) {}

    /** The case is a project directory; the config path is relative to that directory. */
    public function run(string $case, string $config, ?string $baseline = null): ControlCaseOutcome
    {
        $tester = $this->check($case, $config, $baseline, 'json');
        $payload = self::json($tester);
        Assert::assertTrue($payload['coverage']['complete']);
        Assert::assertFalse($payload['violationsMeta']['truncated']);
        $rows = $payload['violations'] ?? null;
        Assert::assertIsList($rows);
        $findings = $diagnostics = $stale = [];
        foreach ($rows as $row) {
            Assert::assertIsArray($row);
            Assert::assertArrayHasKey('view', $row);
            if ($row['channel'] === 'baseline.unused-entry' && str_contains($row['message'], ' is stale:')) {
                Assert::assertNull($row['view']);
                $stale[] = $row['message'];
                continue;
            }
            $diagnostics[] = $row;
            $findings[] = [
                $row['channel'],
                $row['view'],
                $row['symbol'],
                $row['edge']['target'] ?? null,
                $row['edge']['type'] ?? null,
                $row['line'],
            ];
        }

        return new ControlCaseOutcome($tester->getStatusCode(), $findings, $diagnostics, $stale, $tester->getErrorOutput(), $payload['movementComparison'] ?? null);
    }

    public function capture(string $case, string $config): string
    {
        $path = \constant('QMX_TEST_PROCESS_ROOT') . '/control-' . bin2hex(random_bytes(12)) . '.json';
        $tester = $this->execute($case, BaselineGenerateCommand::class, [
            'baseline' => $path,
            'paths' => [$this->path],
            '--config' => $config,
            '--only-rule' => $this->rules,
        ]);
        Assert::assertSame(0, $tester->getStatusCode(), $tester->getDisplay() . $tester->getErrorOutput());
        Assert::assertFileExists($path);

        return $path;
    }

    public function text(string $case, string $config, ?string $baseline = null): string
    {
        return $this->check($case, $config, $baseline, 'text')->getDisplay();
    }

    /** @return array<string, mixed> */
    public function graph(string $case, string $config): array
    {
        $tester = $this->execute($case, SnapshotExportCommand::class, [
            '--path' => [$this->path],
            '--config' => $config,
            '--format' => 'json',
        ]);
        Assert::assertSame(0, $tester->getStatusCode(), $tester->getDisplay() . $tester->getErrorOutput());

        return self::json($tester);
    }

    public function assigned(string $case, string $config, string $fqn, string $view = 'default'): ?string
    {
        $explanation = $this->explain($case, $config, $fqn, $view);
        $assigned = $explanation['assignment']['assigned'];

        return $assigned === null ? null : $assigned['layer'];
    }

    /** @return array<string,mixed> */
    public function explain(string $case, string $config, string $fqn, string $view = 'default'): array
    {
        $input = [
            'class' => $fqn,
            '--view' => $view,
            '--cache-dir' => \constant('QMX_TEST_PROCESS_ROOT') . '/control-view-' . bin2hex(random_bytes(12)),
            '--format' => 'json',
        ];
        $tester = $this->execute($case, SnapshotAssignmentCommand::class, $input + [
            '--config' => $config,
            '--workers' => (string) $this->workers,
        ]);
        Assert::assertSame(0, $tester->getStatusCode(), $tester->getDisplay() . $tester->getErrorOutput());
        $payload = self::json($tester);
        Assert::assertTrue($payload['complete']);
        Assert::assertTrue($payload['hasViews']);
        Assert::assertSame(0, $payload['assignments']['omitted']);
        $views = $payload['assignments']['items'];
        Assert::assertIsList($views);
        Assert::assertCount(1, $views);
        Assert::assertSame($fqn, $views[0]['fqn']);
        Assert::assertSame($view, $views[0]['view']);
        Assert::assertArrayHasKey('assigned', $views[0]);

        $fixed = $this->execute($case, SnapshotExplainCommand::class, $input + ['--snapshot' => $payload['id']]);
        Assert::assertSame(0, $fixed->getStatusCode(), $fixed->getDisplay() . $fixed->getErrorOutput());
        $answer = self::json($fixed);
        Assert::assertSame($payload['id'], $answer['id']);
        Assert::assertSame('fixed snapshot', $answer['status']);
        Assert::assertSame($views[0], $answer['assignment']);
        Assert::assertSame(0, $answer['layers']['omitted']);

        return $answer;
    }

    private function check(string $case, string $config, ?string $baseline, string $format): CommandTester
    {
        $input = [
            'paths' => [$this->path],
            '--config' => $config,
            '--workers' => (string) $this->workers,
            '--no-cache' => true,
            '--format' => $format,
            '--only-rule' => [...$this->rules, 'baseline.unused-entry'],
        ];
        if ($this->failOn !== null) {
            $input['--fail-on'] = $this->failOn;
        }
        if ($format === 'json') {
            $input['--format-opt'] = ['limit=0'];
        }
        if ($baseline !== null) {
            $input['--baseline'] = $baseline;
        }
        if ($this->report !== null) {
            $input['--report'] = $this->report;
            $input['--report-strict'] = $this->strict;
        }

        return $this->execute($case, CheckCommand::class, $input);
    }

    /** @return array<string, mixed> */
    private static function json(CommandTester $tester): array
    {
        $payload = json_decode($tester->getDisplay(), true);
        Assert::assertIsArray($payload, $tester->getDisplay() . $tester->getErrorOutput());

        return $payload;
    }

    /**
     * @param class-string<Command> $class
     * @param array<string, mixed> $input
     */
    private function execute(string $case, string $class, array $input): CommandTester
    {
        $cwd = getcwd();
        Assert::assertIsString($cwd);
        Assert::assertTrue(chdir($case));
        try {
            $container = (new ContainerFactory())->create();
            $manifest = $container->get(ManifestSnapshotControlInterface::class);
            Assert::assertInstanceOf(ManifestSnapshotControlInterface::class, $manifest);
            $manifest->beginInvocation();
            $command = $container->get($class);
            Assert::assertInstanceOf(Command::class, $command);
            $tester = new CommandTester($command);
            $tester->execute($input, ['capture_stderr_separately' => true]);
            $allowed = $class === CheckCommand::class && $this->report !== null ? [0, 1, 2, 4] : [0, 1, 2];
            Assert::assertContains($tester->getStatusCode(), $allowed, $tester->getDisplay() . $tester->getErrorOutput());

            return $tester;
        } finally {
            chdir($cwd);
        }
    }
}
