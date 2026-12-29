<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Console\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Policy\Architecture\EntryPoint\UnreachedDeclarationRule;
use Qualimetrix\Infrastructure\Console\Application\Application;
use Qualimetrix\Infrastructure\Console\Application\ConsoleDiagnostics;
use Qualimetrix\Infrastructure\Console\Exhaustion\OutOfMemoryHint;
use Qualimetrix\Infrastructure\Console\Exhaustion\ReachFailure;
use Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory;
use Qualimetrix\Subprocess\ChildProcess;
use Qualimetrix\Tests\Infrastructure\Console\Support\SplitStreamConsoleOutput;
use Symfony\Component\Console\Input\ArgvInput;

require_once \dirname(__DIR__, 4) . '/scripts/subprocess/ChildProcess.php';

#[CoversClass(UnreachedDeclarationRule::class)]
#[CoversClass(ReachFailure::class)]
final class ReachAnalysisTest extends TestCase
{
    private const string RULE = 'architecture.unreached-declaration';
    private const string ROOTS = "entry_points: [{patterns: ['App\\Controller']}, {extends: ['App\\Base']}]";
    private string $cwd;
    private Application $app;

    protected function setUp(): void
    {
        $this->cwd = (string) getcwd();
        $root = \constant('QMX_TEST_PROCESS_ROOT') . '/reach-analysis-' . bin2hex(random_bytes(12));
        self::assertTrue(mkdir($root . '/project/src', 0o700, true));
        self::assertTrue(mkdir($root . '/cache', 0o700));
        self::assertTrue(chdir($root . '/project'));
        file_put_contents('composer.json', '{"autoload":{"classmap":["src/"]}}');
        file_put_contents('src/Controller.php', '<?php namespace App; class Controller {}');
        file_put_contents('src/Dto.php', '<?php namespace App; class Dto {}');
        $this->configure();
        $this->app = Application::forProduct(
            static fn(ConsoleDiagnostics $diagnostics) => (new ContainerFactory())->create($diagnostics),
            OutOfMemoryHint::register(),
        );
    }

    protected function tearDown(): void
    {
        chdir($this->cwd);
    }

    #[Test]
    public function itChargesAnInvocationGapEvenWhenNoDeclarationCanBeReported(): void
    {
        $this->configure("entry_points: [{suffix: Missing}]\n  max_reach_output_bytes: 1");
        $failure = $this->json(4, 'check', '--no-snapshot');
        self::assertStringContainsString('architecture.max_reach_output_bytes', $failure['error']);

        $this->configure("entry_points: [{suffix: Missing}]\n  max_reach_output_bytes: 8192");
        $empty = $this->json(0, 'check', '--no-snapshot');
        self::assertSame([], $empty['violations']);
        self::assertSame(['reach-prepared' => 1], self::gaps($empty));
    }

    #[Test]
    public function itReportsPhysicalDeclarationsWithoutViewsAndWithholdsAbsenceAfterParseFailure(): void
    {
        file_put_contents('src/Duplicate.php', "<?php\nnamespace App;\nclass Dto {}");
        file_put_contents('src/Controller.php', '<?php namespace App; class Controller { public Bridge $next; }');
        $rows = $this->json(0, 'check', '--no-snapshot')['violations'];
        self::assertEqualsCanonicalizing([
            'declaration:class:App\Dto@src/Dto.php',
            'declaration:class:App\Dto@src/Duplicate.php',
        ], array_column($rows, 'subject'));
        self::assertEqualsCanonicalizing([1, 3], array_column($rows, 'line'));
        self::assertSame(['info', 'info'], array_column($rows, 'severity'));
        self::assertSame([self::RULE, self::RULE], array_column($rows, 'channel'));
        self::assertStringContainsString('reflection', $rows[0]['message']);

        file_put_contents('src/Bridge.php', '<?php namespace App; class Bridge { public Dto $dto;');
        $incomplete = $this->json(4, 'check', '--no-snapshot');
        self::assertFalse($incomplete['coverage']['complete']);
        self::assertSame([], $incomplete['violations']);
        self::assertSame(['reach-prepared' => 1], self::gaps($incomplete));
        file_put_contents('src/Bridge.php', '}', \FILE_APPEND);
        $complete = $this->json(0, 'check', '--no-snapshot');
        self::assertTrue($complete['coverage']['complete']);
        self::assertSame([], $complete['violations']);
        self::assertSame([], self::gaps($complete));
    }

    #[Test]
    public function itReportsASiblingButNotTheImplementationOfADemandedPort(): void
    {
        file_put_contents('src/Controller.php', '<?php namespace App; class Controller extends Page { public Port $port; }');
        file_put_contents('src/Page.php', '<?php namespace App; abstract class Page {}');
        file_put_contents('src/Port.php', '<?php namespace App; interface Port {}');
        file_put_contents('src/Dto.php', '<?php namespace App; class Dto implements Port {}');
        file_put_contents('src/Unrouted.php', '<?php namespace App; class Unrouted extends Page {}');
        self::assertSame(
            ['declaration:class:App\Unrouted@src/Unrouted.php'],
            array_column($this->json(0, 'check', '--no-snapshot')['violations'], 'subject'),
        );
    }

    #[Test]
    public function itProtectsTheBaselineUntilTheProvenRootReachesThePossibleChain(): void
    {
        $baseline = $this->capture();
        file_put_contents('src/Possible.php', '<?php namespace App; class Possible extends Unknown { public Dto $dto; }');
        file_put_contents('src/Isolate.php', '<?php namespace App; class Isolate {}');
        $mixed = $this->json(0, 'check', '--baseline=baseline.json');
        self::assertSame(['App\Isolate'], array_column($mixed['violations'], 'symbol'));
        self::assertSame(['reach-certain' => 2], self::gaps($mixed));
        $this->invoke(4, 'baseline:generate', 'baseline.json', '--force');
        self::assertSame($baseline, file_get_contents('baseline.json'));
        file_put_contents('src/Dto.php', <<<'PHP'
            <?php namespace App;
            /** @qmx-ignore architecture.unreached-declaration Possible root. */
            class Dto {}
            PHP);
        self::assertSame(['unmeasured'], array_column($this->json(0, 'directives')['directives'], 'effect'));

        file_put_contents('src/Controller.php', '<?php namespace App; class Controller { public Possible $next; }');
        self::assertSame(['inert'], array_column($this->json(2, 'directives')['directives'], 'effect'));
        file_put_contents('src/Dto.php', '<?php namespace App; class Dto {}');
        $covered = $this->json(0, 'check', '--no-snapshot');
        self::assertSame(['App\Isolate'], array_column($covered['violations'], 'symbol'));
        self::assertSame([], self::gaps($covered));
        $this->invoke(0, 'baseline:generate', 'baseline.json', '--force');
        self::assertStringContainsString('Isolate', (string) file_get_contents('baseline.json'));
    }

    #[Test]
    public function itRefusesForbiddenReachExhaustionBeforeWritingABaseline(): void
    {
        $this->configureBridge();
        file_put_contents('qmx.yaml', "\n  max_reach_work: 1\n", \FILE_APPEND);
        foreach ([['check', '--no-snapshot'], ['directives']] as $args) {
            $error = $this->json(4, ...$args);
            self::assertStringContainsString('architecture.max_reach_work', $error['error']);
        }
        $this->invoke(4, 'baseline:generate', 'baseline.json');
        self::assertFileDoesNotExist('baseline.json');
    }

    private function configureBridge(): void
    {
        file_put_contents('qmx.yaml', <<<'YAML'
            paths: [src]
            parallel: { workers: 0 }
            cache: { enabled: false }
            only_rules: [architecture.forbidden-reach, baseline.unused-entry]
            disabled_rules: [architecture.layer-declaration]
            architecture:
              layers:
                - {name: source, patterns: ['App\Controller']}
                - {name: target, patterns: ['App\Dto']}
                - {name: shared, extends: ['App\Base']}
              forbid_reach: [{name: restricted, from: source, to: target, via: unassigned}]
            YAML);
        file_put_contents('src/Controller.php', '<?php namespace App; class Controller { public Bridge $next; }');
        file_put_contents('src/Bridge.php', '<?php namespace App; class Bridge { public Relay $next; }');
        file_put_contents('src/Relay.php', '<?php namespace App; class Relay { public Dto $dto; }');
    }

    #[Test]
    public function itProtectsADistantEntryWhileBridgeMembershipIsUncertain(): void
    {
        $this->configureBridge();
        $this->invoke(0, 'baseline:generate', 'baseline.json');
        $baseline = file_get_contents('baseline.json');
        self::assertIsString($baseline);
        self::assertStringContainsString('architecture.forbidden-reach', $baseline);
        file_put_contents('src/Bridge.php', '<?php namespace App; class Bridge extends Unknown { public Relay $next; }');
        $check = $this->json(0, 'check', '--baseline=baseline.json');
        self::assertSame([], $check['violations']);
        self::assertContains('reach-certain', array_column($check['abstentions'], 'gate'));
        $this->invoke(4, 'baseline:generate', 'baseline.json', '--force');
        self::assertSame($baseline, file_get_contents('baseline.json'));
        file_put_contents('src/Relay.php', <<<'PHP'
            <?php namespace App;
            /** @qmx-ignore architecture.forbidden-reach Temporary bridge. */
            class Relay { public Dto $dto; }
            PHP);
        foreach (['narrow', 'full'] as $sweep) {
            $audit = $this->json(0, 'directives', '--sweep=' . $sweep);
            self::assertSame(['unmeasured'], array_column($audit['directives'], 'effect'));
        }
        file_put_contents('src/Bridge.php', '<?php namespace App; class Bridge { public Relay $next; }');
        self::assertSame(['effective'], array_column($this->json(0, 'directives')['directives'], 'effect'));
    }

    #[Test]
    public function itWithholdsTheWholeComplementWithoutAProvenRoot(): void
    {
        $baseline = $this->capture();
        unlink('src/Controller.php');
        $report = $this->json(0, 'check', '--no-snapshot');
        self::assertSame([], $report['violations']);
        self::assertSame(['reach-prepared' => 1], self::gaps($report));
        $this->invoke(4, 'baseline:generate', 'baseline.json', '--force');
        self::assertSame($baseline, file_get_contents('baseline.json'));
    }

    #[Test]
    #[TestWith(['max_reach_work'])]
    #[TestWith(['max_reach_output_bytes'])]
    #[TestWith(['entry_points'])]
    public function itRefusesBeforePublishingAReportBaselineOrReplacementSnapshot(string $setting): void
    {
        $baseline = $this->capture();
        $id = $this->json(0, 'snapshot:create', '--pin=before')['id'];
        $missing = $setting === 'entry_points';
        $this->configure($missing ? 'entry_points: []' : self::ROOTS . "\n  $setting: 1");
        $exit = $missing ? 3 : 4;
        foreach (['check', 'directives', 'snapshot:create', 'snapshot:show', 'snapshot:export'] as $command) {
            $expected = \in_array($command, ['snapshot:show', 'snapshot:export'], true) ? 3 : $exit;
            $error = $this->json($expected, $command);
            self::assertSame($expected, $error['exit_code'], $command);
            self::assertStringContainsString('architecture.' . $setting, $error['error'], $command);
            self::assertArrayNotHasKey('violations', $error);
            self::assertArrayNotHasKey('id', $error);
        }
        self::assertSame($exit, $this->json($exit, 'check', '--no-snapshot')['exit_code']);
        self::assertSame($exit, $this->json($exit, 'check', '--snapshot')['exit_code']);
        foreach ([
            ['baseline:generate', 'baseline.json', '--force'],
            ['baseline:update', 'baseline.json'],
            ['baseline:cleanup', 'baseline.json'],
            ['baseline:explain', 'declaration:class:App\Dto@src/Dto.php', '--baseline=baseline.json'],
        ] as $args) {
            [$stdout, $stderr] = $this->invoke($exit, ...$args);
            self::assertStringContainsString('architecture.' . $setting, $stderr . $stdout, $args[0]);
            self::assertSame($baseline, file_get_contents('baseline.json'));
        }
        self::assertSame([$id], array_column($this->json(0, 'snapshot:list')['snapshots'], 'id'));
        self::assertSame('before', $this->json(0, 'snapshot:show', $id)['pin']);
    }

    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function itKeepsRuleDemandIndependentOfUnavailableSnapshotStorage(bool $enabled): void
    {
        $this->configure(self::ROOTS . "\n  max_reach_work: 1", $enabled);
        rmdir('../cache');
        file_put_contents('../cache', 'unavailable');
        // The in-memory test stream fails the identity check when history cannot be inspected.
        $result = ChildProcess::run([
            \PHP_BINARY, \dirname(__DIR__, 4) . '/bin/qmx', 'check', '--snapshot', '--format=json', '--cache-dir=../cache',
        ], (string) getcwd());
        self::assertSame($enabled ? 4 : 0, $result['exitCode'], $result['stderr'] . $result['stdout']);
        $report = json_decode($result['stdout'], true, flags: \JSON_THROW_ON_ERROR);
        if ($enabled) {
            self::assertStringContainsString('architecture.max_reach_work', $report['error']);
        } else {
            self::assertSame([], $report['violations']);
        }
        self::assertSame('unavailable', file_get_contents('../cache'));
    }

    #[Test]
    public function itLeavesUnreachedOffByDefaultEvenWithCriteriaAndAnArchitectureFilter(): void
    {
        file_put_contents('qmx.yaml', <<<'YAML'
            paths: [src]
            parallel: { workers: 0 }
            cache: { enabled: false }
            only_rules: ['architecture.*']
            architecture:
              entry_points: [{patterns: ['App\Controller']}]
              max_reach_work: 1
            YAML);
        self::assertSame([], $this->json(0, 'check', '--no-snapshot')['violations']);
    }

    #[Test]
    public function itDoesNotChargeRuleWorkForSnapshotOnlyEntryCriteria(): void
    {
        $this->configure(self::ROOTS . "\n  max_reach_work: 1", false);
        self::assertSame([], $this->json(0, 'check', '--no-snapshot')['violations']);
        self::assertSame([], $this->json(0, 'check', '--snapshot')['violations']);
        self::assertCount(1, $this->json(0, 'snapshot:list')['snapshots']);
        self::assertTrue($this->json(0, 'snapshot:create')['complete']);
        file_put_contents('src/New.php', '<?php namespace App; class Added {}');
        self::assertSame(3, $this->json(0, 'snapshot:show')['declarations']);
    }

    private function configure(string $settings = self::ROOTS, bool $enabled = true): void
    {
        $rule = $enabled ? 'true' : 'false';
        $selected = $enabled ? self::RULE : 'code-smell.goto';
        file_put_contents('qmx.yaml', <<<YAML
            paths: [src]
            parallel: { workers: 0 }
            cache: { enabled: false }
            only_rules: [$selected, baseline.unused-entry]
            disabled_rules: [architecture.layer-declaration, architecture.forbidden-reach]
            rules:
              architecture.unreached-declaration: { enabled: $rule }
            architecture:
              $settings
            YAML);
    }

    private function capture(): string
    {
        $this->invoke(0, 'baseline:generate', 'baseline.json');
        $bytes = file_get_contents('baseline.json');
        self::assertIsString($bytes);
        self::assertStringContainsString(self::RULE, $bytes);

        return $bytes;
    }

    /** @return array{string, string} */
    private function invoke(int $exit, string $command, string ...$arguments): array
    {
        $args = ['qmx', $command, ...array_values($arguments)];
        if ($command === 'check' || str_starts_with($command, 'snapshot:')) {
            $args[] = '--cache-dir=../cache';
        }
        $output = new SplitStreamConsoleOutput(stderrDecorated: false);
        $actual = $this->app->doRun(new ArgvInput($args), $output);
        $stdout = $output->standardOutputContent();
        $stderr = $output->errorOutputContent();
        self::assertSame($exit, $actual, implode(' ', $args) . "\n" . $stderr . $stdout);

        return [$stdout, $stderr];
    }

    /** @return array<string, mixed> */
    private function json(int $exit, string $command, string ...$arguments): array
    {
        [$stdout, $stderr] = $this->invoke($exit, $command, '--format=json', ...array_values($arguments));
        $payload = json_decode($stdout, true);
        self::assertIsArray($payload, $stderr . $stdout);

        return $payload;
    }

    /**
     * @param array<string, mixed> $report
     *
     * @return array<string, int>
     */
    private static function gaps(array $report): array
    {
        $gaps = array_filter($report['abstentions'], static fn(array $row): bool => $row['producer'] === self::RULE && $row['dataGap']);

        return array_column($gaps, 'count', 'gate');
    }
}
