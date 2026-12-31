<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Console\Unit\RunTarget;

use FilesystemIterator;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachLimit;
use Qualimetrix\Core\FileTarget\FileIdentity;
use Qualimetrix\Infrastructure\Console\Exhaustion\OutOfMemoryHint;
use Qualimetrix\Infrastructure\Console\Refusal\EnvironmentRefusal;
use Qualimetrix\Infrastructure\Console\Refusal\RefusalPresenter;
use Qualimetrix\Infrastructure\Console\RunTarget\RunTargets;
use Qualimetrix\Infrastructure\Console\RunTarget\RunTargetSession;
use Qualimetrix\Infrastructure\Console\Terminal\Diagnostics\ErrorStream;
use Qualimetrix\Infrastructure\Console\Terminal\ReportPublication\OutputHelper;
use Qualimetrix\Infrastructure\Logging\Contract\LoggerFactoryInterface;
use Qualimetrix\Infrastructure\Logging\LoggerFactory;
use Qualimetrix\Subprocess\ChildProcess;
use Qualimetrix\Tests\Infrastructure\Console\Support\SplitStreamConsoleOutput;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\StreamOutput;

require_once \dirname(__DIR__, 5) . '/scripts/subprocess/ChildProcess.php';

#[CoversClass(RunTargetSession::class)]
final class RunTargetSessionTest extends TestCase
{
    #[Test]
    public function itStopsLateWritesToObservedLogAndProfileInputs(): void
    {
        $root = sys_get_temp_dir() . '/late-inputs-' . bin2hex(random_bytes(8));
        mkdir($root, 0o700);
        $log = $root . '/log';
        $profile = $root . '/profile';
        file_put_contents($log, '');
        file_put_contents($profile, 'original');
        $factory = new LoggerFactory();
        $targets = new RunTargets($factory, OutOfMemoryHint::register());
        $presenter = new RefusalPresenter(new ErrorStream());
        $session = new RunTargetSession($targets, $presenter);
        $output = new SplitStreamConsoleOutput();
        try {
            $status = $session->run($output, 'json', static function () use ($output, $factory, $targets, $presenter, $log, $profile): int {
                $logger = $factory->create($output, $log, 'debug');
                $targets->judge('--log-file', $log);
                $targets->judge('--profile', $profile);
                $targets->claim(static fn(): null => null);
                $logger->info('before discovery');
                foreach ([$log, $profile] as $file) {
                    $stat = stat($file);
                    self::assertIsArray($stat);
                    $presenter->channels()->protectedFiles->observeInput($stat['dev'], $stat['ino']);
                }
                $logger->info('after discovery');
                $targets->write('--profile', 'must not publish');

                return 0;
            });
            self::assertSame(3, $status);
            self::assertStringContainsString('before discovery', (string) file_get_contents($log));
            self::assertStringNotContainsString('after discovery', (string) file_get_contents($log));
            self::assertSame('original', file_get_contents($profile));
        } finally {
            unlink($log);
            unlink($profile);
            rmdir($root);
        }
    }

    #[Test]
    public function itFreezesAnInterruptedLookupBeforeThePresenterCanRetryIt(): void
    {
        $file = tmpfile();
        self::assertIsResource($file);
        $output = new SplitStreamConsoleOutput();
        $output->setErrorOutput(new StreamOutput($file));
        $presenter = new RefusalPresenter(new ErrorStream());
        $channels = $presenter->beginInvocation();
        try {
            $protect = OutputHelper::inputProtection($output, $channels);
            $protect(static fn(): null => null);
            try {
                $protect(static fn(): never => throw new LogicException('discovery failed'));
                self::fail('Expected discovery failure');
            } catch (LogicException $failure) {
                $presenter->unhandled($output, 'json', $failure);
            }
            self::assertSame(0, ftell($file));
            self::assertFalse($channels->diagnosticsAllowed());
            self::assertStringContainsString('discovery failed', $output->standardOutputContent());
        } finally {
            $presenter->endInvocation();
            fclose($file);
        }
    }

    #[Test]
    public function itChecksTheBorrowedJsonStreamAgainstKnownInputs(): void
    {
        $file = tmpfile();
        self::assertIsResource($file);
        $stat = fstat($file);
        self::assertIsArray($stat);
        $identity = FileIdentity::fromStat($stat);
        $presenter = new RefusalPresenter(new ErrorStream());
        $channels = $presenter->beginInvocation();
        try {
            $protect = OutputHelper::inputProtection(new BufferedOutput(), $channels);
            $protect(static fn(?FileIdentity $id): ?string => $id?->sameAs($identity) === true ? 'source' : null);
            try {
                OutputHelper::writeJson(new StreamOutput($file), '{}', $channels);
                self::fail('Expected a refusal before the first byte');
            } catch (EnvironmentRefusal $failure) {
                self::assertTrue($failure->isAboutStandardOutput());
            }
            self::assertSame(0, ftell($file));
            self::assertFalse($channels->started);
            self::assertFalse($channels->envelopeAvailable());
        } finally {
            $channels->freeze();
            $presenter->endInvocation();
            fclose($file);
        }
    }

    #[Test]
    public function itLeavesNoBindingWhenTheInitialStreamObservationFails(): void
    {
        $hint = OutOfMemoryHint::register();
        $presenter = new RefusalPresenter(new ErrorStream());
        $session = new RunTargetSession(new RunTargets(new LoggerFactory(), $hint), $presenter);
        $file = tmpfile();
        self::assertIsResource($file);
        $broken = new class ($file) extends StreamOutput {
            public function getStream(): never
            {
                throw new LogicException('cannot borrow output');
            }
        };
        try {
            $session->run($broken, 'json', static fn(): int => 0);
            self::fail('The initial observation must fail.');
        } catch (LogicException $failure) {
            self::assertSame('cannot borrow output', $failure->getMessage());
        } finally {
            fclose($file);
        }

        for ($i = 0; $i < 2; ++$i) {
            $output = new BufferedOutput();
            self::assertSame(3, $session->run($output, 'json', static fn(): never => throw new InvalidArgumentException('bad input')));
            self::assertSame(3, json_decode($output->fetch(), true, flags: \JSON_THROW_ON_ERROR)['exit_code']);
        }
    }

    #[Test]
    public function itChecksAChangedErrorResourceBeforeIssuingProgressAndRetiresTheOldFrame(): void
    {
        $file = tmpfile();
        self::assertIsResource($file);
        $stat = fstat($file);
        self::assertIsArray($stat);
        $input = FileIdentity::fromStat($stat);
        $targets = new RunTargets(new LoggerFactory(), OutOfMemoryHint::register());
        $stream = new ErrorStream();
        $session = new RunTargetSession($targets, new RefusalPresenter($stream));
        try {
            foreach (['runtime', 'claimed'] as $phase) {
                $output = new SplitStreamConsoleOutput();
                $exit = $session->run($output, 'json', static function () use ($targets, $input, $file, $output, $stream, $phase): int {
                    $lookup = static fn(?FileIdentity $id): ?string => $id?->sameAs($input) === true ? 'document' : null;
                    $targets->protectInputs($lookup);
                    $frame = $stream->progressSection($output);
                    self::assertNotNull($frame);
                    $frame->overwrite('live');
                    $saved = $stream->writer($output);
                    $before = $output->errorOutputContent();
                    if ($phase === 'claimed') {
                        $targets->claim($lookup);
                    }
                    $output->setErrorOutput(new StreamOutput($file));
                    $saved->writeln('saved');
                    $stream->diagnostic('worker');
                    $frame->overwrite('stale');
                    self::assertNull($stream->progressSection($output));
                    $frame->clear();
                    $stream->write($output, 'late');
                    self::assertSame($before, $output->errorOutputContent());

                    return 0;
                });
                self::assertSame(0, $exit);
                self::assertSame(0, ftell($file));
            }
        } finally {
            fclose($file);
        }
    }

    #[Test]
    public function itRechecksTheAnswerWhenTheProducerChangesItsStream(): void
    {
        $file = tmpfile();
        self::assertIsResource($file);
        $stat = fstat($file);
        self::assertIsArray($stat);
        $identity = FileIdentity::fromStat($stat);
        $output = new class ($file) extends StreamOutput {
            public bool $changed = false;

            /** @param resource $input */
            public function __construct(private $input)
            {
                $memory = fopen('php://memory', 'w+b');
                if ($memory === false) {
                    throw new LogicException('Cannot open test output.');
                }
                parent::__construct($memory);
            }

            /** @return resource */
            public function getStream()
            {
                return $this->changed ? $this->input : parent::getStream();
            }
        };
        $targets = new RunTargets(new LoggerFactory(), OutOfMemoryHint::register());
        $session = new RunTargetSession($targets, new RefusalPresenter(new ErrorStream()));
        try {
            $exit = $session->run($output, 'json', static function () use ($targets, $output, $identity): int {
                $targets->reportOnStandardOutput();
                $targets->claim(static fn(?FileIdentity $id): ?string => $id?->sameAs($identity) === true ? 'document' : null);
                $producer = static function () use ($output): iterable {
                    $output->changed = true;
                    yield 'unsafe';
                };
                $targets->writeStandardOutput($output, $producer());

                return 0;
            });
            self::assertSame(3, $exit);
            self::assertSame(0, ftell($file));
        } finally {
            fclose($file);
        }
    }

    #[Test]
    public function itProtectsAnAnswerWhenDiagnosticsMoveOntoItDuringFinalization(): void
    {
        foreach (['refusal', 'prefix'] as $mode) {
            $hint = OutOfMemoryHint::register();
            $outer = new RefusalPresenter(new ErrorStream());
            $targets = new RunTargets(new LoggerFactory(), $hint);
            $session = new RunTargetSession($targets, new RefusalPresenter(new ErrorStream()));
            $output = new SplitStreamConsoleOutput(stderrDecorated: false);
            $hint->answerThrough($outer, $output, 'json');
            try {
                $exit = $session->run($output, 'json', static function () use ($targets, $output, $mode): never {
                    if ($mode === 'prefix') {
                        $targets->reportOnStandardOutput();
                        $targets->claim(static fn(): null => null);
                        $chunks = static function () use ($output): iterable {
                            yield 'prefix';
                            $output->setErrorOutput(new StreamOutput($output->getStream()));
                            throw new InvalidArgumentException('producer');
                        };
                        $targets->writeStandardOutput($output, $chunks());
                    }
                    throw new InvalidArgumentException('primary');
                });
                // After publication an untyped exception is an internal error.
                self::assertSame($mode === 'prefix' ? 5 : 3, $exit);
                $answer = $output->standardOutputContent();
                if ($mode === 'prefix') {
                    self::assertSame('prefix', $answer);
                } else {
                    self::assertSame(3, json_decode($answer, true, flags: \JSON_THROW_ON_ERROR)['exit_code']);
                }
                $output->setErrorOutput(new StreamOutput($output->getStream()));
                self::assertSame(5, $outer->unhandled($output, 'json', new LogicException('loader')));
                self::assertSame($answer, $output->standardOutputContent());
            } finally {
                $hint->unbind();
            }
        }
    }

    #[Test]
    public function itCommitsAnEmptyReportAcrossPresenters(): void
    {
        $hint = OutOfMemoryHint::register();
        $outer = new RefusalPresenter(new ErrorStream());
        $session = new RunTargetSession(new RunTargets(new LoggerFactory(), $hint), new RefusalPresenter(new ErrorStream()));
        $output = new BufferedOutput();
        $hint->answerThrough($outer, $output, 'json');
        try {
            self::assertSame(0, $session->run($output, 'json', static function () use ($session, $output): int {
                $targets = $session->targets();
                $targets->reportOnStandardOutput();
                $targets->claim(static fn(): null => null);
                $targets->writeStandardOutput($output, []);

                return 0;
            }));
            self::assertTrue($outer->channels()->started);
        } finally {
            $hint->unbind();
        }
    }

    #[Test]
    public function itClosesTheOuterAnswerBeforeAPartialSessionEnvelope(): void
    {
        $hint = OutOfMemoryHint::register();
        $outer = new RefusalPresenter(new ErrorStream());
        $session = new RunTargetSession(new RunTargets(new LoggerFactory(), $hint), new RefusalPresenter(new ErrorStream()));
        $output = new class extends BufferedOutput {
            protected function doWrite(string $message, bool $newline): void
            {
                parent::doWrite(substr($message, 0, 3), false);
                throw new LogicException('short envelope');
            }
        };
        $hint->answerThrough($outer, $output, 'json');
        try {
            try {
                $session->run($output, 'json', static fn(): never => throw new InvalidArgumentException('primary'));
                self::fail('The embedder must interrupt delivery.');
            } catch (LogicException $failure) {
                self::assertSame('short envelope', $failure->getMessage());
            }
            self::assertFalse($outer->channels()->envelopeAvailable());
            self::assertSame(5, $outer->unhandled($output, 'json', new LogicException('loader')));
            self::assertSame("{\n ", $output->fetch());
        } finally {
            $hint->unbind();
        }
    }

    #[Test]
    public function itClosesTheMergedFallbackOnlyWhenTheSectionWrites(): void
    {
        $stream = new ErrorStream();
        $output = new SplitStreamConsoleOutput();
        $output->setErrorOutput(new StreamOutput($output->getStream(), decorated: true));
        $channels = $stream->beginInvocation();
        try {
            $section = $stream->progressSection($output);
            self::assertNotNull($section);
            self::assertTrue($section->isDecorated());
            self::assertTrue($channels->envelopeAvailable());
            $section->writeln('progress');
            self::assertFalse($channels->envelopeAvailable());
            self::assertFalse($channels->started);
            self::assertTrue($channels->diagnosticsAllowed());
        } finally {
            $stream->endInvocation();
        }
    }

    #[Test]
    public function itReservesMergedOutputForTheDominantFailureUntilPublication(): void
    {
        foreach (['text', 'json'] as $format) {
            foreach (['cleanup', 'producer'] as $dominant) {
                foreach (['', 'partial'] as $prefix) {
                    $refusal = EnvironmentRefusal::aboutFile('input', 'read', 'refused');
                    $defect = new LogicException($dominant . ' defect');
                    $factory = self::createMock(LoggerFactoryInterface::class);
                    $factory->expects(self::once())->method('reset')->willThrowException($dominant === 'cleanup' ? $defect : $refusal);
                    $targets = new RunTargets($factory, OutOfMemoryHint::register());
                    $session = new RunTargetSession($targets, new RefusalPresenter(new ErrorStream()));
                    $output = new SplitStreamConsoleOutput(stderrDecorated: false);
                    $output->setErrorOutput(new StreamOutput($output->getStream()));
                    $exit = $session->run($output, $format, static function () use ($targets, $output, $prefix, $dominant, $defect, $refusal): int {
                        $targets->reportOnStandardOutput();
                        $targets->claim(static fn(): null => null);
                        $chunks = static function () use ($prefix, $dominant, $defect, $refusal): iterable {
                            yield $prefix;
                            throw $dominant === 'producer' ? $defect : $refusal;
                        };
                        $targets->writeStandardOutput($output, $chunks());

                        return 0;
                    });
                    self::assertSame(5, $exit);
                    $answer = $output->standardOutputContent();
                    if ($prefix !== '') {
                        self::assertSame($prefix, $answer);
                    } elseif ($format === 'json') {
                        self::assertSame($exit, json_decode($answer, true, flags: \JSON_THROW_ON_ERROR)['exit_code']);
                    } else {
                        self::assertStringContainsString($dominant . ' defect', $answer);
                    }
                }
            }
        }
    }

    /** @return iterable<string, array{string, bool, bool, int}> */
    public static function streamFailures(): iterable
    {
        yield 'before first byte' => ['', false, false, 3];
        yield 'second chunk' => ['prefix', false, false, 3];
        yield 'second chunk and cleanup' => ['prefix', false, true, 5];
        yield 'last byte then cleanup' => ['complete', true, true, 5];
        yield 'successful empty response then cleanup' => ['', true, true, 5];
    }

    #[Test]
    #[DataProvider('streamFailures')]
    public function itRoutesFailuresAroundTheFirstNonemptyChunk(string $bytes, bool $complete, bool $cleanup, int $status): void
    {
        $factory = self::createMock(LoggerFactoryInterface::class);
        $reset = $factory->expects(self::once())->method('reset');
        if ($cleanup) {
            $reset->willThrowException(new LogicException('cleanup defect'));
        }
        $targets = new RunTargets($factory, OutOfMemoryHint::register());
        $session = new RunTargetSession($targets, new RefusalPresenter(new ErrorStream()));
        $output = new SplitStreamConsoleOutput(stderrDecorated: false, verbosity: BufferedOutput::VERBOSITY_QUIET);
        $exit = $session->run($output, 'json', static function () use ($targets, $output, $bytes, $complete): int {
            $targets->reportOnStandardOutput();
            $targets->claim(static fn(): null => null);
            $chunks = static function () use ($bytes, $complete): iterable {
                yield '';
                yield $bytes;
                if (!$complete) {
                    throw EnvironmentRefusal::aboutFile('input', 'read', 'producer failed');
                }
            };
            $targets->writeStandardOutput($output, $chunks());

            return 0;
        });
        self::assertSame($status, $exit);
        if ($bytes === '' && !$complete) {
            self::assertSame(3, json_decode($output->standardOutputContent(), true, flags: \JSON_THROW_ON_ERROR)['exit_code']);
            self::assertSame('', $output->errorOutputContent());

            return;
        }
        self::assertSame($bytes, $output->standardOutputContent());
        if (!$complete) {
            self::assertStringContainsString('producer failed', $output->errorOutputContent());
        }
        if ($cleanup) {
            self::assertStringContainsString('cleanup defect', $output->errorOutputContent());
        }
    }

    #[Test]
    public function itNeverRetriesABrokenFirstWriteAndReopensTheNextInvocation(): void
    {
        $targets = new RunTargets(new LoggerFactory(), OutOfMemoryHint::register());
        $session = new RunTargetSession($targets, new RefusalPresenter(new ErrorStream()));
        $output = new class extends BufferedOutput {
            public int $calls = 0;

            protected function doWrite(string $message, bool $newline): void
            {
                ++$this->calls;
                throw new LogicException('first attempt failed');
            }
        };
        $exit = $session->run($output, 'json', static function () use ($targets, $output): int {
            $targets->reportOnStandardOutput();
            $targets->claim(static fn(): null => null);
            $targets->writeStandardOutput($output, ['one', 'two']);

            return 0;
        });
        self::assertSame(5, $exit);
        self::assertSame(1, $output->calls);
        $next = new BufferedOutput();
        self::assertSame(3, $session->run($next, 'json', static fn(): never => throw new InvalidArgumentException('next')));
        self::assertSame(3, json_decode($next->fetch(), true, flags: \JSON_THROW_ON_ERROR)['exit_code']);
    }

    #[Test]
    public function itPreservesTheOldReportUntilCommitAndNeverAppendsAFailureAfterCommit(): void
    {
        $directory = sys_get_temp_dir() . '/qmx-session-write-' . bin2hex(random_bytes(6));
        mkdir($directory);
        $report = $directory . '/report';
        file_put_contents($report, 'old');
        chmod($report, 0o640);
        $targets = new RunTargets(new LoggerFactory(), OutOfMemoryHint::register());
        $session = new RunTargetSession($targets, new RefusalPresenter(new ErrorStream()));
        try {
            foreach ([false, true] as $commit) {
                $output = new BufferedOutput();
                $exit = $session->run($output, 'json', static function () use ($targets, $report, $commit): never {
                    $targets->judge('--output', $report);
                    $targets->claim(static fn(): null => null);
                    $producer = static function () use ($commit, $report): iterable {
                        yield 'first';
                        self::assertSame('old', file_get_contents($report));
                        if (!$commit) {
                            throw new LogicException('producer');
                        }
                        yield 'second';
                    };
                    $targets->writeChunks('--output', $producer());
                    throw new LogicException('postcommit');
                });
                self::assertSame(5, $exit);
                self::assertSame($commit ? 'firstsecond' : 'old', file_get_contents($report));
                clearstatcache(true, $report);
                self::assertSame(0o640, fileperms($report) & 0o777);
                self::assertSame(['report'], array_values(array_diff((array) scandir($directory), ['.', '..'])));
                if ($commit) {
                    self::assertSame('', $output->fetch());
                } else {
                    self::assertSame('Internal error: producer', json_decode($output->fetch(), true, flags: \JSON_THROW_ON_ERROR)['error']);
                }
            }
        } finally {
            unlink($report);
            rmdir($directory);
        }
    }

    #[Test]
    public function itChecksLatchedCancellationAfterTheLastYieldAndDuringCleanup(): void
    {
        if (!\function_exists('pcntl_signal') || !\function_exists('posix_kill')) {
            self::markTestSkipped('Requires asynchronous signals.');
        }
        $script = <<<'PHP'
require $argv[1];
$factory = new class implements \Qualimetrix\Infrastructure\Logging\Contract\LoggerFactoryInterface {
    public bool $interrupt = false;
    public int $resets = 0;
    public function create(\Symfony\Component\Console\Output\OutputInterface $diagnostics, ?string $logFile, ?string $level): \Psr\Log\LoggerInterface
    {
        return new \Psr\Log\NullLogger();
    }
    public function attachFileTarget(\Qualimetrix\Core\FileTarget\Publication\HeldTarget $target, ?\Closure $canAppend = null): void {}
    public function settle(): void {}
    public function reset(): void
    {
        ++$this->resets;
        if ($this->interrupt) {
            posix_kill(getmypid(), SIGTERM);
            throw new LogicException('cleanup failed after interruption');
        }
    }
};
$targets = new \Qualimetrix\Infrastructure\Console\RunTarget\RunTargets($factory, \Qualimetrix\Infrastructure\Console\Exhaustion\OutOfMemoryHint::register());
$session = new \Qualimetrix\Infrastructure\Console\RunTarget\RunTargetSession(
    $targets,
    new \Qualimetrix\Infrastructure\Console\Refusal\RefusalPresenter(new \Qualimetrix\Infrastructure\Console\Terminal\Diagnostics\ErrorStream()),
);
$output = new \Symfony\Component\Console\Output\ConsoleOutput();
$output->setErrorOutput(new class extends \Symfony\Component\Console\Output\BufferedOutput {
    protected function doWrite(string $message, bool $newline): void
    {
        throw new LogicException('broken secondary diagnostic');
    }
});
foreach ([false, true] as $cleanup) {
    $factory->interrupt = $cleanup;
    $status = $session->run($output, 'json', static function () use ($targets, $cleanup): int {
        $targets->judge('--output', 'answer');
        $targets->claim(static fn(): null => null);
        $producer = static function () use ($cleanup): iterable {
            yield 'new';
            if (!$cleanup) {
                try {
                    posix_kill(getmypid(), SIGTERM);
                } catch (\Amp\CancelledException) {
                    // The signal remains latched at generator exhaustion.
                }
            }
        };
        $targets->writeChunks('--output', $producer());
        return 0;
    });
    echo json_encode([$status, file_get_contents('answer'), $factory->resets, pcntl_signal_get_handler(SIGTERM) === SIG_DFL]), "\n";
}
PHP;
        $directory = sys_get_temp_dir() . '/qmx-session-latch-' . bin2hex(random_bytes(6));
        mkdir($directory, 0o700);
        file_put_contents($directory . '/answer', 'old');
        try {
            $run = ChildProcess::run([\PHP_BINARY, '-r', $script, \dirname(__DIR__, 5) . '/vendor/autoload.php'], $directory);
            self::assertSame(0, $run['exitCode'], $run['stderr']);
            $expected = 128 + \SIGTERM;
            self::assertSame("[{$expected},\"old\",1,true]\n[{$expected},\"new\",2,true]\n", $run['stdout']);
        } finally {
            foreach (array_diff((array) scandir($directory), ['.', '..']) as $entry) {
                unlink($directory . '/' . $entry);
            }
            rmdir($directory);
        }
    }

    #[Test]
    public function itRestoresHandlersWhenTheFirstSignalInterruptsEntryToCleanup(): void
    {
        if (!\function_exists('pcntl_signal') || !\function_exists('posix_kill')) {
            self::markTestSkipped('Requires asynchronous signals.');
        }
        $script = <<<'PHP'
use Qualimetrix\Infrastructure\Console\RunTarget\RunTargets;
use Qualimetrix\Infrastructure\Console\RunTarget\RunTargetSession;
use Qualimetrix\Infrastructure\Console\Exhaustion\OutOfMemoryHint;
use Qualimetrix\Infrastructure\Console\Refusal\RefusalPresenter;
use Qualimetrix\Infrastructure\Console\Terminal\Diagnostics\ErrorStream;
use Qualimetrix\Infrastructure\Logging\LoggerFactory;
use Symfony\Component\Console\Output\ConsoleOutput;

$loader = require $argv[1];
// The transition has no external calls before deferral. Inject only in this child.
$source = file_get_contents($loader->findFile(RunTargets::class));
$entry = '$this->claims->beginCleanup($operation);';
$source = str_replace($entry, 'if ($operation === null) { posix_kill(getmypid(), $GLOBALS["signal"]); } ' . $entry, $source, $count);
if ($count !== 1) {
    throw new LogicException('Missing cleanup transition');
}
file_put_contents('RunTargets.php', $source);
require 'RunTargets.php';
$targets = new RunTargets(new LoggerFactory(), OutOfMemoryHint::register());
$session = new RunTargetSession($targets, new RefusalPresenter(new ErrorStream()));
$runs = 0;
foreach ([SIGINT, SIGTERM] as $signal) {
    $status = $session->run(new ConsoleOutput(), 'json', static function () use ($targets, &$runs): int {
        ++$runs;
        $targets->judge('--output', 'answer');
        $targets->claim(static fn(): null => null);
        $targets->writeChunks('--output', ['new']);
        return 0;
    });
    echo json_encode([$status, $runs, file_get_contents('answer'), pcntl_signal_get_handler(SIGINT) === SIG_DFL, pcntl_signal_get_handler(SIGTERM) === SIG_DFL]), "\n";
}
PHP;
        $directory = sys_get_temp_dir() . '/qmx-session-transition-' . bin2hex(random_bytes(6));
        mkdir($directory, 0o700);
        try {
            $run = ChildProcess::run([\PHP_BINARY, '-r', $script, \dirname(__DIR__, 5) . '/vendor/autoload.php'], $directory);
            self::assertSame(0, $run['exitCode'], $run['stderr']);
            self::assertSame("[130,1,\"new\",true,true]\n[143,2,\"new\",true,true]\n", $run['stdout']);
        } finally {
            foreach (array_diff((array) scandir($directory), ['.', '..']) as $entry) {
                unlink($directory . '/' . $entry);
            }
            rmdir($directory);
        }
    }

    /** @return iterable<string, array{int, bool}> */
    public static function interruptionSignals(): iterable
    {
        yield 'sequential SIGTERM' => [\SIGTERM, false];
        yield 'sequential SIGINT' => [\SIGINT, false];
        yield 'Amp SIGTERM' => [\SIGTERM, true];
        yield 'Amp SIGINT' => [\SIGINT, true];
    }

    #[Test]
    #[DataProvider('interruptionSignals')]
    public function itRemovesAnUnpublishedReportOnSignal(int $signal, bool $await): void
    {
        if (!\function_exists('pcntl_signal')) {
            self::markTestSkipped('Signals are unavailable on this host.');
        }
        $directory = sys_get_temp_dir() . '/qmx-session-signal-' . bin2hex(random_bytes(6));
        mkdir($directory);
        $target = $directory . '/report.json';
        $autoload = \dirname(__DIR__, 5) . '/vendor/autoload.php';
        $script = <<<'PHP'
require $argv[1];
$targets = new \Qualimetrix\Infrastructure\Console\RunTarget\RunTargets(
    new \Qualimetrix\Infrastructure\Logging\LoggerFactory(),
    \Qualimetrix\Infrastructure\Console\Exhaustion\OutOfMemoryHint::register(),
);
$session = new \Qualimetrix\Infrastructure\Console\RunTarget\RunTargetSession(
    $targets,
    new \Qualimetrix\Infrastructure\Console\Refusal\RefusalPresenter(
        new \Qualimetrix\Infrastructure\Console\Terminal\Diagnostics\ErrorStream(),
    ),
);
$exit = $session->run(new \Symfony\Component\Console\Output\BufferedOutput(), 'json', static function () use ($targets, $argv): int {
    $targets->judge('--output', $argv[2]);
    $targets->claim(static fn(): null => null);
    fwrite(STDOUT, "READY\n");
    fflush(STDOUT);
    if ($argv[3] === 'amp') {
        \Amp\delay(10);
    } else {
        sleep(10);
    }

    $targets->write('--output', 'complete');

    return 0;
});
exit($exit);
PHP;
        $process = proc_open([\PHP_BINARY, '-r', $script, $autoload, $target, $await ? 'amp' : 'sequential'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        fclose($pipes[0]);
        stream_set_timeout($pipes[1], 3);
        try {
            self::assertSame("READY\n", fgets($pipes[1]));
            self::assertTrue(proc_terminate($process, $signal));
            $exit = proc_close($process);
            self::assertContains($exit, [128 + $signal, $signal]);
            self::assertFileDoesNotExist($target);
            self::assertSame([], array_values(array_diff((array) scandir($directory), ['.', '..'])));
        } finally {
            if (\is_resource($process)) {
                proc_terminate($process);
                proc_close($process);
            }
            if (\is_resource($pipes[1])) {
                fclose($pipes[1]);
            }
            if (\is_resource($pipes[2])) {
                fclose($pipes[2]);
            }
            if (is_file($target)) {
                unlink($target);
            }
            foreach (array_diff((array) scandir($directory), ['.', '..']) as $entry) {
                unlink($directory . '/' . $entry);
            }
            rmdir($directory);
        }
    }

    /** @return iterable<string, array{int, bool}> */
    public static function workerSignals(): iterable
    {
        yield 'worker SIGTERM staged' => [\SIGTERM, true];
        yield 'worker SIGINT staged' => [\SIGINT, true];
        yield 'worker SIGTERM stdout' => [\SIGTERM, false];
        yield 'worker SIGINT stdout' => [\SIGINT, false];
    }

    #[Test]
    #[DataProvider('workerSignals')]
    public function itDoesNotPublishAfterARealAmpWorkerWasInterrupted(int $signal, bool $staged): void
    {
        if (!\function_exists('proc_open') || !\extension_loaded('posix')) {
            self::markTestSkipped('Process workers are unavailable on this host.');
        }
        $directory = sys_get_temp_dir() . '/qmx-session-worker-' . bin2hex(random_bytes(6));
        mkdir($directory);
        mkdir($directory . '/tmp');
        file_put_contents($directory . '/SourceA.php', '<?php final class SourceA {}');
        file_put_contents($directory . '/SourceB.php', '<?php final class SourceB {}');
        $target = $directory . '/report.json';
        $readyA = $directory . '/SourceA.php.ready';
        $readyB = $directory . '/SourceB.php.ready';
        file_put_contents($target, 'OLD');
        $autoload = \dirname(__DIR__, 5) . '/vendor/autoload.php';
        $script = <<<'PHP'
require $argv[1];
$factory = new \Qualimetrix\Infrastructure\Parallel\FileProcessingTaskFactory(
    new \Qualimetrix\Analysis\Evidence\Cohesion\Runtime\LcomCollectionConfigurationStore(),
    new \Qualimetrix\Analysis\Finding\RuleConfiguration\OptionForms\RuleOptionDocumentForms(),
    \Qualimetrix\Analysis\Evidence\DependencyModel\Extraction\DependencyVisitor::class,
    [\Qualimetrix\Tests\Infrastructure\Console\Unit\RunTarget\SignalWorkerCollector::class],
);
$strategy = new \Qualimetrix\Infrastructure\Parallel\Strategy\AmphpParallelStrategy($factory, new \Qualimetrix\Infrastructure\Parallel\Strategy\SequentialStrategy(new \Qualimetrix\Infrastructure\Profiler\ProfileSession()), new \Qualimetrix\Infrastructure\Profiler\ProfileSession(), new \Qualimetrix\Infrastructure\Console\Terminal\Diagnostics\ErrorStream(), new \Psr\Log\NullLogger(), cooperatively: \Qualimetrix\Infrastructure\Console\Publication\StagedSignalGuard::cooperatively(...));
$strategy->setMinFilesForParallel(1);
$strategy->setWorkerCount(2);
$strategy->setProjectRoot(\Qualimetrix\Core\Path\AbsolutePath::fromString($argv[3]));
$targets = new \Qualimetrix\Infrastructure\Console\RunTarget\RunTargets(new \Qualimetrix\Infrastructure\Logging\LoggerFactory(), \Qualimetrix\Infrastructure\Console\Exhaustion\OutOfMemoryHint::register());
$session = new \Qualimetrix\Infrastructure\Console\RunTarget\RunTargetSession(
    $targets,
    new \Qualimetrix\Infrastructure\Console\Refusal\RefusalPresenter(new \Qualimetrix\Infrastructure\Console\Terminal\Diagnostics\ErrorStream()),
);
$exit = $session->run(new \Symfony\Component\Console\Output\BufferedOutput(), 'json', static function () use ($targets, $strategy, $argv): int {
    if ($argv[4] === 'staged') {
        $targets->judge('--output', $argv[2]);
    }
    $targets->claim(static fn(): null => null);
    $strategy->execute(
        [new \SplFileInfo($argv[3] . '/SourceA.php'), new \SplFileInfo($argv[3] . '/SourceB.php')],
        static fn(): never => throw new \LogicException('Parallel execution must not use the fallback.'),
    );
    if ($argv[4] === 'staged') {
        $targets->write('--output', 'NEW');
    }

    return 0;
});
exit($exit);
PHP;
        $process = proc_open([\PHP_BINARY, '-d', 'sys_temp_dir=' . $directory . '/tmp', '-r', $script, $autoload, $target, $directory, $staged ? 'staged' : 'stdout'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        fclose($pipes[0]);
        try {
            stream_set_blocking($pipes[2], false);
            $deadline = microtime(true) + 6;
            while ((!is_file($readyA) || !is_file($readyB)) && microtime(true) < $deadline) {
                usleep(10_000);
            }
            self::assertFileExists($readyA);
            self::assertFileExists($readyB);
            $startupDirectories = glob($directory . '/tmp/qmx-worker-start-*');
            self::assertIsArray($startupDirectories);
            self::assertCount(1, $startupDirectories);
            $workerA = (int) file_get_contents($readyA);
            $workerB = (int) file_get_contents($readyB);
            self::assertGreaterThan(0, $workerA);
            self::assertGreaterThan(0, $workerB);
            self::assertNotSame($workerA, $workerB);
            self::assertNotSame(proc_get_status($process)['pid'], $workerA);
            self::assertNotSame(proc_get_status($process)['pid'], $workerB);
            self::assertTrue(proc_terminate($process, $signal));
            $deadline = microtime(true) + 2;
            $status = proc_get_status($process);
            do {
                if (!$status['running'] && (!\function_exists('posix_kill') || (!posix_kill($workerA, 0) && !posix_kill($workerB, 0)))) {
                    break;
                }
                usleep(10_000);
                if ($status['running']) {
                    $status = proc_get_status($process);
                }
            } while (microtime(true) < $deadline);
            self::assertFalse($status['running'], 'The interrupted worker run waited for unreleased workers.');
            self::assertSame([], glob($directory . '/tmp/qmx-worker-start-*'));
            if (\function_exists('posix_kill')) {
                self::assertFalse(posix_kill($workerA, 0), 'The first interrupted worker remains alive.');
                self::assertFalse(posix_kill($workerB, 0), 'The second interrupted worker remains alive.');
            }
            self::assertSame('OLD', file_get_contents($target));
            self::assertSame(['SourceA.php', 'SourceA.php.ready', 'SourceB.php', 'SourceB.php.ready', 'report.json', 'tmp'], array_values(array_diff((array) scandir($directory), ['.', '..'])));
            self::assertSame(128 + $signal, $status['exitcode'], stream_get_contents($pipes[2]));
        } finally {
            file_put_contents($directory . '/release-workers', 'released');
            if (\is_resource($process)) {
                proc_terminate($process);
                proc_close($process);
            }
            foreach ($pipes as $pipe) {
                if (\is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($entries as $entry) {
                $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            }
            rmdir($directory);
        }
    }

    #[Test]
    public function itKeepsTerminalDiagnosticsFreeOfALaterCleanupEnvelope(): void
    {
        $factory = self::createMock(LoggerFactoryInterface::class);
        $factory->expects(self::once())->method('reset')->willThrowException(new LogicException('cleanup failed'));
        $stream = new ErrorStream();
        $targets = new RunTargets($factory, OutOfMemoryHint::register());
        $session = new RunTargetSession($targets, new RefusalPresenter($stream));
        $output = new SplitStreamConsoleOutput(stderrDecorated: false);
        $output->setErrorOutput(new StreamOutput($output->getStream()));
        $exit = $session->run($output, 'json', static function () use ($targets, $stream, $output): int {
            $targets->reportOnStandardOutput();
            $targets->claim(static fn(): null => null);
            $stream->channels()->beginTerminalFailure();
            $stream->write($output, 'Analysis incomplete');
            return 4;
        });
        self::assertSame(5, $exit);
        $bytes = $output->standardOutputContent();
        self::assertStringContainsString('Analysis incomplete', $bytes);
        self::assertStringContainsString('cleanup failed', $bytes);
        self::assertStringNotContainsString('"exit_code"', $bytes);
    }

    #[Test]
    public function itProtectsThePublishedInodeFromLiveDiagnosticRedirection(): void
    {
        $path = sys_get_temp_dir() . '/report-' . bin2hex(random_bytes(8));
        $stream = new ErrorStream();
        $targets = new RunTargets(new LoggerFactory(), OutOfMemoryHint::register());
        $session = new RunTargetSession($targets, new RefusalPresenter($stream));
        try {
            foreach (['{}', '[]'] as $document) {
                $output = new SplitStreamConsoleOutput(stderrDecorated: false);
                $exit = $session->run($output, 'json', static function () use ($targets, $path, $stream, $output, $document): int {
                    $targets->judge('--output', $path);
                    $targets->claim(static fn(): null => null);
                    $targets->write('--output', $document);
                    $stream->write($output, 'independent');
                    self::assertStringContainsString('independent', $output->errorOutputContent());
                    $handle = fopen($path, 'ab');
                    self::assertIsResource($handle);
                    try {
                        $output->setErrorOutput(new StreamOutput($handle));
                        $stream->write($output, 'late diagnostic');
                    } finally {
                        fclose($handle);
                    }
                    return 0;
                });
                self::assertSame(0, $exit);
                self::assertSame($document, file_get_contents($path));
            }
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    #[Test]
    public function itCannotSplitOneDocumentAcrossTwoWritableStreams(): void
    {
        $first = tmpfile();
        $next = tmpfile();
        self::assertIsResource($first);
        self::assertIsResource($next);
        $output = new class ($first) extends StreamOutput {
            /** @var resource|null */
            public mixed $next = null;

            /** @return resource */
            public function getStream()
            {
                return $this->next ?? parent::getStream();
            }
        };
        $targets = new RunTargets(new LoggerFactory(), OutOfMemoryHint::register());
        $session = new RunTargetSession($targets, new RefusalPresenter(new ErrorStream()));
        try {
            $exit = $session->run($output, 'json', static function () use ($targets, $output, $next): int {
                $targets->reportOnStandardOutput();
                $targets->claim(static fn(): null => null);
                $chunks = static function () use ($output, $next): iterable {
                    yield '{';
                    $output->next = $next;
                    yield '}';
                };
                $targets->writeStandardOutput($output, $chunks());
                return 0;
            });
            self::assertSame(3, $exit);
            self::assertSame(1, ftell($first));
            self::assertSame(0, ftell($next));
        } finally {
            fclose($first);
            fclose($next);
        }
    }

    #[Test]
    public function itKeepsEquivalentFileBackedDiagnosticsAfterReleasingTheSourceLookup(): void
    {
        $file = tmpfile();
        self::assertIsResource($file);
        $output = new SplitStreamConsoleOutput(stderrDecorated: false);
        $output->setErrorOutput(new StreamOutput($file, decorated: false));
        $hint = OutOfMemoryHint::register();
        $stream = new ErrorStream();
        $outer = new RefusalPresenter($stream);
        $targets = new RunTargets(new LoggerFactory(), $hint);
        $session = new RunTargetSession($targets, new RefusalPresenter($stream));
        $hint->answerThrough($outer, $output, 'json');
        $reads = 0;
        try {
            $exit = $session->run($output, 'json', static function () use ($targets, $output, &$reads): int {
                $targets->reportOnStandardOutput();
                $targets->claim(static function () use (&$reads): null {
                    ++$reads;
                    return null;
                });
                $targets->writeStandardOutput($output, ['{}']);
                return 0;
            });
            self::assertSame(0, $exit);
            $before = $reads;
            self::assertGreaterThan(0, $before);
            self::assertSame(5, $outer->unhandled($output, 'json', new LogicException('loader failed')));
            self::assertSame($before, $reads);
            self::assertSame('{}', $output->standardOutputContent());
            rewind($file);
            self::assertStringContainsString('loader failed', (string) stream_get_contents($file));
        } finally {
            $hint->unbind();
            fclose($file);
        }
    }

    #[Test]
    public function itProtectsHeldDocumentsAfterTheOriginalDescriptorCloses(): void
    {
        foreach (['--output', '--profile'] as $subject) {
            $path = tempnam(sys_get_temp_dir(), 'late-held-');
            self::assertIsString($path);
            $stream = fopen($path, 'ab');
            self::assertIsResource($stream);
            try {
                $stat = fstat($stream);
                self::assertIsArray($stat);
                $id = FileIdentity::fromStat($stat);
                $fd = 3;
                for (; $fd < 256; ++$fd) {
                    if (\Qualimetrix\Infrastructure\Console\Publication\ProcessStreams::identity($fd)?->sameAs($id) === true) {
                        break;
                    }
                }
                self::assertLessThan(256, $fd);
                $targets = new RunTargets(new LoggerFactory(), OutOfMemoryHint::register());
                $presenter = new RefusalPresenter(new ErrorStream());
                $session = new RunTargetSession($targets, $presenter);
                $exit = $session->run(new BufferedOutput(), 'json', static function () use ($targets, $presenter, $subject, $fd, $stream, $id): int {
                    $targets->judge($subject, 'php://fd/' . $fd);
                    $targets->claim(static fn(): null => null);
                    fclose($stream);
                    $producer = static function () use ($presenter, $id): iterable {
                        yield 'prefix';
                        $presenter->channels()->protectedFiles->observeInput($id->device, $id->inode);
                        yield 'blocked';
                    };
                    $targets->writeChunks($subject, $producer());
                    return 0;
                });
                self::assertSame(3, $exit);
                self::assertSame('prefix', file_get_contents($path));
            } finally {
                if (\is_resource($stream)) {
                    fclose($stream);
                }
                unlink($path);
            }
        }
    }

    #[Test]
    public function itRechecksTheOriginalDestinationAfterTheFinalYield(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'late-prepared-');
        self::assertIsString($path);
        file_put_contents($path, 'original');
        try {
            $stat = stat($path);
            self::assertIsArray($stat);
            $targets = new RunTargets(new LoggerFactory(), OutOfMemoryHint::register());
            $presenter = new RefusalPresenter(new ErrorStream());
            $session = new RunTargetSession($targets, $presenter);
            $exit = $session->run(new BufferedOutput(), 'json', static function () use ($targets, $presenter, $path, $stat): int {
                $targets->judge('--output', $path);
                $targets->claim(static fn(): null => null);
                $producer = static function () use ($presenter, $stat): iterable {
                    yield 'replacement';
                    $presenter->channels()->protectedFiles->observeInput($stat['dev'], $stat['ino']);
                };
                $targets->writeChunks('--output', $producer());
                return 0;
            });
            self::assertSame(3, $exit);
            self::assertSame('original', file_get_contents($path));
        } finally {
            unlink($path);
        }
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\TestWith([false, 3])]
    #[\PHPUnit\Framework\Attributes\TestWith([true, 3])]
    #[\PHPUnit\Framework\Attributes\TestWith([false, 5])]
    #[\PHPUnit\Framework\Attributes\TestWith([true, 5])]
    public function itKeepsThePrimaryFailureWhenTheLogBecomesAnInput(bool $merged, int $expected): void
    {
        $path = tempnam(sys_get_temp_dir(), 'late-log-');
        self::assertIsString($path);
        try {
            $stat = stat($path);
            self::assertIsArray($stat);
            $factory = new LoggerFactory();
            $targets = new RunTargets($factory, OutOfMemoryHint::register());
            $presenter = new RefusalPresenter(new ErrorStream());
            $session = new RunTargetSession($targets, $presenter);
            $output = new SplitStreamConsoleOutput();
            if ($merged) {
                $output->setErrorOutput(new StreamOutput($output->getStream()));
            }
            $exit = $session->run($output, 'json', static function () use ($targets, $factory, $output, $presenter, $path, $stat, $expected): never {
                $targets->reportOnStandardOutput();
                $logger = $factory->create($output, $path, 'debug');
                $targets->judge('--log-file', $path);
                $targets->claim(static fn(): null => null);
                $presenter->channels()->protectedFiles->observeInput($stat['dev'], $stat['ino']);
                $logger->debug('blocked');
                if ($expected === 5) {
                    throw new LogicException('primary defect');
                }
                throw EnvironmentRefusal::aboutFile('source', 'read', 'primary refusal');
            });
            self::assertSame($expected, $exit);
            $envelope = json_decode($output->standardOutputContent(), true, flags: \JSON_THROW_ON_ERROR);
            self::assertSame($expected, $envelope['exit_code']);
            self::assertStringContainsString($expected === 5 ? 'primary defect' : 'primary refusal', $envelope['error']);
            if (!$merged) {
                self::assertStringContainsString('observed input', $output->errorOutputContent());
            }
            self::assertSame('', file_get_contents($path));
        } finally {
            unlink($path);
        }
    }

    #[Test]
    public function itKeepsReachExhaustionInTheJsonEnvelopeWhenLoggerCleanupFails(): void
    {
        $factory = self::createMock(LoggerFactoryInterface::class);
        $factory->expects(self::once())->method('reset')->willThrowException(new LogicException('logger reset failed'));
        $session = new RunTargetSession(new RunTargets($factory, OutOfMemoryHint::register()), new RefusalPresenter(new ErrorStream()));
        $output = new SplitStreamConsoleOutput(stderrDecorated: false);
        $exit = $session->run($output, 'json', static fn(): never => throw new ReachLimit('output_bytes', 42));

        self::assertSame(4, $exit);
        $envelope = json_decode($output->standardOutputContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(4, $envelope['exit_code']);
        self::assertStringContainsString('architecture.max_reach_output_bytes', $envelope['error']);
        self::assertStringContainsString('logger reset failed', $output->errorOutputContent());
    }

    #[Test]
    public function itClassifiesAnUnexpectedCleanupArgumentFailureAsInternal(): void
    {
        $factory = self::createMock(LoggerFactoryInterface::class);
        $factory->expects(self::once())
            ->method('reset')
            ->willThrowException(new InvalidArgumentException('logger reset failed'));
        $session = new RunTargetSession(new RunTargets($factory, \Qualimetrix\Infrastructure\Console\Exhaustion\OutOfMemoryHint::register()), new RefusalPresenter(new ErrorStream()));
        $output = new BufferedOutput();

        $exit = $session->run($output, 'json', static fn(): int => 0);

        self::assertSame(5, $exit);
        /** @var array{error: string, exit_code: int} $envelope */
        $envelope = json_decode($output->fetch(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(5, $envelope['exit_code']);
        self::assertStringContainsString('Internal error:', $envelope['error']);
        self::assertStringContainsString('logger reset failed', $envelope['error']);
    }
}
