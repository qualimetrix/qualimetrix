<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Console\Integration;

use Closure;
use FilesystemIterator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Infrastructure\Console\Snapshot\SnapshotFailure;
use Qualimetrix\Infrastructure\Console\Snapshot\SnapshotSession;
use Qualimetrix\Subprocess\ChildProcess;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Throwable;

require_once \dirname(__DIR__, 4) . '/scripts/subprocess/ChildProcess.php';

#[CoversClass(SnapshotSession::class)]
#[CoversClass(SnapshotFailure::class)]
final class SnapshotCancellationTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/qmx-snapshot-interrupt-' . bin2hex(random_bytes(12));
        mkdir($this->root . '/project/src', 0700, true);
        file_put_contents($this->root . '/project/src/Test.php', '<?php class Example {}');
    }

    protected function tearDown(): void
    {
        $files = new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS);
        foreach (new RecursiveIteratorIterator($files, RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }

    #[Test]
    public function itKeepsTheOriginalFailureWhenCancellationInterruptsCleanupEntry(): void
    {
        $primary = new RuntimeException('Recording failed');
        $interrupt = new \Amp\CancelledException();
        $outcomes = [];
        try {
            SnapshotSession::settle(
                static fn() => throw $interrupt,
                static fn(): int => 15,
                static fn() => throw $primary,
                static function (Throwable $outcome) use (&$outcomes): void {
                    $outcomes[] = $outcome;
                },
            );
        } catch (\Amp\CancelledException $caught) {
            self::assertSame($interrupt, $caught);
        }
        self::assertSame([$primary], $outcomes);
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function itSettlesExactlyOnceWhenTheGuardIsInterrupted(bool $entered): void
    {
        $calls = 0;
        $failure = new \Amp\CancelledException();
        $defer = static function (Closure $operation) use ($failure, $entered): never {
            if ($entered) {
                $operation();
            }
            throw $failure;
        };
        try {
            SnapshotSession::settle($defer, static fn(): int => 15, static fn(): int => 0, static function () use (&$calls): void {
                ++$calls;
            });
            self::fail('Cancellation must propagate.');
        } catch (\Amp\CancelledException $caught) {
            self::assertSame($failure, $caught);
        }
        self::assertSame(1, $calls);
    }

    #[Test]
    #[TestWith(['snapshot:create'])]
    #[TestWith(['check', '--snapshot'])]
    #[TestWith(['snapshot:export', '--path=src'])]
    public function itKeepsAnInterruptReceivedDuringGuardRegistration(string $command, string ...$arguments): void
    {
        if (!\function_exists('pcntl_signal') || !\function_exists('posix_kill')) {
            self::markTestSkipped('Requires asynchronous signals.');
        }
        file_put_contents($this->root . '/project/qmx.yaml', "paths: [src]\n");
        $this->invoke('register', 130, $command, ...[...$arguments, '--format=json']);
        self::assertSame('installed;returned', file_get_contents($this->root . '/injected'));
        self::assertFileDoesNotExist($this->root . '/pipeline');
        self::assertSame([], glob($this->root . '/cache/snapshots/*/*.qmx'));
    }

    #[Test]
    #[TestWith(['append', 130])]
    #[TestWith(['seal', 143])]
    #[TestWith(['link', 143])]
    #[TestWith(['discard', 130])]
    public function itReturnsTheLatchedSignalAndRestoresHandlersAfterDiscard(string $point, int $exit): void
    {
        if (!\function_exists('pcntl_signal') || !\function_exists('posix_kill')) {
            self::markTestSkipped('Requires asynchronous signals.');
        }
        $diagnostic = $this->invoke($point, $exit);
        self::assertSame([], glob($this->root . '/cache/snapshots/*/.qmx-*'));
        if ($point === 'discard' || $point === 'link') {
            $this->assertPublishedId($diagnostic);
        } else {
            self::assertSame([], glob($this->root . '/cache/snapshots/*/*.qmx'));
        }
    }

    #[Test]
    #[TestWith(['reach-cleanup', 4])]
    #[TestWith(['reach-interrupt', 130])]
    public function itKeepsHistoryAndBothCausesWhenDiscardFailsAfterReachExhaustion(string $point, int $exit): void
    {
        if ($point === 'reach-interrupt' && (!\function_exists('pcntl_signal') || !\function_exists('posix_kill'))) {
            self::markTestSkipped('Requires asynchronous signals.');
        }
        [, $file, $digest] = $this->seedHistory();

        file_put_contents($this->root . '/project/qmx.yaml', <<<'YAML'
            rules:
              architecture.unreached-declaration: {enabled: true}
            architecture:
              entry_points: [{patterns: [Example]}]
              max_reach_work: 1
            YAML);
        $diagnostic = $this->invoke($point, $exit);
        $staged = glob(\dirname($file) . '/.qmx-*');
        self::assertIsArray($staged);
        self::assertCount(1, $staged);
        self::assertSame(realpath($staged[0]), file_get_contents($this->root . '/injected'));
        self::assertSame(0, filesize($staged[0]));
        self::assertStringContainsString('Reach work limit exceeded (1)', $diagnostic);
        self::assertStringContainsString('cannot remove the temporary file', $diagnostic);
        if ($exit === 4) {
            self::assertStringContainsString('architecture.max_reach_work', $diagnostic);
        }
        self::assertStringNotContainsString('was published', $diagnostic);
        self::assertStringNotContainsString('Could not confirm snapshot', $diagnostic);
        $this->assertUnchangedHistory($file, $digest);
    }

    #[Test]
    #[TestWith(['writer'])]
    #[TestWith(['writer-latched'])]
    #[TestWith(['writer-refused'])]
    #[TestWith(['stale-unlink'])]
    public function itDoesNotStartAnalysisAfterCancellationDuringPreparation(string $point): void
    {
        if (!\function_exists('pcntl_signal') || !\function_exists('posix_kill')) {
            self::markTestSkipped('Requires asynchronous signals.');
        }
        [, $file, $digest] = $this->seedHistory();
        $trace = $this->root . '/pipeline';
        $this->invoke('writer-unavailable', 0, 'check', '--snapshot', '--fail-on=none');
        self::assertSame('analyzeObserved;analyze;', file_get_contents($trace));
        self::assertSame('writer-unavailable', file_get_contents($this->root . '/injected'));
        unlink($this->root . '/injected');
        unlink($trace);
        file_put_contents($this->root . '/project/src/Test.php', '<?php class Example {} class Changed {}');
        $command = $point === 'stale-unlink' ? ['snapshot:show'] : ['check', '--snapshot'];
        $diagnostic = $this->invoke($point, 143, ...[...$command, '--format=json']);
        self::assertFileExists($this->root . '/injected');
        $this->assertUnchangedHistory($file, $digest);
        self::assertSame([], glob(\dirname($file) . '/.qmx-*'));
        self::assertFileDoesNotExist($trace, $diagnostic);
        self::assertStringNotContainsString('Automatic snapshot', $diagnostic);
    }

    #[Test]
    #[TestWith(['query', 130])]
    #[TestWith(['render', 143])]
    public function itInterruptsTheAnswerImmediatelyAfterLiveRefresh(string $point, int $exit): void
    {
        if (!\function_exists('pcntl_signal') || !\function_exists('posix_kill')) {
            self::markTestSkipped('Requires asynchronous signals.');
        }
        $this->invoke($point, $exit, 'snapshot:graph:deps', 'Example', 'src', '--format=json');
        $id = file_get_contents($this->root . '/injected');
        self::assertIsString($id);
        self::assertFileDoesNotExist($this->root . '/continued');
        $this->assertPublishedId($id, 'Automatic');
        self::assertSame([], glob($this->root . '/cache/snapshots/*/.qmx-*'));
        $summary = $this->invoke('fixed-show', 0, 'snapshot:show', $id, '--format=json');
        self::assertSame($id, json_decode($summary, true, flags: \JSON_THROW_ON_ERROR)['id']);
    }

    #[Test]
    #[TestWith(['snapshot:show'])]
    #[TestWith(['snapshot:batch', '--ask=["show"]', '--ask=["show"]'])]
    public function itRemovesThePrivateDatabaseWhenInterruptedAtFixedReadUnlink(string $command, string ...$arguments): void
    {
        if (!\function_exists('pcntl_signal') || !\function_exists('posix_kill')) {
            self::markTestSkipped('Requires asynchronous signals.');
        }
        [$id, $file, $digest] = $this->seedHistory();
        $scratch = $this->root . '/scratch';
        mkdir($scratch, 0700);
        $this->invoke('fixed-unlink', 143, $command, $id, '--format=json', ...$arguments);
        $injected = file_get_contents($this->root . '/injected');
        self::assertIsString($injected);
        self::assertSame(realpath($scratch), \dirname($injected, 2));
        $this->assertUnchangedHistory($file, $digest);
        self::assertFileDoesNotExist($injected);
        self::assertSame(['.', '..'], scandir($scratch));
    }

    #[Test]
    #[TestWith(['batch-read', 0])]
    #[TestWith(['batch-interrupt', 143])]
    public function itUsesOnePrivateImageAndDiscardsPendingAnswersOnInterruption(string $point, int $exit): void
    {
        if ($exit !== 0 && (!\function_exists('pcntl_signal') || !\function_exists('posix_kill'))) {
            self::markTestSkipped('Requires asynchronous signals.');
        }
        [$id, $file, $digest] = $this->seedHistory();
        $scratch = $this->root . '/scratch';
        mkdir($scratch, 0700);
        $output = $this->invoke($point, $exit, 'snapshot:batch', $id, '--format=json', '--ask=["show"]', '--ask=["deps","Example"]', '--ask=["show"]');
        if ($exit === 0) {
            self::assertCount(3, json_decode($output, true, flags: \JSON_THROW_ON_ERROR)['answers']);
        } else {
            self::assertFileExists($this->root . '/injected');
        }
        self::assertSame('1', file_get_contents($this->root . '/images'));
        $this->assertUnchangedHistory($file, $digest);
        self::assertSame(['.', '..'], scandir($scratch));
    }

    /** @return array{string, string, string} */
    private function seedHistory(): array
    {
        file_put_contents($this->root . '/project/qmx.yaml', "paths: [src]\n");
        $summary = $this->invoke('seed', 0, 'snapshot:create', '--pin=before', '--format=json');
        $id = json_decode($summary, true, flags: \JSON_THROW_ON_ERROR)['id'];
        $history = glob($this->root . '/cache/snapshots/*/*.qmx');
        self::assertIsArray($history);
        self::assertCount(1, $history);
        self::assertStringContainsString($id, $history[0]);
        $digest = hash_file('sha256', $history[0]);
        self::assertIsString($digest);

        return [$id, $history[0], $digest];
    }

    private function assertUnchangedHistory(string $file, string $digest): void
    {
        self::assertSame([$file], glob($this->root . '/cache/snapshots/*/*.qmx'));
        self::assertSame($digest, hash_file('sha256', $file));
    }

    #[Test]
    #[TestWith(['refused'])]
    #[TestWith(['combined'])]
    public function itPreservesTheDefiniteFailureEvenWhenDiscardFails(string $point): void
    {
        $diagnostic = $this->invoke($point, 3);
        self::assertStringContainsString('Environment error:', $diagnostic);
        self::assertStringContainsString('filesystem cannot create a hard link', $diagnostic);
        self::assertStringNotContainsString('Could not confirm', $diagnostic);
        self::assertSame([], glob($this->root . '/cache/snapshots/*/*.qmx'));
        if ($point === 'combined') {
            self::assertStringContainsString('cannot remove the temporary file', $diagnostic);
        }
    }

    #[Test]
    #[TestWith(['uncertain', 'Could not confirm snapshot', 'link interrupted'])]
    #[TestWith(['cleanup', 'was published', 'cannot remove the temporary file'])]
    public function itKeepsTheIdAndCauseAfterLink(string $point, string $state, string $cause): void
    {
        $diagnostic = $this->invoke($point, 3);
        $this->assertPublishedId($diagnostic);
        self::assertStringContainsString($state, $diagnostic);
        self::assertStringContainsString($cause, $diagnostic);
    }

    #[Test]
    #[TestWith(['caught', 130])]
    #[TestWith(['link', 143])]
    #[TestWith(['link-cleanup', 143])]
    #[TestWith(['link-repeat', 143])]
    #[TestWith(['committed', 143])]
    #[TestWith(['committed-cleanup', 143])]
    public function itHonorsTheExportClaimSignalDuringRefresh(string $point, int $exit): void
    {
        if (!\function_exists('pcntl_signal') || !\function_exists('posix_kill')) {
            self::markTestSkipped('Requires asynchronous signals.');
        }
        $report = $this->root . '/project/report.json';
        file_put_contents($report, 'original');
        $diagnostic = $this->invoke($point, $exit, 'snapshot:export', '--path=src', '--format=json', '--output=report.json');
        self::assertSame('original', file_get_contents($report));
        if ($point === 'caught') {
            self::assertSame([], glob($this->root . '/cache/snapshots/*/*.qmx'));
        } else {
            $this->assertPublishedId($diagnostic, 'Automatic');
            self::assertStringContainsString(str_starts_with($point, 'committed') ? 'was published' : 'Could not confirm snapshot', $diagnostic);
            self::assertStringNotContainsString('Snapshot cleanup failed: The operation was cancelled', $diagnostic);
        }
        if ($point === 'committed-cleanup') {
            $stage = file_get_contents($this->root . '/injected');
            self::assertIsString($stage);
            $published = glob($this->root . '/cache/snapshots/*/*.qmx');
            self::assertIsArray($published);
            self::assertCount(1, $published);
            self::assertSame(fileinode($published[0]), fileinode($stage));
        }
        if ($point === 'link-cleanup' || $point === 'committed-cleanup') {
            self::assertStringContainsString('cannot remove the temporary file', $diagnostic);
        } else {
            self::assertSame([], glob($this->root . '/cache/snapshots/*/.qmx-*'));
        }
    }

    #[Test]
    #[TestWith(['link'])]
    #[TestWith(['link-cleanup'])]
    #[TestWith(['link-repeat'])]
    #[TestWith(['link', '-q'])]
    #[TestWith(['link-repeat', '--silent'])]
    #[TestWith(['committed', '-q'])]
    #[TestWith(['committed-cleanup'])]
    #[TestWith(['pending-cleanup'])]
    public function itReportsTheAutomaticIdOnInterruptedCheckWithoutRepeatingAnalysis(string $point, ?string $quiet = null): void
    {
        if (!\function_exists('pcntl_signal') || !\function_exists('posix_kill')) {
            self::markTestSkipped('Requires asynchronous signals.');
        }
        $project = $this->root . '/project';
        file_put_contents($project . '/qmx.yaml', "paths: [src]\n");
        file_put_contents($project . '/report.json', 'original');
        $diagnostic = $this->invoke($point, 143, 'check', '--snapshot', '--format=json', '--output=report.json', '--log-file=check.log', '--log-level=debug', ...($quiet === null ? [] : [$quiet]));
        self::assertSame('original', file_get_contents($project . '/report.json'));
        self::assertSame(1, substr_count((string) file_get_contents($project . '/check.log'), 'Starting analysis phase'));
        $failed = str_ends_with($point, '-cleanup');
        self::assertSame($failed, str_contains($diagnostic, 'cleanup failed'), $diagnostic);
        $stages = glob($this->root . '/cache/snapshots/*/.qmx-*');
        self::assertIsArray($stages);
        self::assertCount($failed ? 1 : 0, $stages);
        if ($point === 'pending-cleanup') {
            self::assertSame([], glob($this->root . '/cache/snapshots/*/*.qmx'));
            self::assertStringNotContainsString('published', $diagnostic);

            return;
        }
        $this->assertPublishedId($diagnostic, 'Automatic');
        $message = str_starts_with($point, 'committed') ? 'published; check interrupted' : 'Automatic snapshot publication uncertain for';
        self::assertSame(1, substr_count($diagnostic, $message), $diagnostic);
    }

    private function assertPublishedId(string $diagnostic, string $category = 'Explicit'): void
    {
        $paths = glob($this->root . '/cache/snapshots/*/*.qmx');
        self::assertIsArray($paths);
        self::assertCount(1, $paths);
        $parts = explode('-' . $category . '-', basename($paths[0], '.qmx'));
        self::assertStringContainsString($parts[1], $diagnostic);
    }

    #[Test]
    public function itReturnsTheCommittedSummaryWithoutReopeningThePublishedFile(): void
    {
        $summary = $this->invoke('read', 0);
        $this->assertPublishedId($summary);
        self::assertStringContainsString('created', $summary);
    }

    private function invoke(string $point, int $exit, string ...$arguments): string
    {
        $script = <<<'PHP'
            namespace Qualimetrix\Infrastructure\Console\Publication {
                function pcntl_signal($number, $handler, ...$args) {
                    $ok = \pcntl_signal($number, $handler, ...$args);
                    if ($ok && $GLOBALS['point'] === 'register' && $number === SIGINT && is_callable($handler)) {
                        file_put_contents('../injected', 'installed');
                        posix_kill(getmypid(), SIGINT);
                        file_put_contents('../injected', ';returned', FILE_APPEND);
                    }
                    return $ok;
                }
            }
            namespace Qualimetrix\Infrastructure\Console\Snapshot\Query {
                function interruptAnswer($point, $signal) {
                    if ($GLOBALS['point'] !== $point) {
                        return;
                    }
                    $file = glob('../cache/snapshots/*/*-Automatic-*.qmx')[0];
                    file_put_contents('../injected', explode('-Automatic-', basename($file, '.qmx'))[1]);
                    posix_kill(getmypid(), $signal);
                    file_put_contents('../continued', $point);
                }
                function time() {
                    interruptAnswer('query', SIGINT);
                    return \time();
                }
                function gmdate(...$args) {
                    if ($GLOBALS['point'] === 'batch-interrupt') {
                        file_put_contents('../injected', 'render');
                        posix_kill(getmypid(), SIGTERM);
                    }
                    interruptAnswer('render', SIGTERM);
                    return \gmdate(...$args);
                }
            }
            namespace Qualimetrix\Analysis\Run\Pipeline {
                function hrtime($numeric = false) {
                    $caller = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1];
                    if (($caller['class'] ?? null) === AnalysisPipeline::class) {
                        file_put_contents('../pipeline', $caller['function'] . ';', FILE_APPEND);
                    }
                    return \hrtime($numeric);
                }
            }
            namespace Qualimetrix\Core\FileTarget\Publication {
                function fwrite($handle, $bytes) {
                    $path = stream_get_meta_data($handle)['uri'] ?? '';
                    if (str_contains($path, '/snapshots/')) {
                        $GLOBALS['stage'] = $path;
                        if ($GLOBALS['point'] === 'caught') {
                            try {
                                posix_kill(getmypid(), SIGINT);
                            } catch (\Amp\CancelledException) {
                                $GLOBALS['point'] = 'recovered';
                            }
                        }
                        if ($GLOBALS['point'] === 'append') {
                            posix_kill(getmypid(), SIGINT);
                        }
                        if ($GLOBALS['point'] === 'seal' && ftell($handle) > 0) {
                            posix_kill(getmypid(), SIGTERM);
                        }
                    }
                    return \fwrite($handle, $bytes);
                }
                function link($source, $destination) {
                    if (!str_ends_with($destination, '.qmx')) {
                        return \link($source, $destination);
                    }
                    if (in_array($GLOBALS['point'], ['refused', 'combined', 'pending-cleanup'], true)) {
                        return false;
                    }
                    $result = \link($source, $destination);
                    if (in_array($GLOBALS['point'], ['link', 'link-cleanup', 'link-repeat'], true)) {
                        posix_kill(getmypid(), SIGTERM);
                    }
                    if ($GLOBALS['point'] === 'uncertain') {
                        throw new \RuntimeException('link interrupted');
                    }
                    return $result;
                }
            }
            namespace Qualimetrix\Core\FileTarget {
                function unlink($path) {
                    // Reach fails before the first write. The seeded project already owns its lock.
                    if (in_array($GLOBALS['point'], ['reach-cleanup', 'reach-interrupt'], true)
                        && str_contains($path, '/snapshots/') && TemporarySibling::ownsName(basename($path))
                        && fileinode($path) !== fileinode(dirname($path) . '/.lock')) {
                        file_put_contents('../injected', $path, FILE_APPEND);
                        $GLOBALS['stage'] = $path;
                    }
                    if ($path === ($GLOBALS['stage'] ?? null)) {
                        if (in_array($GLOBALS['point'], ['committed-cleanup', 'pending-cleanup'], true)) {
                            file_put_contents('../injected', $path);
                            posix_kill(getmypid(), SIGTERM);
                            return false;
                        }
                        if ($GLOBALS['point'] === 'committed') {
                            $GLOBALS['point'] = 'recovered';
                            posix_kill(getmypid(), SIGTERM);
                        }
                        if (in_array($GLOBALS['point'], ['discard', 'link-repeat', 'reach-interrupt'], true)) {
                            posix_kill(getmypid(), SIGINT);
                        }
                        if (in_array($GLOBALS['point'], ['combined', 'cleanup', 'link-cleanup', 'reach-cleanup', 'reach-interrupt'], true)) {
                            return false;
                        }
                    }
                    return \unlink($path);
                }
            }
            namespace Qualimetrix\Infrastructure\Cache\Snapshot\SQLite {
                function array_column(...$args) {
                    // Schema initialization runs after scratch acquisition and before analysis.
                    if (str_starts_with($GLOBALS['point'], 'writer')) {
                        file_put_contents('../injected', $GLOBALS['point']);
                        if ($GLOBALS['point'] === 'writer-unavailable') {
                            throw new \RuntimeException('Writer unavailable');
                        }
                        try {
                            posix_kill(getmypid(), SIGTERM);
                        } catch (\Amp\CancelledException $cancelled) {
                            if ($GLOBALS['point'] === 'writer') {
                                throw $cancelled;
                            }
                            if ($GLOBALS['point'] === 'writer-refused') {
                                throw new \RuntimeException('Writer unavailable');
                            }
                        }
                    }
                    return \array_column(...$args);
                }
                function unlink($path) {
                    if (str_starts_with($GLOBALS['point'], 'batch-') && file_get_contents($path, false, null, 0, 16) === "SQLite format 3\0") {
                        file_put_contents('../images', '1', FILE_APPEND);
                    }
                    if (in_array($GLOBALS['point'], ['fixed-unlink', 'stale-unlink'], true) && file_get_contents($path, false, null, 0, 16) === "SQLite format 3\0") {
                        $GLOBALS['point'] = 'recovered';
                        file_put_contents('../injected', $path, FILE_APPEND);
                        posix_kill(getmypid(), SIGTERM);
                    }
                    return \unlink($path);
                }
            }
            namespace Qualimetrix\Infrastructure\Cache\Snapshot {
                function fopen($path, $mode) {
                    return $GLOBALS['point'] === 'read' ? false : \fopen($path, $mode);
                }
            }
            namespace {
                $point = $argv[1];
                if (function_exists('pcntl_async_signals')) {
                    register_shutdown_function(static function () {
                        if (pcntl_signal_get_handler(SIGINT) !== SIG_DFL || pcntl_signal_get_handler(SIGTERM) !== SIG_DFL) {
                            fwrite(STDERR, 'Signal guard leaked');
                        }
                    });
                }
                $_SERVER['argv'] = $argv = array_slice($argv, 2);
                require $argv[0];
            }
            PHP;
        $scratch = $point === 'fixed-unlink' || str_starts_with($point, 'batch-');
        $fixed = $scratch || $point === 'fixed-show';
        $run = ChildProcess::run([
            \PHP_BINARY, '-r', $script, $point, \dirname(__DIR__, 4) . '/bin/qmx',
            ...($arguments === [] ? ['snapshot:create', 'src'] : array_values($arguments)),
            '--cache-dir=../cache', ...($fixed ? [] : ['--workers=0', '--no-cache', '--no-progress']),
        ], $this->root . '/project', environment: $scratch ? ['TMPDIR' => $this->root . '/scratch'] + getenv() : null);
        self::assertSame($exit, $run['exitCode'], $run['stdout'] . $run['stderr']);
        self::assertStringNotContainsString('Signal guard leaked', $run['stderr']);
        if ($exit === 0) {
            return $run['stdout'];
        }
        self::assertSame('', $run['stdout']);

        return $run['stderr'];
    }
}
