<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Console\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ExternalClassSpellingInterface;
use Qualimetrix\Analysis\ProjectManifest\Contract\ManifestSnapshotControlInterface;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\CaptureRefusal;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallObservationInterface;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\ObservationAssemblerInterface;
use Qualimetrix\Infrastructure\Console\Check\CheckCommand;
use Qualimetrix\Infrastructure\Console\Hook\PreCommitHook;
use Qualimetrix\Infrastructure\Console\Snapshot\Automatic\AutomaticCheck;
use Qualimetrix\Infrastructure\Console\Snapshot\Automatic\AutomaticSnapshot;
use Qualimetrix\Infrastructure\Console\Snapshot\Automatic\SnapshotInputs;
use Qualimetrix\Infrastructure\Console\Snapshot\SnapshotAnalysis;
use Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory;
use Qualimetrix\Subprocess\ChildProcess;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Filesystem\Filesystem;

require_once \dirname(__DIR__, 4) . '/scripts/subprocess/ChildProcess.php';

#[CoversClass(CheckCommand::class)]
#[CoversClass(AutomaticCheck::class)]
#[CoversClass(AutomaticSnapshot::class)]
#[CoversClass(SnapshotInputs::class)]
final class AutomaticSnapshotTest extends TestCase
{
    private const string CLI = __DIR__ . '/../../../../bin/qmx';
    private string $root;
    private string $project;

    protected function setUp(): void
    {
        $this->root = realpath(sys_get_temp_dir()) . '/qmx-auto-' . bin2hex(random_bytes(12));
        $this->project = $this->root . '/project';
        mkdir($this->project . '/src', 0o700, true);
        mkdir($this->root . '/cache', 0o700);
        file_put_contents($this->project . '/qmx.yaml', "paths: [src]\n");
        file_put_contents($this->project . '/src/A.php', '<?php class A {}');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    #[Test]
    public function itPublishesConfiguredChecksIndependentlyOfAstCachingAndTrimsOnlyAutomaticHistory(): void
    {
        $this->check(0, '--no-snapshot');
        self::assertDirectoryDoesNotExist($this->root . '/cache/snapshots');
        for ($i = 0; $i < 6; ++$i) {
            $answer = $this->check(0, '--snapshot');
            self::assertSame(1, preg_match_all('/^Snapshot: (\S+)$/m', $answer['stderr'], $matches));
            $published = glob($this->root . '/cache/snapshots/*/*-Automatic-' . $matches[1][0] . '.qmx');
            self::assertIsArray($published);
            self::assertCount(1, $published);
        }
        $files = $this->snapshots();
        self::assertCount(5, $files);
        $id = explode('-Automatic-', basename($files[0], '.qmx'))[1];
        $shown = $this->invoke('snapshot:show', $id, '--cache-dir=../cache', '--format=json');
        self::assertSame(0, $shown['exitCode'], $shown['stderr']);
        self::assertSame(1, json_decode($shown['stdout'], true, flags: \JSON_THROW_ON_ERROR)['files']);
    }

    #[Test]
    public function itUsesTheCheckSnapshotForCurrentAndClearsOnlyUnpinnedHistory(): void
    {
        file_put_contents($this->project . '/composer.json', '{}');
        $options = ['--cache-dir=../cache', '--format=json'];
        $pin = $this->invoke('snapshot:create', '--pin=keep', '--workers=0', ...$options);
        self::assertSame(0, $pin['exitCode'], $pin['stdout'] . $pin['stderr']);
        $this->check(0, '--snapshot');
        self::assertCount(1, $this->snapshots());
        $current = $this->invoke('snapshot:show', '--no-refresh', ...$options);
        self::assertSame(0, $current['exitCode'], $current['stdout'] . $current['stderr']);
        $answer = json_decode($current['stdout'], true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame('fresh', $answer['status']);
        self::assertNull($answer['pin']);
        $clear = $this->invoke('check', '--clear-cache', '--workers=0', ...$options);
        self::assertSame(0, $clear['exitCode'], $clear['stdout'] . $clear['stderr']);
        $remaining = glob($this->root . '/cache/snapshots/*/*.qmx');
        self::assertIsArray($remaining);
        self::assertCount(1, $remaining);
        self::assertStringContainsString('-Pin-', $remaining[0]);
    }

    #[Test]
    public function itExcludesPositionalPathsGitReportsHooksAndBaselineChecks(): void
    {
        $this->check(0, 'src');
        $baseline = $this->invoke('baseline:generate', 'baseline.json', '--no-cache', '--workers=0');
        self::assertSame(0, $baseline['exitCode'], $baseline['stdout'] . $baseline['stderr']);
        $this->check(0, '--baseline=baseline.json');
        unlink($this->project . '/baseline.json');
        foreach ([['init', '-q'], ['add', 'src/A.php']] as $args) {
            self::assertSame(0, ChildProcess::run(['git', ...$args], $this->project)['exitCode']);
        }
        $this->check(0, '--report=git:staged');
        $hook = $this->root . '/hook';
        file_put_contents($hook, PreCommitHook::script(self::CLI));
        $result = ChildProcess::run(['/bin/bash', $hook], $this->project, '', [...getenv(), 'XDG_CACHE_HOME' => $this->root . '/hook-cache']);
        self::assertSame(0, $result['exitCode'], $result['stdout'] . $result['stderr']);
        self::assertDirectoryDoesNotExist($this->root . '/hook-cache/qmx/snapshots');
        self::assertSame([], $this->snapshots());
    }

    #[Test]
    #[TestWith(['--no-snapshot'])]
    #[TestWith(['src'])]
    #[TestWith(['--report=git:staged'])]
    #[TestWith(['--report-strict'])]
    #[TestWith(['--baseline=missing.json'])]
    public function itRefusesIncompatibleRequestsBeforeClaimOrAnalysis(string $argument): void
    {
        file_put_contents($this->project . '/report', 'original');
        $answer = $this->check(3, '--snapshot', $argument, '--output=report', '--log-file=check.log', '--profile=profile');
        self::assertStringContainsString('--snapshot', json_decode($answer['stdout'], true, flags: \JSON_THROW_ON_ERROR)['error']);
        self::assertSame('original', file_get_contents($this->project . '/report'));
        self::assertFileDoesNotExist($this->project . '/check.log');
        self::assertFileDoesNotExist($this->project . '/profile');
        self::assertDirectoryDoesNotExist($this->root . '/cache/snapshots');
    }

    #[Test]
    public function itReportsOnlyItsOwnPublicationWithConcurrentWriters(): void
    {
        // Race publication in an established cache, not creation of the private directory.
        $seed = $this->invoke('snapshot:create', '--pin=seed', '--workers=0', '--cache-dir=../cache');
        self::assertSame(0, $seed['exitCode'], $seed['stderr']);
        $answer = ChildProcess::run([
            '/bin/sh', '-c', '"$@" >first.json 2>first.err & pid=$!; "$@" >second.json 2>second.err; status=$?; wait "$pid" && exit "$status"',
            'sh', \PHP_BINARY, self::CLI, 'check', '--snapshot', '--no-cache', '--cache-dir=../cache',
            '--format=json', '--workers=0', '--fail-on=none',
        ], $this->project);
        self::assertSame(0, $answer['exitCode'], $answer['stderr']);
        $ids = [];
        foreach (['first', 'second'] as $name) {
            $stderr = (string) file_get_contents($this->project . '/' . $name . '.err');
            self::assertSame(1, preg_match_all('/^Snapshot: (\S+)$/m', $stderr, $matches), $stderr);
            $ids[] = $matches[1][0];
        }
        $files = array_map(static fn(string $file) => explode('-Automatic-', basename($file, '.qmx'))[1], $this->snapshots());
        self::assertCount(2, $files);
        self::assertEqualsCanonicalizing($files, $ids);
    }

    #[Test]
    #[TestWith(['text'])]
    #[TestWith(['json'])]
    public function itOmitsTheIdOnJoinedStreams(string $format): void
    {
        $answer = ChildProcess::run([
            '/bin/sh', '-c', 'exec "$@" 2>&1', 'sh', \PHP_BINARY, self::CLI, 'check', '--snapshot',
            '--no-cache', '--cache-dir=../cache', '--workers=0', '--fail-on=none', '--format=' . $format,
        ], $this->project);
        self::assertSame(0, $answer['exitCode'], $answer['stdout']);
        self::assertCount(1, $this->snapshots());
        self::assertStringNotContainsString('Snapshot:', $answer['stdout']);
        if ($format === 'json') {
            self::assertIsArray(json_decode($answer['stdout'], true, flags: \JSON_THROW_ON_ERROR));
        }
    }

    #[Test]
    public function itKeepsTheIdOffDiagnosticsRedirectedToHistory(): void
    {
        $this->check(0, '--snapshot');
        $file = $this->snapshots()[0];
        $before = file_get_contents($file);
        $answer = ChildProcess::run([
            '/bin/sh', '-c', 'exec "$1" "$2" check --snapshot --no-cache --format=json --cache-dir=../cache --workers=0 --fail-on=none 2>> "$3"',
            'sh', \PHP_BINARY, self::CLI, $file,
        ], $this->project);
        self::assertSame(0, $answer['exitCode'], $answer['stdout']);
        self::assertCount(2, $this->snapshots());
        self::assertSame($before, file_get_contents($file));
        self::assertIsArray(json_decode($answer['stdout'], true, flags: \JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function itSavesQuietlyAndReportsTheIdAtVerboseLevel(): void
    {
        self::assertSame('', $this->check(0, '--snapshot', '--quiet')['stderr']);
        self::assertStringContainsString('Snapshot: ', $this->check(0, '--snapshot', '-v')['stderr']);
        self::assertCount(2, $this->snapshots());
    }

    #[Test]
    public function itKeepsTheIncompleteVerdictAndReportAfterALateStorageFailure(): void
    {
        file_put_contents($this->project . '/src/B.php', '<?php class {');
        $this->check(4, '--snapshot');
        $files = $this->snapshots();
        self::assertCount(1, $files);
        $lock = \dirname($files[0]) . '/.lock';
        unlink($lock);
        mkdir($lock);
        $answer = $this->check(4, '--snapshot', '--log-file=check.log', '--log-level=debug');
        self::assertStringNotContainsString('Snapshot:', $answer['stderr']);
        self::assertSame(1, substr_count($answer['stderr'], 'Automatic snapshot'));
        self::assertSame($files, $this->snapshots());
        self::assertSame(1, substr_count((string) file_get_contents($this->project . '/check.log'), 'Starting analysis phase'));
    }

    #[Test]
    public function itKeepsAnOrdinaryCheckWhenStorageCannotStart(): void
    {
        rmdir($this->root . '/cache');
        file_put_contents($this->root . '/cache', 'unavailable');
        $answer = $this->check(0, '--snapshot');
        self::assertSame(1, substr_count($answer['stderr'], 'Automatic snapshot'));
        self::assertSame('unavailable', file_get_contents($this->root . '/cache'));
    }

    #[Test]
    public function itKeepsTheRuleVerdictAndViolationsWhenPublicationFails(): void
    {
        file_put_contents($this->project . '/src/A.php', '<?php function f() { goto end; end: return; }');
        $options = ['--format=json', '--only-rule=code-smell.goto', '--fail-on=warning', '--workers=0', '--no-cache', '--cache-dir=../cache'];
        $control = $this->invoke('check', ...[...$options, '--no-snapshot']);
        self::assertContains($control['exitCode'], [1, 2]);
        $observed = $this->invoke('check', '--snapshot', ...$options);
        self::assertSame($control['exitCode'], $observed['exitCode']);
        $files = $this->snapshots();
        self::assertCount(1, $files);
        $lock = \dirname($files[0]) . '/.lock';
        unlink($lock);
        mkdir($lock);
        $failed = $this->invoke('check', '--snapshot', ...$options);
        self::assertSame($control['exitCode'], $failed['exitCode']);
        self::assertSame(1, substr_count($failed['stderr'], 'Automatic snapshot'));
        $expected = json_decode($control['stdout'], true, flags: \JSON_THROW_ON_ERROR);
        foreach ([$observed, $failed] as $answer) {
            $report = json_decode($answer['stdout'], true, flags: \JSON_THROW_ON_ERROR);
            self::assertSame($expected['violations'], $report['violations']);
            self::assertSame($expected['projectScope'], $report['projectScope']);
        }
    }

    #[Test]
    public function itRefusesARegularAnswerWhenHistoryCannotBeInspected(): void
    {
        $this->check(0, '--snapshot');
        $file = $this->snapshots()[0];
        $before = file_get_contents($file);
        chmod(\dirname($file), 0o755);
        $answer = ChildProcess::run([
            '/bin/sh', '-c', 'exec "$1" "$2" check --no-cache --format=json --cache-dir=../cache >> "$3"',
            'sh', \PHP_BINARY, self::CLI, $file,
        ], $this->project);
        self::assertSame(3, $answer['exitCode']);
        self::assertSame($before, file_get_contents($file));
    }

    #[Test]
    public function itNeverOpensObservationWithoutAnExplicitRequest(): void
    {
        $container = (new ContainerFactory())->configure();
        $installs = $this->createMock(InstallObservationInterface::class);
        $installs->expects(self::never())->method('open');
        $container->set('test.installs', $installs);
        $container->getDefinition(SnapshotAnalysis::class)->setArgument('$installs', new Reference('test.installs'));
        $container->compile();
        $command = $container->get(CheckCommand::class);
        self::assertInstanceOf(CheckCommand::class, $command);
        $tester = new CommandTester($command);
        $cwd = getcwd();
        self::assertIsString($cwd);
        chdir($this->project);
        try {
            foreach ([[], ['--no-snapshot' => true]] as $options) {
                $exit = $tester->execute($options + [
                    '--format' => 'json', '--cache-dir' => '../cache', '--no-cache' => true, '--workers' => '0', '--fail-on' => 'none',
                ], ['capture_stderr_separately' => true, 'verbosity' => \Symfony\Component\Console\Output\OutputInterface::VERBOSITY_VERBOSE]);
                self::assertSame(0, $exit, $tester->getDisplay() . $tester->getErrorOutput());
                self::assertIsArray(json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR));
                self::assertStringNotContainsStringIgnoringCase('snapshot', $tester->getErrorOutput());
                self::assertDirectoryDoesNotExist($this->root . '/cache/snapshots');
            }
        } finally {
            chdir($cwd);
        }
    }

    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function itRunsOneAnalysisOnEitherSideOfTheCaptureBoundary(bool $early): void
    {
        $container = (new ContainerFactory())->configure();
        $assembler = $this->createMock(ObservationAssemblerInterface::class);
        $assembler->expects($early ? self::never() : self::once())->method('assemble')->willReturn(CaptureRefusal::Graph);
        $container->set('test.assembler', $assembler);
        $capture = $container->getDefinition(SnapshotAnalysis::class);
        $capture->setArgument('$assembler', new Reference('test.assembler'));
        if ($early) {
            $container->set('test.spelling', self::createStub(ExternalClassSpellingInterface::class));
            $capture->setArgument('$spelling', new Reference('test.spelling'));
        }
        $container->compile();
        $command = $container->get(CheckCommand::class);
        $manifest = $container->get(ManifestSnapshotControlInterface::class);
        self::assertInstanceOf(CheckCommand::class, $command);
        self::assertInstanceOf(ManifestSnapshotControlInterface::class, $manifest);
        $tester = new CommandTester($command);
        $cwd = getcwd();
        self::assertIsString($cwd);
        chdir($this->project);
        try {
            $manifest->beginInvocation();
            $exit = $tester->execute([
                '--snapshot' => true,
                '--format' => 'json', '--cache-dir' => '../cache', '--no-cache' => true,
                '--log-file' => 'check.log', '--log-level' => 'debug', '--workers' => '0', '--fail-on' => 'none',
            ], ['capture_stderr_separately' => true]);
            self::assertSame(0, $exit, $tester->getDisplay() . $tester->getErrorOutput());
            self::assertIsArray(json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR));
            self::assertStringContainsString($early ? 'before analysis' : 'Graph', $tester->getErrorOutput());
            self::assertSame(1, substr_count((string) file_get_contents('check.log'), 'Starting analysis phase'));
            self::assertSame([], $this->snapshots());
        } finally {
            chdir($cwd);
        }
    }

    #[Test]
    public function itKeepsJoinedJsonIntactWhenStorageFails(): void
    {
        rmdir($this->root . '/cache');
        file_put_contents($this->root . '/cache', 'unavailable');
        $answer = ChildProcess::run([
            '/bin/sh', '-c', 'exec "$1" "$2" check --snapshot --no-cache --format=json --cache-dir=../cache --workers=0 --fail-on=none 2>&1',
            'sh', \PHP_BINARY, self::CLI,
        ], $this->project);
        self::assertSame(0, $answer['exitCode'], $answer['stdout']);
        self::assertIsArray(json_decode($answer['stdout'], true, flags: \JSON_THROW_ON_ERROR));
    }

    #[Test]
    #[TestWith(['--output'])]
    #[TestWith(['--log-file'])]
    #[TestWith(['--profile'])]
    public function itProtectsExistingHistoryFromNamedTargetsEvenThroughAliases(string $option): void
    {
        $this->check(0, '--snapshot');
        $file = $this->snapshots()[0];
        $before = file_get_contents($file);
        link($file, $this->project . '/alias');
        $answer = $this->invoke('check', '--cache-dir=../cache', '--no-cache', $option . '=alias');
        self::assertSame(3, $answer['exitCode'], $answer['stderr']);
        self::assertSame($before, file_get_contents($file));
        self::assertSame([$file], $this->snapshots());
    }

    #[Test]
    #[TestWith(['--bad-option'])]
    #[TestWith(['--exclude-path=x'])]
    #[TestWith(['--config=missing.yaml'])]
    #[TestWith(['--no-snapshot'])]
    public function itProtectsHistoryBeforeRefusalOrStandardPublication(string $argument): void
    {
        $this->check(0, '--snapshot');
        $file = $this->snapshots()[0];
        $before = file_get_contents($file);
        $answer = ChildProcess::run([
            '/bin/sh', '-c', 'exec "$1" "$2" check "$3" --format=json --cache-dir=../cache >> "$4" 2>&1',
            'sh', \PHP_BINARY, self::CLI, $argument, $file,
        ], $this->project);
        self::assertSame(3, $answer['exitCode']);
        self::assertSame($before, file_get_contents($file));
    }

    #[Test]
    #[TestWith(['check'])]
    #[TestWith(['snapshot:list'])]
    #[TestWith(['typo'])]
    #[TestWith(['clear'])]
    #[TestWith(['joined'])]
    #[TestWith(['embedded-clear'])]
    #[TestWith(['embedded-cwd'])]
    #[TestWith(['argv-cwd'])]
    public function itProtectsAnotherProjectsPinDuringClearAndBeforeChangingDirectory(string $case): void
    {
        $pin = $this->invoke('snapshot:create', '--pin=keep', '--workers=0', '--cache-dir=../cache');
        self::assertSame(0, $pin['exitCode'], $pin['stderr']);
        $pins = glob($this->root . '/cache/snapshots/*/*-Pin-*.qmx');
        self::assertIsArray($pins);
        self::assertCount(1, $pins);
        $before = file_get_contents($pins[0]);
        $other = $this->root . '/other';
        mkdir($other . '/src', 0o700, true);
        file_put_contents($other . '/qmx.yaml', "paths: [src]\n");
        file_put_contents($other . '/src/B.php', '<?php class B {}');
        link($pins[0], $other . '/alias');
        if (str_starts_with($case, 'embedded-')) {
            $script = <<<'PHP'
require $argv[1];
$app = \Qualimetrix\Infrastructure\Console\Application\Application::forProduct(
    static fn($diagnostics) => (new \Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory())->create($diagnostics),
    \Qualimetrix\Infrastructure\Console\Exhaustion\OutOfMemoryHint::register(),
);
$app->setAutoExit(false);
$options = ['command' => 'check', '--format' => 'json', '--cache-dir' => $argv[2], 0 => '--'];
if ($argv[3] === 'embedded-clear') {
    $options += ['--clear-cache' => true, '--unknown' => true];
} else {
    putenv('QMX_ASCII=bad');
    $options['--working-dir'] = '../project';
}
exit($app->run(new \Symfony\Component\Console\Input\ArrayInput($options), new \Symfony\Component\Console\Output\StreamOutput(STDOUT)));
PHP;
            $run = ChildProcess::run([
                '/bin/sh', '-c', 'exec "$@" >> alias', 'sh', \PHP_BINARY, '-r', $script,
                \dirname(__DIR__, 4) . '/vendor/autoload.php', $this->root . '/cache', $case,
            ], $other);
            self::assertSame(3, $run['exitCode'], $run['stderr']);
            self::assertSame($before, file_get_contents($pins[0]));
            return;
        }
        $command = match ($case) {
            'argv-cwd' => 'QMX_ASCII=bad exec "$1" "$2" check',
            'typo' => 'exec "$1" "$2" chec --working-dir=../project',
            'clear', 'joined' => 'exec "$1" "$2" check --clear-cache --no-snapshot --workers=0',
            default => 'QMX_ASCII=bad exec "$1" "$2" "$4" --working-dir=../project',
        };
        $answer = ChildProcess::run([
            '/bin/sh', '-c', $command . ' --cache-dir="$3" --format=json'
                . ($case === 'argv-cwd' ? ' -- --working-dir=../project' : '')
                . ' >> alias' . ($case === 'joined' ? ' 2>&1' : ''),
            'sh', \PHP_BINARY, self::CLI, $this->root . '/cache', $case,
        ], $other);
        self::assertSame($before, file_get_contents($pins[0]));
        self::assertSame(3, $answer['exitCode']);
    }

    #[Test]
    public function itKeepsTheNativeDirectoryWarningOffRedirectedDiagnostics(): void
    {
        $this->check(0, '--snapshot');
        $file = $this->snapshots()[0];
        $before = file_get_contents($file);
        chmod($this->project, 0o400);
        try {
            if (is_executable($this->project)) {
                self::markTestSkipped('Cannot deny directory traversal to this user.');
            }
            $answer = ChildProcess::run([
                '/bin/sh', '-c', 'exec "$1" "$2" snapshot:list --working-dir=project --cache-dir=../cache --format=json 2>> "$3"',
                'sh', \PHP_BINARY, self::CLI, $file,
            ], $this->root);
            self::assertSame(3, $answer['exitCode']);
            self::assertSame($before, file_get_contents($file));
        } finally {
            chmod($this->project, 0o700);
        }
    }

    /** @return list<string> */
    private function snapshots(): array
    {
        $files = glob($this->root . '/cache/snapshots/*/*-Automatic-*.qmx');
        self::assertIsArray($files);

        return $files;
    }

    /** @return array{stdout:string,stderr:string,exitCode:int} */
    private function check(int $exit, string ...$arguments): array
    {
        $answer = $this->invoke('check', '--no-cache', '--cache-dir=../cache', '--workers=0', '--format=json', '--fail-on=none', ...$arguments);
        self::assertSame($exit, $answer['exitCode'], $answer['stderr'] . $answer['stdout']);
        self::assertIsArray(json_decode($answer['stdout'], true, flags: \JSON_THROW_ON_ERROR));

        return $answer;
    }

    /** @return array{stdout:string,stderr:string,exitCode:int} */
    private function invoke(string ...$arguments): array
    {
        return ChildProcess::run([\PHP_BINARY, self::CLI, ...array_values($arguments)], $this->project);
    }
}
