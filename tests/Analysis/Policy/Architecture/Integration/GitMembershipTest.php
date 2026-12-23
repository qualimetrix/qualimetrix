<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Architecture\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Policy\Architecture\LayerViolation\LayerViolationRule;
use Qualimetrix\Infrastructure\Console\Baseline\Generation\BaselineGenerateCommand;
use Qualimetrix\Infrastructure\Console\Check\CheckCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\Export\SnapshotExportCommand;
use Qualimetrix\Subprocess\ChildProcess;
use Qualimetrix\Tests\Analysis\Policy\Architecture\Support\ControlCaseRun;

require_once \dirname(__DIR__, 5) . '/scripts/subprocess/ChildProcess.php';

#[CoversClass(LayerViolationRule::class)]
#[CoversClass(BaselineGenerateCommand::class)]
#[CoversClass(CheckCommand::class)]
#[CoversClass(SnapshotExportCommand::class)]
final class GitMembershipTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../Fixtures/ControlCases/';
    private const string CHANNEL = 'architecture.layer-violation';
    private const string TARGET = 'class:App\Orders\SurchargeRule';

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
        self::assertSame(4, $mismatch->exitCode, $mismatch->stderr);
        self::assertSame('unavailable', $mismatch->comparison['status'] ?? null);
        self::assertSame(['current-version-mismatch' => 1], $mismatch->comparison['reasons']);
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
        self::assertNull($different->comparison);
        self::assertSame($matching->findings, $different->findings);
        self::assertSame([], array_column($different->diagnostics, 'changed'));
        self::assertStringContainsString('Changed lines could not be verified', $different->stderr);
    }

    #[Test]
    public function itReportsC6cMovementAlongsideBothBaselineConsequences(): void
    {
        $repo = self::base('C6c');
        $run = new ControlCaseRun(report: 'git:staged', path: '.');
        $baseline = $run->capture($repo, 'qmx.yaml');
        self::stageRename($repo, 'C6c', 'ShippingTariff.php');

        $result = $run->run($repo, 'qmx.yaml', $baseline);
        self::assertSame(0, $result->exitCode, $result->stderr);
        self::assertSame('complete', $result->comparison['status'] ?? null);
        self::assertEqualsCanonicalizing([
            [self::CHANNEL, 'default', 'App\Shipping\TariffPolicy', self::TARGET, 'property_type', 11],
            ['architecture.membership-change', 'default', 'App\Shipping\TariffPolicy', null, null, 9],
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
        self::assertStagedReport($repo, [
            ['architecture.membership-change', 'default', 'App\Orders\TariffPolicy', null, null, 7],
        ]);
    }

    #[Test]
    public function itRetainsIndirectMovesWithoutWideningGitScope(): void
    {
        $repo = self::base('C7b');
        file_put_contents($repo . '/qmx.yaml', <<<'YAML'
            paths: [src]
            architecture:
              layers:
                - name: special
                  extends: ['App\Root']
                - name: other
                  patterns: ['App']
            YAML);
        file_put_contents($repo . '/src/Parent.php', '<?php namespace App; class Root {} class ParentType {}');
        file_put_contents($repo . '/src/Child.php', '<?php namespace App; class Child extends ParentType { function debug() { var_dump(1); } }');
        self::git($repo, 'add', 'src', 'qmx.yaml');
        self::git($repo, '-c', 'user.name=Test', '-c', 'user.email=test@example.com', 'commit', '--no-gpg-sign', '-qm', 'Initial hierarchy');
        file_put_contents($repo . '/src/Parent.php', '<?php namespace App; class Root {} class ParentType extends Root {}');
        self::git($repo, 'add', 'src/Parent.php');
        $rules = ['architecture.membership-change', 'code-smell.debug-code'];
        $ordinary = (new ControlCaseRun(rules: $rules))->run($repo, 'qmx.yaml');
        self::assertNull($ordinary->comparison);
        self::assertContains('code-smell.debug-code', array_column($ordinary->diagnostics, 'channel'));
        foreach ([false, true] as $strict) {
            $run = new ControlCaseRun(report: 'git:staged', rules: $rules, strict: $strict);
            $report = $run->run($repo, 'qmx.yaml');
            self::assertSame(0, $report->exitCode, $report->stderr);
            self::assertSame('complete', $report->comparison['status'] ?? null);
            self::assertEqualsCanonicalizing(['App\Child', 'App\ParentType'], array_column($report->diagnostics, 'symbol'));
            self::assertSame([], array_column($report->diagnostics, 'changed'));
            $rows = array_column($report->diagnostics, null, 'symbol');
            self::assertStringContainsString('indirect change', $rows['App\Child']['message']);
        }
    }

    #[Test]
    public function itReportsHistoricalSyntaxFailuresOnlyThroughTheComparison(): void
    {
        $repo = self::base('C7b');
        $file = $repo . '/src/Fixed.php';
        $broken = '<?php namespace App\Orders; class Fixed {';
        file_put_contents($file, $broken);
        self::git($repo, 'add', 'src/Fixed.php');
        self::git($repo, '-c', 'user.name=Test', '-c', 'user.email=test@example.com', 'commit', '--no-gpg-sign', '-qm', 'Broken base');
        file_put_contents($file, $broken . '}');
        self::git($repo, 'add', 'src/Fixed.php');

        foreach (['previous-traversal-failed', 'incomplete-head'] as $reason) {
            $historical = $reason === 'previous-traversal-failed';
            if (!$historical) {
                file_put_contents($file, $broken);
            }
            $log = $repo . '/' . $reason . '.log';
            $result = ChildProcess::run([
                \PHP_BINARY, \dirname(__DIR__, 5) . '/bin/qmx', 'check', 'src',
                '--only-rule=architecture.membership-change', '--format=json', '--no-cache',
                '--workers=0', '--report=git:staged', '--log-level=debug', '--log-file=' . $log,
            ], $repo);
            self::assertSame(4, $result['exitCode'], $result['stderr']);
            $report = json_decode($result['stdout'], true, flags: \JSON_THROW_ON_ERROR);
            self::assertSame($historical, $report['coverage']['complete']);
            self::assertSame([$reason => 1], $report['movementComparison']['reasons']);
            self::assertSame(['src/Fixed.php'], $report['movementComparison']['samples']);
            $contents = file_get_contents($log);
            self::assertIsString($contents);
            foreach ([$result['stderr'], $contents] as $output) {
                self::assertSame(!$historical, str_contains($output, 'Parse error'), $output);
            }
        }
    }

    #[Test]
    public function itRefusesAHeadLookupThroughAnUnchangedGeneratedParent(): void
    {
        $repo = self::base('C7b');
        file_put_contents($repo . '/composer.json', json_encode(['autoload' => ['psr-4' => ['App\\' => 'src/']]], \JSON_THROW_ON_ERROR));
        self::assertTrue(mkdir($repo . '/vendor/composer', 0o700, true));
        file_put_contents($repo . '/vendor/composer/installed.json', '{"packages":[]}');
        file_put_contents($repo . '/qmx.yaml', <<<'YAML'
            paths: [src]
            architecture:
              coverage: ignore
              layers:
                - name: special
                  implements: ['App\Marker']
                - name: other
                  patterns: ['App\**']
            YAML);
        file_put_contents($repo . '/src/Marker.php', '<?php namespace App; interface Marker {}');
        file_put_contents($repo . '/src/GeneratedParent.php', "<?php\n// @generated\nnamespace App; class GeneratedParent implements Marker {}");
        file_put_contents($repo . '/src/Child.php', '<?php namespace App; class Child {}');
        self::git($repo, 'add', 'src');
        self::git($repo, '-c', 'user.name=Test', '-c', 'user.email=test@example.com', 'commit', '--no-gpg-sign', '-qm', 'Parent');
        file_put_contents($repo . '/src/Child.php', '<?php namespace App; class Child extends GeneratedParent {}');
        self::git($repo, 'add', 'src/Child.php');

        $run = new ControlCaseRun(report: 'git:staged', rules: ['architecture.membership-change']);
        $result = $run->run($repo, 'qmx.yaml');
        self::assertSame(4, $result->exitCode, $result->stderr);
        self::assertSame(['install-conflict' => 1], $result->comparison['reasons'] ?? null);
        self::assertSame([], $result->findings);
    }

    #[Test]
    public function itDistinguishesAnEmptyComparisonFromAnUnverifiableStagedRoster(): void
    {
        $repo = self::base('C7b');
        $run = new ControlCaseRun(report: 'git:staged', rules: ['architecture.membership-change']);
        $empty = $run->run($repo, 'qmx.yaml');
        self::assertSame('complete', $empty->comparison['status'] ?? null);
        self::assertSame([], $empty->findings);
        foreach (range(1, 7) as $index) {
            $path = "src/Changed$index.php";
            file_put_contents($repo . '/' . $path, "<?php namespace App\\Orders; class Added$index {}");
            self::git($repo, 'add', $path);
            file_put_contents($repo . '/' . $path, "\n", \FILE_APPEND);
        }
        $unavailable = $run->run($repo, 'qmx.yaml');
        self::assertSame(4, $unavailable->exitCode, $unavailable->stderr);
        self::assertSame('unavailable', $unavailable->comparison['status'] ?? null);
        self::assertSame(['current-version-mismatch' => 7], $unavailable->comparison['reasons']);
        self::assertCount(5, $unavailable->comparison['samples']);
        self::assertSame([], $unavailable->findings);
    }

    #[Test]
    public function itReportsTheNewC7bPolicyOnlyWhenRequested(): void
    {
        $repo = self::base('C7b');
        self::assertTrue(copy(self::ROOT . 'C7b/src/OrdersTariff.php', $repo . '/src/OrdersTariff.php'));
        self::git($repo, 'add', 'src/OrdersTariff.php');
        self::assertSame("A\tsrc/OrdersTariff.php\n", self::git($repo, 'diff', '--cached', '--name-status'));
        self::assertStagedReport($repo, []);
        file_put_contents($repo . '/qmx.yaml', "\nrules:\n  architecture.new-declaration: { report-new: true }\n", \FILE_APPEND);
        $result = (new ControlCaseRun(report: 'git:staged', rules: ['architecture.new-declaration']))->run($repo, 'qmx.yaml');
        self::assertSame(0, $result->exitCode, $result->stderr);
        self::assertSame('complete', $result->comparison['status'] ?? null);
        self::assertSame(['architecture.new-declaration'], array_column($result->diagnostics, 'channel'));
        self::assertSame(['declaration:class:App\Orders\TariffPolicy@src/OrdersTariff.php'], array_column($result->diagnostics, 'subject'));
        self::assertSame([true], array_column($result->diagnostics, 'changed'));
    }

    /** @param list<array{string, ?string, string, ?string, ?string, ?int}> $expected */
    private static function assertStagedReport(string $repo, array $expected): void
    {
        $run = new ControlCaseRun(report: 'git:staged');
        $graph = $run->graph($repo, 'qmx.yaml');
        $targets = array_column($graph['edges'], 'target', 'source');
        ksort($targets);
        self::assertSame([
            'App\Orders\Checkout' => 'App\Billing\Amount',
            'App\Orders\TariffPolicy' => 'App\Orders\SurchargeRule',
        ], $targets);
        $result = $run->run($repo, 'qmx.yaml');
        self::assertSame(0, $result->exitCode, $result->stderr);
        self::assertSame('complete', $result->comparison['status'] ?? null);
        self::assertSame($expected, $result->findings);
        self::assertSame(
            $expected === [] ? [] : ['declaration:class:App\Orders\TariffPolicy@src/OrdersTariff.php'],
            array_column($result->diagnostics, 'subject'),
        );
        self::assertSame([], array_column($result->diagnostics, 'changed'));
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
