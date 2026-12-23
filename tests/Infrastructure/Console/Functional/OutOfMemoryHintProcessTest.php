<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Console\Functional;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Infrastructure\Console\Exhaustion\OutOfMemoryHint;
use Qualimetrix\Infrastructure\Console\Publication\StagedSignalGuard;
use Qualimetrix\Subprocess\ChildProcess;

require_once \dirname(__DIR__, 4) . '/scripts/subprocess/ChildProcess.php';

#[CoversClass(OutOfMemoryHint::class)]
final class OutOfMemoryHintProcessTest extends TestCase
{
    #[Test]
    public function itCannotPublishIntoAnInputWhileDiscoveryExhaustsMemory(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'qmx-input-');
        self::assertIsString($path);
        try {
            file_put_contents($path, 'original');
            $script = <<<'PHP'
require $argv[1];
$hint = \Qualimetrix\Infrastructure\Console\Exhaustion\OutOfMemoryHint::register();
$diagnostics = \Qualimetrix\Infrastructure\Console\Application\ConsoleDiagnostics::around($hint);
$output = new \Symfony\Component\Console\Output\StreamOutput(fopen(__PATH__, 'ab'));
$targets = new \Qualimetrix\Infrastructure\Console\RunTarget\RunTargets(new \Qualimetrix\Infrastructure\Logging\LoggerFactory(), $hint);
$session = new \Qualimetrix\Infrastructure\Console\RunTarget\RunTargetSession($targets, $diagnostics->refusalPresenter);
$session->run($output, 'json', static function () use ($targets): int {
    $targets->reportOnStandardOutput();
    $targets->protectInputs(static fn() => null);
    $targets->protectInputs(static function ($id) {
        if ($id?->isRegularFile()) {
            ini_set('memory_limit', (string) (memory_get_usage(true) + 2 * 1024 * 1024));
            str_repeat('x', 8 * 1024 * 1024);
        }
        return null;
    });
    return 0;
});
PHP;
            $result = $this->runChild(str_replace('__PATH__', var_export($path, true), $script));
            self::assertSame(4, $result['exitCode'], $result['stderr']);
            self::assertSame('original', file_get_contents($path));
        } finally {
            unlink($path);
        }
    }

    #[Test]
    public function itUsesTheResolvedSessionFormatOnExhaustion(): void
    {
        $result = $this->runChild(<<<'PHP'
require $argv[1];
$hint = \Qualimetrix\Infrastructure\Console\Exhaustion\OutOfMemoryHint::register();
$diagnostics = \Qualimetrix\Infrastructure\Console\Application\ConsoleDiagnostics::around($hint);
$output = new \Symfony\Component\Console\Output\ConsoleOutput();
$hint->answerThrough($diagnostics->refusalPresenter, $output, 'text');
$targets = new \Qualimetrix\Infrastructure\Console\RunTarget\RunTargets(new \Qualimetrix\Infrastructure\Logging\LoggerFactory(), $hint);
$session = new \Qualimetrix\Infrastructure\Console\RunTarget\RunTargetSession($targets, $diagnostics->refusalPresenter);
$session->run($output, null, static function () use ($session): int {
    $session->bindReportFormat('json');
    ini_set('memory_limit', (string) (memory_get_usage(true) + 2 * 1024 * 1024));
    str_repeat('x', 8 * 1024 * 1024);
    return 0;
});
PHP);
        self::assertSame(4, $result['exitCode'], $result['stderr']);
        self::assertSame(4, json_decode($result['stdout'], true, 512, \JSON_THROW_ON_ERROR)['exit_code']);
    }

    #[Test]
    public function itProbesBeforeReleaseAndKeepsTheDecisionAcrossFormatRebinding(): void
    {
        $result = $this->runChild(<<<'PHP'
require $argv[1];
$hint = \Qualimetrix\Infrastructure\Console\Exhaustion\OutOfMemoryHint::register();
$diagnostics = \Qualimetrix\Infrastructure\Console\Application\ConsoleDiagnostics::around($hint);
$output = new \Symfony\Component\Console\Output\ConsoleOutput();
$hint->answerThrough($diagnostics->refusalPresenter, $output, null);
$committing = true;
$hint->onExhaustion(static function () use (&$committing): void {
    $committing = false;
    fwrite(STDERR, "released\n");
    throw new LogicException('cleanup');
}, static function () use (&$committing): bool { return $committing; });
$hint->answerThrough($diagnostics->refusalPresenter, $output, 'json');
ini_set('memory_limit', (string) (memory_get_usage(true) + 2 * 1024 * 1024));
str_repeat('x', 8 * 1024 * 1024);
PHP);
        self::assertSame(4, $result['exitCode'], $result['stderr']);
        self::assertSame('', $result['stdout']);
        self::assertSame(1, substr_count($result['stderr'], "released\n"));
        self::assertStringContainsString('ran out of memory', $result['stderr']);
    }

    #[Test]
    public function itDoesNotRunInheritedReleasesOrPublishTheParentAnswerOnChildExhaustion(): void
    {
        if (!\function_exists('pcntl_fork') || !\function_exists('posix_kill')) {
            self::markTestSkipped('Requires fork and POSIX process control.');
        }
        $result = $this->runChild(<<<'PHP'
require $argv[1];
$hint = \Qualimetrix\Infrastructure\Console\Exhaustion\OutOfMemoryHint::register();
$diagnostics = \Qualimetrix\Infrastructure\Console\Application\ConsoleDiagnostics::around($hint);
$hint->answerThrough($diagnostics->refusalPresenter, new \Symfony\Component\Console\Output\ConsoleOutput(), 'json');
$hint->onExhaustion(static function (): void { fwrite(STDERR, 'parent release'); });
$pid = pcntl_fork();
if ($pid === -1) {
    exit(7);
}
if ($pid === 0) {
    ini_set('memory_limit', (string) (memory_get_usage(true) + 2 * 1024 * 1024));
    str_repeat('x', 8 * 1024 * 1024);
    exit(8);
}
$deadline = microtime(true) + 3;
while (microtime(true) < $deadline) {
    if (pcntl_waitpid($pid, $status, WNOHANG) === $pid) {
        exit(pcntl_wifexited($status) ? pcntl_wexitstatus($status) : 9);
    }
    usleep(10000);
}
posix_kill($pid, SIGKILL);
pcntl_waitpid($pid, $status);
exit(10);
PHP);
        self::assertSame(4, $result['exitCode'], $result['stderr']);
        self::assertSame('', $result['stdout']);
        self::assertSame('', $result['stderr']);
    }

    /** @return iterable<string, array{string, int}> */
    public static function loaderCases(): iterable
    {
        yield 'healthy loader' => ['ok', 0];
        yield 'failed finalization after report' => ['report', 5];
        yield 'failed finalization after session refusal' => ['refusal', 5];
        yield 'failed finalization after interruption' => ['signal', 130];
        yield 'interruption without independent diagnostics' => ['signal-single', 130];
        yield 'interruption with failing diagnostics' => ['signal-throw', 130];
    }

    #[Test]
    #[DataProvider('loaderCases')]
    public function itKeepsTheCompletedShortFormatAnswerThroughLoaderFinalization(string $case, int $exit): void
    {
        if ($exit === 130 && array_diff(['pcntl_signal', 'pcntl_signal_get_handler', 'pcntl_async_signals'], get_defined_functions()['internal']) !== []) {
            self::markTestSkipped('Requires staged signal support.');
        }

        if ($exit === 130) {
            self::assertTrue(StagedSignalGuard::isInterruptionExitCode(130));
            self::assertTrue(StagedSignalGuard::isInterruptionExitCode(143));
        }
        $script = <<<'PHP'
require $argv[1];
$hint = \Qualimetrix\Infrastructure\Console\Exhaustion\OutOfMemoryHint::register();
$app = \Qualimetrix\Infrastructure\Console\Application\Application::forProduct(static function ($diagnostics) use ($hint) {
    $container = new \Symfony\Component\DependencyInjection\Container();
    $container->set(\Qualimetrix\Analysis\ProjectManifest\Contract\ManifestSnapshotControlInterface::class, new \Qualimetrix\Infrastructure\Composer\ComposerManifestReader());
    $targets = new \Qualimetrix\Infrastructure\Console\RunTarget\RunTargets(new \Qualimetrix\Infrastructure\Logging\LoggerFactory(), $hint);
    $presenter = '__CASE__' === 'refusal'
        ? new \Qualimetrix\Infrastructure\Console\Refusal\RefusalPresenter(new \Qualimetrix\Infrastructure\Console\Terminal\Diagnostics\ErrorStream())
        : $diagnostics->refusalPresenter;
    $session = new \Qualimetrix\Infrastructure\Console\RunTarget\RunTargetSession($targets, $presenter);
    $command = new \Symfony\Component\Console\Command\Command('check');
    $command->addOption('format', 'f', \Symfony\Component\Console\Input\InputOption::VALUE_REQUIRED);
    $command->setCode(static function (\Symfony\Component\Console\Input\InputInterface $input, \Symfony\Component\Console\Output\OutputInterface $output) use ($session, $targets): int {
        fwrite(STDERR, 'entered:' . $input->getOption('format') . "\n");
        $status = $session->run($output, $input->getOption('format'), static function () use ($output, $targets) {
            if (str_starts_with('__CASE__', 'signal')) {
                return 128 + SIGINT;
            }
            if ('__CASE__' === 'refusal') {
                throw new InvalidArgumentException('before delivery');
            }
            $targets->reportOnStandardOutput();
            $targets->claim(static fn(): null => null);
            $targets->writeStandardOutput($output, ['{"ok":', 'true}']);
            return 0;
        });
        fwrite(STDERR, "returned:$status\n");
        return $status;
    });
    $container->set(\Qualimetrix\Infrastructure\Console\Check\CheckCommand::class, $command);
    $cache = new \Qualimetrix\Infrastructure\Cache\CacheFactory(new \Qualimetrix\Infrastructure\Cache\CacheConfigurationStore());
    $container->set(\Qualimetrix\Infrastructure\Console\CacheLifecycle\CacheRunLifecycle::class, '__CASE__' === 'ok'
        ? new \Qualimetrix\Infrastructure\Console\CacheLifecycle\CacheRunLifecycle($cache)
        : new stdClass());
    return $container;
}, $hint);
$app->setAutoExit(false);
$output = new \Symfony\Component\Console\Output\ConsoleOutput();
if ('__CASE__' === 'signal-single') {
    $output = new \Symfony\Component\Console\Output\StreamOutput(STDOUT);
} elseif ('__CASE__' === 'signal-throw') {
    $output->setErrorOutput(new class extends \Symfony\Component\Console\Output\BufferedOutput {
        protected function doWrite(string $message, bool $newline): void
        {
            fwrite(STDERR, "writer attempted\n");
            throw new RuntimeException('diagnostic failed');
        }
    });
}
exit($app->run(new \Symfony\Component\Console\Input\ArgvInput(['qmx', 'check', '-f', 'json']), $output));
PHP;
        $result = $this->runChild(str_replace('__CASE__', $case, $script));
        self::assertSame($exit, $result['exitCode'], $result['stderr']);
        if ($exit === 130) {
            self::assertStringContainsString("entered:json\nreturned:130\n", $result['stderr']);
            self::assertSame('', $result['stdout']);
            self::assertSame($case === 'signal', str_contains($result['stderr'], 'no cache lifecycle'));
            self::assertSame($case === 'signal-throw', str_contains($result['stderr'], 'writer attempted'));

            return;
        }
        self::assertStringContainsString("entered:json\nreturned:" . ($case === 'refusal' ? '3' : '0'), $result['stderr']);
        if ($case === 'refusal') {
            self::assertSame(3, json_decode($result['stdout'], true, flags: \JSON_THROW_ON_ERROR)['exit_code']);
        } else {
            self::assertSame('{"ok":true}', $result['stdout']);
        }
        self::assertSame($exit === 5, str_contains($result['stderr'], 'no cache lifecycle'));
    }

    #[Test]
    public function itRetainsKnownChannelRestrictionsWhenDiscoveryExhaustsMemory(): void
    {
        $result = $this->runChild(<<<'PHP'
require $argv[1];
$hint = \Qualimetrix\Infrastructure\Console\Exhaustion\OutOfMemoryHint::register();
$diagnostics = \Qualimetrix\Infrastructure\Console\Application\ConsoleDiagnostics::around($hint);
$targets = new \Qualimetrix\Infrastructure\Console\RunTarget\RunTargets(new \Qualimetrix\Infrastructure\Logging\LoggerFactory(), $hint);
$session = new \Qualimetrix\Infrastructure\Console\RunTarget\RunTargetSession($targets, $diagnostics->refusalPresenter);
$session->run(new \Symfony\Component\Console\Output\ConsoleOutput(), 'json', static function () use ($targets): int {
    $targets->protectInputs(static fn($identity) => $identity === null ? null : 'document');
    $targets->protectInputs(static function () {
        ini_set('memory_limit', (string) (memory_get_usage(true) + 2 * 1024 * 1024));
        str_repeat('x', 8 * 1024 * 1024);
        return null;
    });
    return 0;
});
PHP);
        self::assertSame(4, $result['exitCode'], $result['stderr']);
        self::assertSame('', $result['stderr']);
        self::assertSame('', $result['stdout']);
    }

    #[Test]
    public function itReleasesAnUnusedMergedReservationForATerminalFatal(): void
    {
        $script = <<<'PHP'
require $argv[1];
$hint = \Qualimetrix\Infrastructure\Console\Exhaustion\OutOfMemoryHint::register();
$diagnostics = \Qualimetrix\Infrastructure\Console\Application\ConsoleDiagnostics::around($hint);
$output = new \Symfony\Component\Console\Output\ConsoleOutput();
$hint->answerThrough($diagnostics->refusalPresenter, $output, 'json');
$diagnostics->refusalPresenter->channels()->reserveDiagnostics();
undefined_function_for_oom_test();
PHP;
        $run = ChildProcess::run([
            '/bin/sh', '-c', 'exec "$@" 2>&1', 'sh',
            \PHP_BINARY, '-d', 'xdebug.mode=off', '-r', $script, \dirname(__DIR__, 4) . '/vendor/autoload.php',
        ]);
        self::assertNotSame(0, $run['exitCode']);
        self::assertStringContainsString('Fatal error:', $run['stdout']);
        self::assertStringNotContainsString('exit_code', $run['stdout']);
    }

    #[Test]
    public function itKeepsNativeFatalTextOffAnAlreadyPublishedEmbeddedAnswer(): void
    {
        $script = <<<'PHP'
require $argv[1];
$hint = \Qualimetrix\Infrastructure\Console\Exhaustion\OutOfMemoryHint::register();
$diagnostics = \Qualimetrix\Infrastructure\Console\Application\ConsoleDiagnostics::around($hint);
$output = new \Symfony\Component\Console\Output\ConsoleOutput();
$output->setErrorOutput(new \Symfony\Component\Console\Output\StreamOutput(fopen('php://memory', 'w+')));
$hint->answerThrough($diagnostics->refusalPresenter, $output, 'json');
$channels = $diagnostics->refusalPresenter->channels();
if (isset($argv[2])) {
    $targets = new \Qualimetrix\Infrastructure\Console\RunTarget\RunTargets(new \Qualimetrix\Infrastructure\Logging\LoggerFactory(), $hint);
    $session = new \Qualimetrix\Infrastructure\Console\RunTarget\RunTargetSession($targets, $diagnostics->refusalPresenter);
    $exit = $session->run($output, 'json', static function () use ($targets, $argv): int {
        $targets->judge('--output', $argv[2]);
        $targets->claim(static fn(): null => null);
        $targets->write('--output', '{}');
        return 0;
    });
    if ($exit !== 0) {
        exit($exit);
    }
} else {
    \Qualimetrix\Infrastructure\Console\Terminal\ReportPublication\OutputHelper::writeJson($output, '{}', $channels);
}
undefined_function_for_oom_test();
PHP;
        $path = tempnam(sys_get_temp_dir(), 'qmx-published-');
        self::assertIsString($path);
        try {
            foreach (['php://stderr', '/dev/fd/2', '/dev/fd/3', 'php://fd/3'] as $target) {
                $run = ChildProcess::run([
                    '/bin/sh', '-c', 'exec "$@" 3>&2', 'sh', \PHP_BINARY, '-d', 'xdebug.mode=off',
                    '-r', $script, \dirname(__DIR__, 4) . '/vendor/autoload.php', $target,
                ]);
                self::assertNotSame(0, $run['exitCode']);
                self::assertSame('{}', $run['stderr'], $target . ': ' . $run['stdout']);
            }
            $separate = ChildProcess::run([
                '/bin/sh', '-c', 'exec "$@" 3>&1', 'sh', \PHP_BINARY, '-d', 'xdebug.mode=off',
                '-r', $script, \dirname(__DIR__, 4) . '/vendor/autoload.php', 'php://fd/3',
            ]);
            self::assertSame('{}', $separate['stdout']);
            self::assertStringContainsString('undefined_function_for_oom_test', $separate['stderr']);
            foreach (['', '2>&1', '> "$file" 2>&1'] as $redirect) {
                $run = ChildProcess::run([
                    '/bin/sh', '-c', 'file=$1; shift; exec "$@" ' . $redirect, 'sh', $path,
                    \PHP_BINARY, '-d', 'xdebug.mode=off', '-r', $script, \dirname(__DIR__, 4) . '/vendor/autoload.php',
                ]);
                self::assertNotSame(0, $run['exitCode']);
                self::assertSame('{}', str_starts_with($redirect, '>') ? file_get_contents($path) : $run['stdout']);
                if ($redirect === '') {
                    self::assertStringContainsString('undefined_function_for_oom_test', $run['stderr']);
                }
            }
        } finally {
            unlink($path);
        }
    }

    #[Test]
    public function itFreezesAnInterruptedLookupOnAnUnrelatedFatal(): void
    {
        $script = <<<'PHP'
require $argv[1];
$hint = \Qualimetrix\Infrastructure\Console\Exhaustion\OutOfMemoryHint::register();
$diagnostics = \Qualimetrix\Infrastructure\Console\Application\ConsoleDiagnostics::around($hint);
$output = new \Symfony\Component\Console\Output\ConsoleOutput();
$hint->answerThrough($diagnostics->refusalPresenter, $output, 'json');
$channels = $diagnostics->refusalPresenter->channels();
if (str_starts_with($argv[2], 'embedded')) {
    $stream = fopen('php://memory', 'w+');
    $output->setErrorOutput(new \Symfony\Component\Console\Output\StreamOutput($stream));
    if ($argv[2] === 'embedded') {
        $channels->protectedFiles->markIncomplete();
    }
    if ($argv[2] === 'embedded-input') {
        $inputs = \Qualimetrix\Infrastructure\Console\RunTarget\RunInputs::standardAnswer($channels, $output, 'json');
        $file = \Qualimetrix\Core\FileTarget\FileIdentity::fromStat(fstat(STDERR));
        $inputs->register(static fn($identity) => $identity?->sameAs($file) ? 'source' : null);
    }
    $diagnostics->errorStream->write($output, 'safe embedded diagnostic');
    rewind($stream);
    echo stream_get_contents($stream);
}
if (in_array($argv[2], ['checking', 'embedded-checking'], true)) {
    $channels->checking(\Qualimetrix\Infrastructure\Console\Publication\AnswerChannel::observe($output));
} elseif ($argv[2] !== 'embedded-input') {
    $channels->protectFile(\Qualimetrix\Core\FileTarget\FileIdentity::ofRegularFile(fstat(STDERR)));
}
undefined_function_for_oom_test();
PHP;
        $path = tempnam(sys_get_temp_dir(), 'qmx-fatal-');
        self::assertIsString($path);
        try {
            foreach (['checking', 'protected', 'embedded', 'embedded-checking', 'embedded-input'] as $phase) {
                $run = ChildProcess::run([
                    '/bin/sh', '-c', 'file=$1; shift; exec "$@" 2>> "$file"', 'sh', $path,
                    \PHP_BINARY, '-d', 'xdebug.mode=off', '-r', $script, \dirname(__DIR__, 4) . '/vendor/autoload.php', $phase,
                ]);
                self::assertNotSame(0, $run['exitCode']);
                self::assertSame('', file_get_contents($path), $phase);
                if (str_starts_with($phase, 'embedded')) {
                    self::assertStringContainsString('safe embedded diagnostic', $run['stdout']);
                }
            }
        } finally {
            unlink($path);
        }
    }

    #[Test]
    public function itKeepsAnUnrelatedFatalOffProtectedStderr(): void
    {
        $result = $this->runChild(<<<'PHP'
require $argv[1];
$hint = \Qualimetrix\Infrastructure\Console\Exhaustion\OutOfMemoryHint::register();
$diagnostics = \Qualimetrix\Infrastructure\Console\Application\ConsoleDiagnostics::around($hint);
$hint->answerThrough($diagnostics->refusalPresenter, new \Symfony\Component\Console\Output\ConsoleOutput(), 'json');
$diagnostics->refusalPresenter->channels()->blockDiagnostics();
undefined_function_for_oom_test();
PHP);
        self::assertNotSame(0, $result['exitCode']);
        self::assertSame('', $result['stderr']);
        self::assertSame('', $result['stdout']);
    }

    #[Test]
    public function itReportsAControlledMemoryFatalOnStderrWithExitFour(): void
    {
        $script = <<<'PHP'
require $argv[1];
\Qualimetrix\Infrastructure\Console\Exhaustion\OutOfMemoryHint::register();
$used = memory_get_usage(true);
$limit = (int) ceil(($used + 2 * 1024 * 1024) / (1024 * 1024));
ini_set('memory_limit', $limit . 'M');
fwrite(STDOUT, "registered\n");
str_repeat('x', 4 * 1024 * 1024);
PHP;
        $result = $this->runChild($script);

        self::assertSame(4, $result['exitCode'], $result['stderr']);
        self::assertSame("registered\n", $result['stdout']);
        self::assertStringContainsString('Qualimetrix ran out of memory at ', $result['stderr']);
        self::assertMatchesRegularExpression('/memory_limit=\d+M/', $result['stderr']);
        self::assertStringContainsString('raise --memory-limit or memory_limit in qmx.yaml', $result['stderr']);
        self::assertStringNotContainsString('Fatal error', $result['stdout']);
    }

    #[Test]
    public function itLeavesAnUnrelatedFatalOutsideTheMemoryHint(): void
    {
        $result = $this->runChild(<<<'PHP'
require $argv[1];
\Qualimetrix\Infrastructure\Console\Exhaustion\OutOfMemoryHint::register();
undefined_function_for_oom_test();
PHP);

        self::assertNotSame(4, $result['exitCode']);
        self::assertStringNotContainsString('Qualimetrix ran out of memory', $result['stderr']);
        self::assertStringContainsString('undefined_function_for_oom_test', $result['stderr']);
        self::assertSame('', $result['stdout']);
    }

    #[Test]
    public function itPublishesAJsonEnvelopeAfterCapturingFatalAndReleasingTargets(): void
    {
        $result = $this->runChild(<<<'PHP'
require $argv[1];
$hint = \Qualimetrix\Infrastructure\Console\Exhaustion\OutOfMemoryHint::register();
$diagnostics = \Qualimetrix\Infrastructure\Console\Application\ConsoleDiagnostics::around($hint);
$hint->answerThrough($diagnostics->refusalPresenter, new \Symfony\Component\Console\Output\ConsoleOutput(), 'json');
$hint->limitSetBy(\Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationOrigin::of(\Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationSource::CommandLine, '--memory-limit'));
$remove = $hint->onExhaustion(static function (): void { fwrite(STDERR, 'removed callback'); });
$remove();
$hint->onExhaustion(static function (): void { trigger_error('release warning', E_USER_WARNING); });
$hint->onExhaustion(static function (): void { throw new LogicException('release failed'); });
$limit = (int) ceil((memory_get_usage(true) + 2 * 1024 * 1024) / (1024 * 1024));
ini_set('memory_limit', $limit . 'M');
str_repeat('x', 4 * 1024 * 1024);
PHP);

        self::assertSame(4, $result['exitCode'], $result['stderr']);
        $document = json_decode($result['stdout'], true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(4, $document['exit_code']);
        self::assertStringContainsString('--memory-limit', $document['error']);
        self::assertStringContainsString('release warning', $result['stderr']);
        self::assertStringNotContainsString('removed callback', $result['stderr']);
        self::assertStringNotContainsString('Fatal error', $result['stderr']);
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function appliedLimitSources(): iterable
    {
        yield 'command line' => ['cli', 'source=the command line', false];
        yield 'configuration file' => ['qmx.yaml', 'source=configuration file "qmx.yaml"', false];
        yield 'next run restores ini source' => ['cli', 'source=php.ini', true];
    }

    #[Test]
    #[DataProvider('appliedLimitSources')]
    public function itCarriesTheAppliedLimitSourceThroughTheControllerAndClearsItOnReset(string $source, string $expected, bool $reset): void
    {
        $script = <<<'PHP'
require $argv[1];
$hint = \Qualimetrix\Infrastructure\Console\Exhaustion\OutOfMemoryHint::register();
$controller = new \Qualimetrix\Infrastructure\Console\RuntimePolicy\RuntimeLimitsController($hint);
$document = \Qualimetrix\Tests\Analysis\Configuration\Support\LayeredDocument::of(
    [['source' => '__SOURCE__', 'values' => ['memory_limit' => '-1']]],
    \Qualimetrix\Core\Path\AbsolutePath::fromString('/project'),
);
$controller->apply(\Qualimetrix\Infrastructure\Console\RuntimePolicy\RuntimeLimits::fromResolvedValue($document->resolved()->get('memory_limit')));
if (__RESET__) {
    $controller->reset();
}
$limit = (int) ceil((memory_get_usage(true) + 2 * 1024 * 1024) / (1024 * 1024));
ini_set('memory_limit', $limit . 'M');
str_repeat('x', 4 * 1024 * 1024);
PHP;
        $result = $this->runChild(str_replace(['__SOURCE__', '__RESET__'], [$source, $reset ? 'true' : 'false'], $script));
        self::assertSame(4, $result['exitCode'], $result['stderr']);
        self::assertSame('', $result['stdout']);
        self::assertStringContainsString($expected, $result['stderr']);
        self::assertStringNotContainsString('Fatal error', $result['stderr']);
    }

    /** @return array{stdout: string, stderr: string, exitCode: int} */
    private function runChild(string $script): array
    {
        return ChildProcess::run([
            \PHP_BINARY,
            '-d',
            'xdebug.mode=off',
            '-r',
            $script,
            \dirname(__DIR__, 4) . '/vendor/autoload.php',
        ]);
    }
}
