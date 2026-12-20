<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Architecture\Integration;

use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Policy\Architecture\LayerViolation\LayerViolationRule;
use Qualimetrix\Infrastructure\Console\Baseline\Generation\BaselineGenerateCommand;
use Qualimetrix\Infrastructure\Console\Check\CheckCommand;
use Qualimetrix\Infrastructure\Console\GraphExport\GraphExportCommand;
use Qualimetrix\Subprocess\ChildProcess;
use Qualimetrix\Tests\Analysis\Policy\Architecture\Support\ControlCaseRun;

require_once \dirname(__DIR__, 5) . '/scripts/subprocess/ChildProcess.php';

#[CoversClass(LayerViolationRule::class)]
#[CoversClass(BaselineGenerateCommand::class)]
#[CoversClass(CheckCommand::class)]
#[CoversClass(GraphExportCommand::class)]
final class GitMembershipTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../Fixtures/ControlCases/';
    private const string CHANNEL = 'architecture.layer-violation';
    private const string TARGET = 'class:App\Orders\SurchargeRule';

    /** @var array<string, string> */
    private array $inheritedGit = [];

    /** @var array<string, mixed> */
    private array $inheritedEnv = [];

    #[Override]
    protected function setUp(): void
    {
        // Hooks can export absolute repository and index paths. Keep the
        // bootstrap's maintenance settings for both Git and the CLI.
        foreach ([
            'GIT_DIR', 'GIT_COMMON_DIR', 'GIT_WORK_TREE', 'GIT_INDEX_FILE',
            'GIT_OBJECT_DIRECTORY', 'GIT_ALTERNATE_OBJECT_DIRECTORIES',
            'GIT_NAMESPACE', 'GIT_QUARANTINE_PATH',
        ] as $name) {
            if (\array_key_exists($name, $_ENV)) {
                $this->inheritedEnv[$name] = $_ENV[$name];
                unset($_ENV[$name]);
            }
            $value = getenv($name);
            if ($value !== false) {
                $this->inheritedGit[$name] = $value;
                self::assertTrue(putenv($name));
            }
        }
    }

    #[Override]
    protected function tearDown(): void
    {
        $_ENV = $this->inheritedEnv + $_ENV;
        foreach ($this->inheritedGit as $name => $value) {
            putenv($name . '=' . $value);
        }
    }

    #[Test]
    public function itMarksOnlyTheAddedC6bSiteIndependentlyOfBaselinePromotion(): void
    {
        $repo = self::base('C6bOld');
        $run = new ControlCaseRun(report: 'git:staged', path: '.');
        $baseline = $run->capture($repo, 'qmx.yaml');
        $file = $repo . '/src/Edges.php';
        self::assertTrue(copy(self::ROOT . 'C6b/src/Edges.php', $file));
        self::git($repo, 'add', 'src/Edges.php');

        $strict = (new ControlCaseRun(report: 'git:staged', path: '.', failOn: 'warning'))->run($repo, 'qmx.yaml');
        self::assertSame(1, $strict->exitCode, $strict->stderr);
        self::assertSame(['warning', 'warning'], array_column($strict->diagnostics, 'severity'));
        $warnings = array_column($strict->diagnostics, null, 'line');
        self::assertArrayNotHasKey('changed', $warnings[9]);
        self::assertTrue($warnings[10]['changed']);

        foreach ([null, $baseline] as $input) {
            $result = $run->run($repo, 'qmx.yaml', $input);
            self::assertSame($input === null ? 0 : 2, $result->exitCode, $result->stderr);
            $sites = array_column($result->diagnostics, null, 'line');
            self::assertCount(2, $sites);
            self::assertArrayNotHasKey('changed', $sites[9]);
            self::assertTrue($sites[10]['changed']);
            self::assertSame(1, substr_count($run->text($repo, 'qmx.yaml', $input), '[new]'));
        }

        file_put_contents($file, "\n// unstaged\n", \FILE_APPEND);
        $mismatch = $run->run($repo, 'qmx.yaml', $baseline);
        self::assertSame(2, $mismatch->exitCode);
        self::assertCount(2, $mismatch->diagnostics);
        self::assertSame([], array_column($mismatch->diagnostics, 'changed'));
        self::assertStringContainsString('Changed lines could not be verified', $mismatch->stderr);
        $working = (new ControlCaseRun(report: 'git:HEAD', path: '.'))->run($repo, 'qmx.yaml', $baseline);
        self::assertSame([true], array_column($working->diagnostics, 'changed'));
    }

    #[Test]
    public function itMarksHistoricalLinesOnlyWhileTheAnalyzedBytesMatchTheRightCommit(): void
    {
        $repo = self::base('C6bOld');
        $file = $repo . '/src/Edges.php';
        self::assertTrue(copy(self::ROOT . 'C6b/src/Edges.php', $file));
        self::git($repo, 'add', 'src/Edges.php');
        self::git($repo, '-c', 'user.name=Test', '-c', 'user.email=test@example.com', 'commit', '--no-gpg-sign', '-qm', 'Extra site');
        $range = new ControlCaseRun(report: 'git:HEAD~1..HEAD', rules: [self::CHANNEL]);
        $matching = $range->run($repo, 'qmx.yaml');
        self::assertSame([10], array_column(array_filter($matching->diagnostics, static fn(array $row): bool => $row['changed'] ?? false), 'line'));

        file_put_contents($file, "\n// unrelated working change\n", \FILE_APPEND);
        $different = $range->run($repo, 'qmx.yaml');
        self::assertSame($matching->findings, $different->findings);
        self::assertSame([], array_column($different->diagnostics, 'changed'));
        self::assertStringContainsString('Changed lines could not be verified', $different->stderr);
    }

    #[Test]
    public function itReportsC6cAsStaleAndNewWithoutAMoveEvent(): void
    {
        $repo = self::base('C6c');
        $run = new ControlCaseRun(report: 'git:staged', path: '.');
        $baseline = $run->capture($repo, 'qmx.yaml');
        self::stageRename($repo, 'C6c', 'ShippingTariff.php');

        $result = $run->run($repo, 'qmx.yaml', $baseline);
        self::assertSame(0, $result->exitCode, $result->stderr);
        self::assertSame([
            [self::CHANNEL, 'default', 'App\Shipping\TariffPolicy', self::TARGET, 'property_type', 11],
        ], $result->findings);
        self::assertCount(1, $result->staleEntries);
        self::assertStringContainsString('App\Billing\TariffPolicy', $result->staleEntries[0]);
        self::assertStringContainsString(self::TARGET . ' (property_type)', $result->staleEntries[0]);
    }

    #[Test]
    public function itLosesTheC7aViolationWhenThePolicyMovesIntoOrders(): void
    {
        $repo = self::base('C7a');
        $before = (new ControlCaseRun())->run($repo, 'qmx.yaml');
        self::assertSame([
            [self::CHANNEL, 'default', 'App\Billing\TariffPolicy', self::TARGET, 'property_type', 11],
        ], $before->findings);

        self::stageRename($repo, 'C7a', 'OrdersTariff.php');
        self::assertCleanStagedReport($repo);
    }

    #[Test]
    public function itReportsNothingForTheNewC7bPolicyInOrders(): void
    {
        $repo = self::base('C7b');
        self::assertTrue(copy(self::ROOT . 'C7b/src/OrdersTariff.php', $repo . '/src/OrdersTariff.php'));
        self::git($repo, 'add', 'src/OrdersTariff.php');
        self::assertSame("A\tsrc/OrdersTariff.php\n", self::git($repo, 'diff', '--cached', '--name-status'));
        self::assertCleanStagedReport($repo);
    }

    private static function assertCleanStagedReport(string $repo): void
    {
        $run = new ControlCaseRun(report: 'git:staged');
        $graph = $run->graph($repo, 'qmx.yaml');
        self::assertSame([
            'App\Orders\Checkout' => 'App\Billing\Amount',
            'App\Orders\TariffPolicy' => 'App\Orders\SurchargeRule',
        ], array_column($graph['edges'], 'to', 'from'));
        $result = $run->run($repo, 'qmx.yaml');
        self::assertSame(0, $result->exitCode, $result->stderr);
        self::assertSame([], $result->findings);
        self::assertSame([], $result->staleEntries);
    }

    private static function base(string $case): string
    {
        $repo = \constant('QMX_TEST_PROCESS_ROOT') . '/membership-' . bin2hex(random_bytes(12));
        self::assertTrue(mkdir($repo . '/src', 0o700, true));
        $fixture = self::ROOT . $case;
        self::assertTrue(copy($fixture . '/qmx.yaml', $repo . '/qmx.yaml'));
        $source = $case === 'C6bOld' ? 'Edges.php' : 'Subjects.php';
        self::assertTrue(copy($fixture . '/src/' . $source, $repo . '/src/' . $source));
        if ($case === 'C6c' || $case === 'C7a') {
            self::assertTrue(copy($fixture . '/before/BillingTariff.php', $repo . '/src/BillingTariff.php'));
        }
        self::git($repo, 'init', '-q', '--template=');
        self::assertSame(realpath($repo), trim(self::git($repo, 'rev-parse', '--show-toplevel')));
        self::assertSame('.git/index', trim(self::git($repo, 'rev-parse', '--git-path', 'index')));
        self::git($repo, 'add', 'src', 'qmx.yaml');
        self::git($repo, '-c', 'user.name=Test', '-c', 'user.email=test@example.com', 'commit', '--no-gpg-sign', '-qm', 'Base');

        return $repo;
    }

    private static function stageRename(string $repo, string $case, string $file): void
    {
        self::assertTrue(unlink($repo . '/src/BillingTariff.php'));
        self::assertTrue(copy(self::ROOT . $case . '/src/' . $file, $repo . '/src/' . $file));
        self::git($repo, 'add', '-A', 'src');
        self::assertMatchesRegularExpression(
            '/^R\d{3}\tsrc\/BillingTariff\.php\tsrc\/' . preg_quote($file, '/') . '\n$/D',
            self::git($repo, 'diff', '--cached', '-M', '--name-status'),
        );
    }

    private static function git(string $repo, string ...$arguments): string
    {
        $result = ChildProcess::run(['git', '-c', 'core.hooksPath=/dev/null', ...array_values($arguments)], $repo);
        self::assertSame(0, $result['exitCode'], $result['stderr']);

        return $result['stdout'];
    }
}
