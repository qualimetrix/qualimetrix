<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Console\Unit\RunTarget;

use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\RefusalInterface;
use Qualimetrix\Core\FileTarget\FileIdentity;
use Qualimetrix\Core\FileTarget\FileTargetFailure;
use Qualimetrix\Infrastructure\Console\Exhaustion\OutOfMemoryHint;
use Qualimetrix\Infrastructure\Console\Refusal\EnvironmentRefusal;
use Qualimetrix\Infrastructure\Console\Refusal\RefusalPresenter;
use Qualimetrix\Infrastructure\Console\RunTarget\ClaimedTargets;
use Qualimetrix\Infrastructure\Console\RunTarget\RunTargets;
use Qualimetrix\Infrastructure\Console\RunTarget\RunTargetSession;
use Qualimetrix\Infrastructure\Console\RunTarget\TargetAccess;
use Qualimetrix\Infrastructure\Console\RunTarget\TargetCollisions;
use Qualimetrix\Infrastructure\Console\Terminal\Diagnostics\ErrorStream;
use Qualimetrix\Infrastructure\Logging\Contract\LoggerFactoryInterface;
use Qualimetrix\Infrastructure\Logging\LoggerFactory;
use Qualimetrix\Subprocess\ChildProcess;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\StreamOutput;

require_once \dirname(__DIR__, 5) . '/scripts/subprocess/ChildProcess.php';

#[CoversClass(RunTargets::class)]
final class RunTargetsTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/qmx-run-targets-' . bin2hex(random_bytes(6));
        mkdir($this->directory, 0o700);
    }

    protected function tearDown(): void
    {
        self::remove($this->directory);
    }

    #[Test]
    public function itListsUnescapedExposureWarningsInTargetAndPathOrderBeforeClaim(): void
    {
        $outer = $this->directory . '/<info>outer';
        $inner = $outer . '/inner';
        mkdir($inner, 0o700, true);
        file_put_contents($inner . '/profile.json', 'profile');
        file_put_contents($outer . '/report.json', 'report');
        chmod($outer, 0o777);
        chmod($inner, 0o777);
        $targets = self::targets();
        $targets->judge('--profile', $inner . '/profile.json');
        $targets->judge('--output', $outer . '/report.json');

        $first = realpath($outer);
        $second = realpath($inner);
        self::assertIsString($first);
        self::assertIsString($second);
        // A shared temporary root can contribute warnings before our own directories.
        $local = array_filter($targets->exposureWarnings(), static fn(string $line): bool => str_contains($line, " passes through {$first}"));
        self::assertSame([
            "File target {$inner}/profile.json (--profile) passes through {$first}, which can be changed by others.",
            "File target {$inner}/profile.json (--profile) passes through {$second}, which can be changed by others.",
            "File target {$outer}/report.json (--output) passes through {$first}, which can be changed by others.",
        ], array_values($local));
        self::assertSame('profile', file_get_contents($inner . '/profile.json'));
        self::assertSame('report', file_get_contents($outer . '/report.json'));
    }

    #[Test]
    public function itReplacesAnExistingNameWithoutChangingItsModeOrHardLink(): void
    {
        $target = $this->directory . '/report.json';
        file_put_contents($target, 'old and longer');
        chmod($target, 0o600);
        link($target, $this->directory . '/second.json');
        $inode = fileinode($target);

        $targets = self::targets();
        $targets->judge('--output', $target);
        $targets->claim(static fn(): null => null);
        self::assertSame('old and longer', file_get_contents($target));
        $targets->write('--output', 'new');
        $targets->abandon();

        clearstatcache();
        self::assertNotSame($inode, fileinode($target));
        self::assertSame(0o600, fileperms($target) & 0o777);
        self::assertSame('new', file_get_contents($target));
        self::assertSame('old and longer', file_get_contents($this->directory . '/second.json'));
        self::assertSame(['report.json', 'second.json'], $this->entries());
    }

    #[Test]
    public function itKeepsAnAbsentReportNameUnpublishedUntilCompleteWrite(): void
    {
        $target = $this->directory . '/late-report.json';
        $targets = self::targets();
        $targets->judge('--output', $target);
        $targets->claim(static fn(): null => null);

        try {
            self::assertFileDoesNotExist($target, 'A claimed report must stay private before analysis finishes.');
            $targets->write('--output', 'complete bytes');
            self::assertSame('complete bytes', file_get_contents($target));
        } finally {
            $targets->abandon();
        }
    }

    #[Test]
    public function itPublishesAReportWithoutChangingItsExistingHardLink(): void
    {
        $target = $this->directory . '/late-existing.json';
        $other = $this->directory . '/other-link.json';
        file_put_contents($target, 'old bytes');
        link($target, $other);
        $oldInode = fileinode($target);
        $targets = self::targets();
        $targets->judge('--output', $target);
        $targets->claim(static fn(): null => null);

        try {
            self::assertSame('old bytes', file_get_contents($target));
            self::assertSame('old bytes', file_get_contents($other));
            $targets->write('--output', 'complete replacement');
            clearstatcache(true, $target);
            self::assertNotSame($oldInode, fileinode($target));
            self::assertSame('complete replacement', file_get_contents($target));
            self::assertSame('old bytes', file_get_contents($other));
        } finally {
            $targets->abandon();
        }
    }

    #[Test]
    public function itCreatesOnlyTheRequestedNameAndRemovesAnUnwrittenClaim(): void
    {
        $target = $this->directory . '/new.json';
        $targets = self::targets();
        $targets->judge('--output', $target);
        $targets->claim(static fn(): null => null);
        try {
            self::assertFileDoesNotExist($target);
            self::assertCount(1, $this->entries());
        } finally {
            $targets->abandon();
        }
        self::assertSame([], $this->entries());

        $targets->judge('--output', $target);
        $targets->claim(static fn(): null => null);
        $targets->write('--output', 'complete');
        $targets->abandon();
        self::assertSame('complete', file_get_contents($target));
        self::assertSame(['new.json'], $this->entries());
    }

    #[Test]
    public function itReleasesBothKindsOfClaimAfterRepeatedPreparationFailures(): void
    {
        $targets = self::targets();
        $output = $this->directory . '/report';
        $profile = $this->directory . '/profile';
        for ($attempt = 0; $attempt < 2; ++$attempt) {
            $targets->judge('--output', $output);
            $targets->judge('--log-file', $this->directory . '/log');
            $targets->judge('--profile', $profile);
            file_put_contents($profile, 'appeared');
            try {
                $targets->claim(static fn(): null => null);
                self::fail('A new profile must invalidate the last judgement.');
            } catch (EnvironmentRefusal $failure) {
                self::assertStringContainsString('--profile: target changed before preparation', $failure->getMessage());
            }
            self::assertSame(['profile'], $this->entries());
            self::assertSame('appeared', file_get_contents($profile));
            unlink($profile);
        }

        $targets->judge('--output', $output);
        $targets->claim(static fn(): null => null);
        try {
            $targets->write('--output', 'reused');
        } finally {
            $targets->abandon();
        }
        self::assertSame('reused', file_get_contents($output));
        self::assertSame(['report'], $this->entries());
    }

    #[Test]
    public function itCannotPublishAfterCatchingALogAttachmentFailureInsideTheSession(): void
    {
        $factory = self::createMock(LoggerFactoryInterface::class);
        $factory->expects(self::once())->method('attachFileTarget')->willThrowException(new LogicException('attachment failed'));
        $targets = new RunTargets($factory, OutOfMemoryHint::register());
        $session = new RunTargetSession($targets, new RefusalPresenter(new ErrorStream()));
        $output = new BufferedOutput();
        $exit = $session->run($output, null, function () use ($targets, $output): int {
            $targets->judge('--profile', $this->directory . '/profile');
            $targets->judge('--log-file', $this->directory . '/log');
            $targets->reportOnStandardOutput();
            try {
                $targets->claim(static fn(): null => null);
                self::fail('Log attachment must fail.');
            } catch (LogicException $failure) {
                self::assertSame('attachment failed', $failure->getMessage());
            }
            foreach ([
                static fn() => $targets->writeStandardOutput($output, ['unsafe']),
                static fn() => $targets->write('--profile', 'unsafe'),
            ] as $publish) {
                try {
                    $publish();
                    self::fail('A failed claim allowed publication.');
                } catch (LogicException $failure) {
                    self::assertStringContainsString('live claim', $failure->getMessage());
                }
            }

            return 0;
        });
        self::assertSame(0, $exit);
        self::assertSame([], $this->entries());
        self::assertSame('', $output->fetch());
        self::assertSame(0, $session->run($output, null, static function () use ($targets, $output): int {
            $targets->reportOnStandardOutput();
            $targets->claim(static fn(): null => null);
            $targets->writeStandardOutput($output, ['next']);

            return 0;
        }));
        self::assertSame('next', $output->fetch());
    }

    #[Test]
    public function itPreservesTheFirstReleaseFailureWhenLoggerResetAlsoFails(): void
    {
        $factory = self::createMock(LoggerFactoryInterface::class);
        $factory->expects(self::once())->method('reset')->willThrowException(EnvironmentRefusal::aboutFile('log', 'reset', 'failed'));
        $targets = new RunTargets($factory, OutOfMemoryHint::register());
        $parent = $this->directory . '/parent';
        mkdir($parent);
        $targets->judge('--output', $parent . '/report');
        $targets->judge('--profile', $this->directory . '/profile');
        $targets->claim(static fn(): null => null);
        rename($parent, $this->directory . '/moved');
        try {
            $targets->abandon();
            self::fail('The original parent cannot be inspected.');
        } catch (FileTargetFailure $failure) {
            self::assertStringContainsString('/parent/', $failure->spelling);
        }
        $targets->abandon();
        self::assertSame(['moved'], $this->entries());
    }

    #[Test]
    public function itComparesHeldIdentitiesFirstAndKeepsAbsentDestinationsAndMatchingSiblings(): void
    {
        $output = $this->directory . '/report';
        $judged = [
            '--output' => TargetAccess::inspect($output),
            '--log-file' => TargetAccess::inspect($this->directory . '/log'),
        ];
        $claims = new ClaimedTargets();
        try {
            $claims->claim($judged);
            $identities = iterator_to_array($claims->identities());
            self::assertSame(['--log-file', '--output'], array_keys($identities));
            self::assertInstanceOf(FileIdentity::class, $identities['--log-file']);
            self::assertNull($identities['--output']);
            self::assertSame([], $claims->siblings(['--output' => TargetAccess::inspect($output)]));
            $siblings = $claims->siblings($judged);
            self::assertSame(['--output'], array_keys($siblings));
            self::assertFileExists($siblings['--output']);
        } finally {
            self::assertNull($claims->release());
        }
        self::assertSame([], iterator_to_array($claims->identities()));
        self::assertSame([], $this->entries());
    }

    #[Test]
    public function itStopsAtTheFirstChangedDescriptorBeforeReadingAnotherClaim(): void
    {
        $claimed = static function (): iterable {
            yield '--log-file' => new FileIdentity(-1, -1, 0);
            self::fail('Later identities must not mask the first contention.');
        };
        $judged = [
            '--output' => TargetAccess::input($this->directory . '/report'),
            '--log-file' => TargetAccess::input('php://fd/1'),
        ];
        $this->expectException(EnvironmentRefusal::class);
        $this->expectExceptionMessage('File target "php://fd/1" changed during use: descriptor identity changed during claim');
        TargetCollisions::assertAfterClaim($claimed(), $judged, null);
    }

    #[Test]
    public function itRefusesTwoUnknownDescriptorIdentitiesAfterClaim(): void
    {
        $judged = ['--profile' => TargetAccess::input('php://fd/999999')];
        $this->expectException(EnvironmentRefusal::class);
        $this->expectExceptionMessage('descriptor identity changed during claim');
        TargetCollisions::assertAfterClaim(['--profile' => null], $judged, null);
    }

    #[Test]
    public function itChecksTheSiblingIndependentlyOfAPathPrefixNeighbour(): void
    {
        $cache = $this->directory . '/cache';
        mkdir($cache);
        mkdir($cache . '-other');
        $judged = ['--output' => TargetAccess::input($cache . '-other/report')];
        $root = realpath($cache);
        self::assertNotFalse($root);
        TargetCollisions::assertCacheClearSafe($judged, ['--output' => $root . '-other/temp'], $cache);
        $this->expectException(EnvironmentRefusal::class);
        $this->expectExceptionMessage($cache . '-other/report');
        TargetCollisions::assertCacheClearSafe($judged, ['--output' => $root . '/temp'], $cache);
    }

    #[Test]
    public function itAcceptsAReadOnlyBaselineAndRetainsItsIdentityForClaim(): void
    {
        $baseline = $this->directory . '/baseline';
        file_put_contents($baseline, 'original');
        chmod($baseline, 0o400);
        $targets = self::targets();
        $targets->assertSeparateFromInputs(['--baseline' => $baseline]);
        chmod($baseline, 0o600);
        link($baseline, $this->directory . '/alias');
        $targets->judge('--output', $this->directory . '/alias');
        $this->expectException(EnvironmentRefusal::class);
        $this->expectExceptionMessage('--output and --baseline name the same input target');
        $targets->claim(static fn(): null => null);
    }

    #[Test]
    public function itKeepsAnAttachedLogNameWhenNoRecordsWereWritten(): void
    {
        $path = $this->directory . '/empty.log';
        $factory = new LoggerFactory();
        $factory->create(new \Symfony\Component\Console\Output\BufferedOutput(), $path, null);
        $targets = new RunTargets($factory, \Qualimetrix\Infrastructure\Console\Exhaustion\OutOfMemoryHint::register());
        $targets->judge('--log-file', $path);
        $targets->claim(static fn(): null => null);
        $targets->abandon();

        self::assertFileExists($path);
        self::assertSame('', file_get_contents($path));
        self::assertSame(['empty.log'], $this->entries());
    }

    #[Test]
    public function itKeepsAClaimedParentTargetWhenAnInheritedChildAbandons(): void
    {
        if (!\function_exists('pcntl_fork')) {
            self::markTestSkipped('Fork is unavailable on this host.');
        }
        $script = <<<'PHP'
require $argv[1];
$directory = $argv[2];
$targets = new \Qualimetrix\Infrastructure\Console\RunTarget\RunTargets(
    new \Qualimetrix\Infrastructure\Logging\LoggerFactory(),
    \Qualimetrix\Infrastructure\Console\Exhaustion\OutOfMemoryHint::register(),
);
$targets->judge('--output', $directory . '/report.json');
$targets->claim(static fn(): null => null);
$entries = static fn(): array => array_values(array_diff((array) scandir($directory), ['.', '..']));
$before = $entries();
$pid = pcntl_fork();
if ($pid === -1) {
    exit(4);
}
if ($pid === 0) {
    try {
        $targets->writeChunks('--output', ['child']);
        exit(7);
    } catch (LogicException) {
        // The child's copy has no publication rights.
    }
    $targets->abandon();
    exit(0);
}
pcntl_waitpid($pid, $status);
$after = $entries();
$targets->abandon();
echo json_encode(['before' => $before, 'after' => $after, 'childExit' => pcntl_wexitstatus($status)]);
PHP;
        $run = ChildProcess::run([\PHP_BINARY, '-r', $script, \dirname(__DIR__, 5) . '/vendor/autoload.php', $this->directory]);
        self::assertSame(0, $run['exitCode'], $run['stderr']);
        $result = json_decode($run['stdout'], true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame(0, $result['childExit']);
        self::assertNotEmpty($result['before']);
        self::assertSame($result['before'], $result['after'], 'The child must not discard its parent target.');
        self::assertSame([], $this->entries());
    }

    #[Test]
    public function itReservesTheSubjectBeforeProducerEntryAndRejectsNestedWrites(): void
    {
        $targets = self::targets();
        $targets->judge('--profile', $this->directory . '/profile');
        $targets->reportOnStandardOutput();
        $targets->claim(static fn(): null => null);
        $output = new \Symfony\Component\Console\Output\BufferedOutput();
        $producer = static function () use ($targets, $output): iterable {
            yield "a\0";
            try {
                $targets->write('--profile', 'nested');
                self::fail('A nested profile was published.');
            } catch (LogicException $failure) {
                self::assertStringContainsString('not available', $failure->getMessage());
            }
            try {
                $targets->writeStandardOutput($output, ['recursive']);
                self::fail('A recursive response was published.');
            } catch (LogicException $failure) {
                self::assertStringContainsString('not available', $failure->getMessage());
            }
            yield 'b';
        };
        try {
            $targets->writeStandardOutput($output, $producer());
            self::assertSame("a\0b", $output->fetch());
            $targets->writeChunks('--profile', ['first', '', 'second']);
            self::assertSame('firstsecond', file_get_contents($this->directory . '/profile'));
            $this->expectException(LogicException::class);
            $targets->write('--profile', 'again');
        } finally {
            $targets->abandon();
        }
    }

    #[Test]
    public function itChecksAndWritesTheSameBorrowedStreamAfterEachProducerResumption(): void
    {
        $path = $this->directory . '/baseline';
        file_put_contents($path, 'original');
        link($path, $this->directory . '/alias');
        $input = fopen($this->directory . '/alias', 'r+b');
        $safe = tmpfile();
        self::assertIsResource($input);
        self::assertIsResource($safe);
        $output = new class ($safe, $input) extends StreamOutput {
            public int $calls = 0;

            /**
             * @param resource $safe
             * @param resource $input
             */
            public function __construct($safe, private $input)
            {
                parent::__construct($safe, decorated: false);
            }

            /** @return resource */
            public function getStream()
            {
                return ++$this->calls % 2 === 1 ? parent::getStream() : $this->input;
            }
        };
        $targets = self::targets();
        $targets->reportOnStandardOutput();
        $targets->assertSeparateFromInputs(['--baseline' => $path]);
        $targets->claim(static fn(): null => null);
        $producer = static function () use ($output): iterable {
            yield 'prefix';
            yield '';
            self::assertSame(1, $output->calls);
            yield 'unsafe';
        };
        try {
            try {
                $targets->writeStandardOutput($output, $producer());
                self::fail('The second stream aliases an input.');
            } catch (EnvironmentRefusal $failure) {
                self::assertTrue($failure->isAboutStandardOutput());
                self::assertStringContainsString('--baseline', $failure->getMessage());
            }
            self::assertSame(2, $output->calls);
            rewind($safe);
            self::assertSame('prefix', stream_get_contents($safe));
            self::assertSame('original', file_get_contents($path));
            self::assertSame(0, ftell($input));
            $this->expectException(LogicException::class);
            $targets->writeStandardOutput($output, ['retry']);
        } finally {
            $targets->abandon();
            fclose($input);
            fclose($safe);
        }
    }

    /** @return iterable<string, array{bool, bool}> */
    public static function profileAliases(): iterable
    {
        yield 'new profile' => [false, false];
        yield 'overwritten profile' => [true, false];
        yield 'original hard link' => [true, true];
    }

    #[Test]
    #[DataProvider('profileAliases')]
    public function itProtectsBothProfileIdentitiesAfterPublication(bool $existing, bool $original): void
    {
        $profile = $this->directory . '/profile';
        $alias = $this->directory . '/alias';
        if ($existing) {
            file_put_contents($profile, 'old');
        }
        if ($original) {
            link($profile, $alias);
        }
        $targets = self::targets();
        $targets->judge('--profile', $profile);
        $targets->reportOnStandardOutput();
        $targets->claim(static fn(): null => null);
        try {
            $targets->write('--profile', 'published');
            if (!$original) {
                link($profile, $alias);
            }
            $file = fopen($alias, 'r+b');
            self::assertIsResource($file);
            try {
                $targets->writeStandardOutput(new StreamOutput($file), ['unsafe']);
                self::fail('A profile alias was accepted as standard output.');
            } catch (EnvironmentRefusal $failure) {
                self::assertTrue($failure->isAboutStandardOutput());
                self::assertStringContainsString('--profile', $failure->getMessage());
            } finally {
                fclose($file);
            }
        } finally {
            $targets->abandon();
        }
        self::assertSame('published', file_get_contents($profile));
        self::assertSame($original ? 'old' : 'published', file_get_contents($alias));
    }

    #[Test]
    public function itRefusesDirectOutputOnAnAliasOfANewlyClaimedLog(): void
    {
        $log = $this->directory . '/log';
        $factory = new LoggerFactory();
        $factory->create(new BufferedOutput(), $log, null);
        $targets = new RunTargets($factory, OutOfMemoryHint::register());
        $targets->judge('--log-file', $log);
        $targets->reportOnStandardOutput();
        $targets->claim(static fn(): null => null);
        try {
            link($log, $this->directory . '/alias');
            $stream = fopen($this->directory . '/alias', 'r+b');
            self::assertIsResource($stream);
            try {
                $targets->writeStandardOutput(new StreamOutput($stream), ['unsafe']);
                self::fail('A log alias was accepted as standard output.');
            } catch (EnvironmentRefusal $failure) {
                self::assertStringContainsString('--log-file', $failure->getMessage());
            } finally {
                fclose($stream);
            }
        } finally {
            $targets->abandon();
        }
        self::assertSame('', file_get_contents($log));
    }

    #[Test]
    public function itRequiresAnExplicitClaimForChunkedStandardOutput(): void
    {
        $targets = self::targets();
        $targets->claim(static fn(): null => null);
        try {
            $this->expectException(LogicException::class);
            $targets->writeStandardOutput(new \Symfony\Component\Console\Output\BufferedOutput(), []);
        } finally {
            $targets->abandon();
        }
    }

    #[Test]
    public function itRestoresSignalHandlersAndAsyncModeAfterAStagedRun(): void
    {
        if (!\function_exists('pcntl_signal_get_handler')) {
            self::markTestSkipped('Signal handlers are unavailable.');
        }
        // The runner installs its own SIGINT handler, and the guard yields to
        // any foreign handler; this case needs the default disposition.
        $runnerInt = pcntl_signal_get_handler(\SIGINT);
        $runnerTerm = pcntl_signal_get_handler(\SIGTERM);
        $runnerAsync = pcntl_async_signals();
        pcntl_signal(\SIGINT, \SIG_DFL);
        pcntl_signal(\SIGTERM, \SIG_DFL);
        pcntl_async_signals(false);
        try {
            $targets = self::targets();
            $targets->judge('--output', $this->directory . '/report.json');
            $targets->claim(static fn(): null => null);
            try {
                \Amp\delay(0.001);
                self::assertNotSame(\SIG_DFL, pcntl_signal_get_handler(\SIGINT));
                self::assertNotSame(\SIG_DFL, pcntl_signal_get_handler(\SIGTERM));
                self::assertTrue(pcntl_async_signals());
            } finally {
                $targets->abandon();
            }
            \Amp\delay(0.001);
            self::assertSame(\SIG_DFL, pcntl_signal_get_handler(\SIGINT));
            self::assertSame(\SIG_DFL, pcntl_signal_get_handler(\SIGTERM));
            self::assertFalse(pcntl_async_signals());
        } finally {
            pcntl_signal(\SIGINT, $runnerInt);
            pcntl_signal(\SIGTERM, $runnerTerm);
            pcntl_async_signals($runnerAsync);
        }
    }

    #[Test]
    public function itChecksAnAlreadyLatchedSignalBeforeStartingCooperativeWork(): void
    {
        if (!\function_exists('pcntl_signal_get_handler')) {
            self::markTestSkipped('Signal handlers are unavailable.');
        }
        $previousInt = pcntl_signal_get_handler(\SIGINT);
        $previousTerm = pcntl_signal_get_handler(\SIGTERM);
        pcntl_signal(\SIGINT, \SIG_DFL);
        pcntl_signal(\SIGTERM, \SIG_DFL);
        $guard = null;
        try {
            $guard = \Qualimetrix\Infrastructure\Console\Publication\StagedSignalGuard::start();
            self::assertNotNull($guard);
            $guard->activate();
            $guard->beginCleanup(static fn() => $guard(\SIGINT));
            $called = false;
            try {
                $guard::cooperatively(static function () use (&$called): void {
                    $called = true;
                });
                self::fail('A latched signal must interrupt the operation.');
            } catch (\Amp\CancelledException) {
                self::assertFalse($called);
                self::assertSame(\SIGINT, $guard->interruptedSignal());
            }
        } finally {
            $guard?->close();
            pcntl_signal(\SIGINT, $previousInt);
            pcntl_signal(\SIGTERM, $previousTerm);
        }
    }

    #[Test]
    public function itPreservesAForeignSignalHandlerAndPublishesAFile(): void
    {
        if (!\function_exists('pcntl_signal_get_handler')) {
            self::markTestSkipped('Signal handlers are unavailable.');
        }
        $previous = pcntl_signal_get_handler(\SIGTERM);
        $handler = static function (): void {};
        pcntl_signal(\SIGTERM, $handler);
        $targets = self::targets();
        try {
            $targets->judge('--output', $this->directory . '/report.json');
            $targets->claim(static fn(): null => null);
            self::assertSame($handler, pcntl_signal_get_handler(\SIGTERM));
            \Qualimetrix\Infrastructure\Console\Publication\StagedSignalGuard::cooperatively(
                static function (?\Amp\Cancellation $token): void {
                    self::assertNull($token);
                },
            );
            $targets->write('--output', 'COMPLETE');
            self::assertSame('COMPLETE', file_get_contents($this->directory . '/report.json'));
        } finally {
            $targets->abandon();
            pcntl_signal(\SIGTERM, $previous);
        }
    }

    #[Test]
    public function itPreservesAPendingEventLoopSignalWatcherAndPublishesAFile(): void
    {
        if (!\function_exists('pcntl_signal_get_handler')) {
            self::markTestSkipped('Signal handlers are unavailable.');
        }
        $watcher = \Revolt\EventLoop::onSignal(\SIGTERM, static function (): void {});
        $targets = self::targets();
        try {
            $targets->judge('--output', $this->directory . '/report.json');
            $targets->claim(static fn(): null => null);
            self::assertContains($watcher, \Revolt\EventLoop::getIdentifiers());
            $targets->write('--output', 'COMPLETE');
            self::assertSame('COMPLETE', file_get_contents($this->directory . '/report.json'));
        } finally {
            $targets->abandon();
            \Revolt\EventLoop::cancel($watcher);
        }
    }

    #[Test]
    public function itPublishesRegularTargetsWithoutPcntl(): void
    {
        $script = <<<'PHP'
require $argv[1];
$directory = $argv[2];
$targets = new \Qualimetrix\Infrastructure\Console\RunTarget\RunTargets(new \Qualimetrix\Infrastructure\Logging\LoggerFactory(), \Qualimetrix\Infrastructure\Console\Exhaustion\OutOfMemoryHint::register());
$targets->judge('--output', $directory . '/report.json');
$targets->judge('--profile', $directory . '/profile.json');
$targets->claim(static fn(): null => null);
if (file_exists($directory . '/report.json') || file_exists($directory . '/profile.json')) { exit(6); }
$targets->write('--output', 'COMPLETE REPORT');
$targets->write('--profile', 'COMPLETE PROFILE');
$targets->abandon();
PHP;
        $run = ChildProcess::run([
            \PHP_BINARY, '-d', 'disable_functions=pcntl_signal,pcntl_signal_get_handler,pcntl_async_signals',
            '-r', $script, \dirname(__DIR__, 5) . '/vendor/autoload.php', $this->directory,
        ]);
        self::assertSame(0, $run['exitCode'], $run['stderr']);
        self::assertSame('COMPLETE REPORT', file_get_contents($this->directory . '/report.json'));
        self::assertSame('COMPLETE PROFILE', file_get_contents($this->directory . '/profile.json'));
        self::assertSame(['profile.json', 'report.json'], $this->entries());
    }

    #[Test]
    public function itReleasesTheLoggerFactoryWhenTheRunIsAbandoned(): void
    {
        $factory = self::createMock(LoggerFactoryInterface::class);
        $factory->expects(self::once())->method('reset');
        $targets = new RunTargets($factory, \Qualimetrix\Infrastructure\Console\Exhaustion\OutOfMemoryHint::register());
        $targets->judge('--output', $this->directory . '/report.json');
        $targets->claim(static fn(): null => null);

        $targets->abandon();

        self::assertSame([], $this->entries());
    }

    #[Test]
    public function itWritesThroughATrustedLinkWithoutReplacingTheLink(): void
    {
        mkdir($this->directory . '/real');
        file_put_contents($this->directory . '/real/report.json', 'old');
        symlink('real/report.json', $this->directory . '/current.json');
        $targets = self::targets();
        $targets->judge('--output', $this->directory . '/current.json');
        $targets->claim(static fn(): null => null);
        $targets->write('--output', 'new');
        $targets->abandon();

        self::assertTrue(is_link($this->directory . '/current.json'));
        self::assertSame('new', file_get_contents($this->directory . '/real/report.json'));
        self::assertSame(['report.json'], $this->entries($this->directory . '/real'));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function provideTrustedDanglingLinks(): iterable
    {
        yield 'beside link' => ['report.json', false];
        yield 'other directory' => ['../real/report.json', false];
        yield 'sealed link directory' => ['../real/report.json', true];
    }

    #[Test]
    #[DataProvider('provideTrustedDanglingLinks')]
    public function itCreatesTheReferentOfATrustedDanglingLink(string $referent, bool $sealLinks): void
    {
        if ($sealLinks && \function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('Directory permissions do not bind root.');
        }
        mkdir($this->directory . '/links');
        mkdir($this->directory . '/real');
        symlink($referent, $this->directory . '/links/current.json');
        if ($sealLinks) {
            chmod($this->directory . '/links', 0o555);
        }
        $targets = self::targets();
        $targets->judge('--output', $this->directory . '/links/current.json');
        $targets->claim(static fn(): null => null);
        $targets->write('--output', 'new');
        $targets->abandon();

        self::assertTrue(is_link($this->directory . '/links/current.json'));
        self::assertSame('new', file_get_contents($this->directory . '/links/' . $referent));
    }

    #[Test]
    public function itRefusesMissingParentsAndDirectoriesBeforeClaim(): void
    {
        foreach ([$this->directory . '/missing/report.json', $this->directory] as $spelling) {
            try {
                self::targets()->judge('--output', $spelling);
                self::fail('Invalid target was accepted: ' . $spelling);
            } catch (ConfigurationRefusal $refusal) {
                self::assertStringContainsString($spelling, $refusal->summary());
                self::assertSame('--output', $refusal->sources()[0]->locator());
            }
        }
        self::assertSame([], $this->entries());
    }

    #[Test]
    public function itRefusesAnExistingReadOnlyTargetBeforeChangingItsBytes(): void
    {
        if (\function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('File permissions do not bind root.');
        }
        $target = $this->directory . '/report.json';
        file_put_contents($target, 'KEEP');
        chmod($target, 0o444);

        try {
            self::targets()->judge('--output', $target);
            self::fail('A read-only file must be refused before claim.');
        } catch (EnvironmentRefusal $refusal) {
            self::assertStringContainsString('--output', $refusal->summary());
            self::assertSame('KEEP', file_get_contents($target));
        }
    }

    #[Test]
    public function itRefusesANewNameInAnUnsearchableParentBeforeCreatingIt(): void
    {
        if (\function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('Directory permissions do not bind root.');
        }
        $parent = $this->directory . '/locked';
        mkdir($parent, 0o755);
        chmod($parent, 0o200);

        try {
            self::targets()->judge('--output', $parent . '/report.json');
            self::fail('An unsearchable parent must be refused before claim.');
        } catch (EnvironmentRefusal $refusal) {
            self::assertStringContainsString('--output', $refusal->summary());
            self::assertFileDoesNotExist($parent . '/report.json');
        } finally {
            chmod($parent, 0o755);
        }
    }

    #[Test]
    public function itRefusesAParentSealedAfterJudgementWithoutCreatingTheTarget(): void
    {
        if (\function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('Directory permissions do not bind root.');
        }
        $parent = $this->directory . '/late';
        mkdir($parent, 0o755);
        $target = $parent . '/report.json';
        $targets = self::targets();
        $targets->judge('--output', $target);
        chmod($parent, 0o555);

        try {
            $targets->claim(static fn(): null => null);
            self::fail('A parent sealed after judgement must be refused.');
        } catch (EnvironmentRefusal $refusal) {
            self::assertStringContainsString('--output', $refusal->summary());
            self::assertStringContainsString($target, $refusal->summary());
            self::assertFileDoesNotExist($target);
        } finally {
            chmod($parent, 0o755);
            $targets->abandon();
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function provideUncreatableLinkReferents(): iterable
    {
        yield 'directory suffix' => ['nodir/', 'link-to-nodir'];
        yield 'file suffix' => ['afile/', 'link-to-afile'];
        yield 'link loop' => ['loop-b', 'loop-a'];
    }

    #[Test]
    #[DataProvider('provideUncreatableLinkReferents')]
    public function itRefusesALinkThatCannotNameACreatableFile(string $referent, string $name): void
    {
        file_put_contents($this->directory . '/afile', 'KEEP');
        self::assertSame(0, ChildProcess::run(['ln', '-s', $referent, $this->directory . '/' . $name])['exitCode']);
        if ($name === 'loop-a') {
            self::assertSame(0, ChildProcess::run(['ln', '-s', 'loop-a', $this->directory . '/loop-b'])['exitCode']);
        }

        try {
            $targets = self::targets();
            $targets->judge('--output', $this->directory . '/' . $name);
            $targets->claim(static fn(): null => null);
            $targets->write('--output', 'changed');
            self::fail('The link cannot name a writable file.');
        } catch (RefusalInterface $refusal) {
            self::assertStringContainsString('--output', $refusal->summary());
            self::assertSame('KEEP', file_get_contents($this->directory . '/afile'));
            self::assertFileDoesNotExist($this->directory . '/nodir');
        }
    }

    #[Test]
    public function itRefusesDifferentNamesOfOneInodeBeforeClaimingEither(): void
    {
        $target = $this->directory . '/report.json';
        file_put_contents($target, 'KEEP');
        link($target, $this->directory . '/second.json');
        $targets = self::targets();
        $targets->judge('--output', $target);
        $targets->judge('--profile', $this->directory . '/second.json');

        $this->expectException(EnvironmentRefusal::class);
        $this->expectExceptionMessage('same output target');
        try {
            $targets->claim(static fn(): null => null);
        } finally {
            self::assertSame('KEEP', file_get_contents($target));
        }
    }

    #[Test]
    public function itRefusesAProfileThatAliasesStandardOutput(): void
    {
        $targets = self::targets();
        $targets->reportOnStandardOutput();
        $targets->judge('--profile', 'php://stdout');

        $this->expectException(EnvironmentRefusal::class);
        $this->expectExceptionMessage('standard output');
        $targets->claim(static fn(): null => null);
    }

    #[Test]
    public function itAcceptsAnAbsoluteFileUrlAndRefusesAClosedDescriptor(): void
    {
        $path = $this->directory . '/report.json';
        $targets = self::targets();
        $targets->judge('--output', 'file://' . $path);
        $targets->claim(static fn(): null => null);
        $targets->write('--output', 'file url');
        $targets->abandon();
        self::assertSame('file url', file_get_contents($path));

        $this->expectException(ConfigurationRefusal::class);
        $this->expectExceptionMessage('/dev/fd/97');
        self::targets()->judge('--output', '/dev/fd/97');
    }

    #[Test]
    public function itWritesToACharacterDeviceWithoutChangingItsKind(): void
    {
        $targets = self::targets();
        $targets->judge('--output', '/dev/null');
        $targets->claim(static fn(): null => null);
        $targets->write('--output', 'discarded');
        $targets->abandon();
        self::assertSame('char', filetype('/dev/null'));
    }

    #[Test]
    public function itWritesTheCompleteArtifactIntoAFifoWithAReader(): void
    {
        if (!\function_exists('posix_mkfifo')) {
            self::markTestSkipped('Named pipes require the posix extension.');
        }
        $fifo = $this->directory . '/graph.pipe';
        self::assertTrue(posix_mkfifo($fifo, 0o600));
        $reader = fopen($fifo, 'r+');
        self::assertIsResource($reader);
        $targets = self::targets();
        try {
            $targets->judge('--output', $fifo);
            $targets->claim(static fn(): null => null);
            $targets->write('--output', 'through the pipe');
            stream_set_blocking($reader, false);
            self::assertSame('through the pipe', fread($reader, 8192));
            self::assertSame('fifo', filetype($fifo));
        } finally {
            $targets->abandon();
            fclose($reader);
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function provideProcessStreams(): iterable
    {
        foreach (['php://stdout', '/dev/stdout', '/dev/fd/1', '/dev/fd/../fd/1', '/proc/self/fd/1'] as $spelling) {
            yield $spelling . ' redirected' => [$spelling, 'file'];
            yield $spelling . ' piped' => [$spelling, 'stdout'];
        }
        yield 'stderr piped' => ['php://stderr', 'stderr'];
        yield '/dev/stderr piped' => ['/dev/stderr', 'stderr'];
        yield '/dev/fd/2 piped' => ['/dev/fd/2', 'stderr'];
    }

    #[Test]
    #[DataProvider('provideProcessStreams')]
    public function itWritesThroughTheHeldProcessStreamWithoutTruncatingIt(string $spelling, string $stream): void
    {
        if (str_starts_with($spelling, '/proc/') && !is_dir('/proc/self/fd')) {
            self::markTestSkipped('This system has no procfs descriptors.');
        }
        $captured = $this->directory . '/captured.txt';
        $script = self::childScript($spelling, '"payload"');
        $run = $stream === 'file'
            ? ChildProcess::run(['sh', '-c', '{ printf head; "$0" -r "$1"; printf tail; } > "$2"', \PHP_BINARY, $script, $captured])
            : ChildProcess::run([\PHP_BINARY, '-r', $script]);

        self::assertSame(0, $run['exitCode'], $run['stdout'] . $run['stderr']);
        match ($stream) {
            'file' => self::assertSame('headpayloadtail', file_get_contents($captured)),
            'stdout' => self::assertSame('payload', $run['stdout']),
            default => self::assertSame('payload', $run['stderr']),
        };
    }

    #[Test]
    public function itRefusesAReadOnlyDescriptorBeforeChangingItsFile(): void
    {
        if (!is_dir('/proc/self/fdinfo')) {
            self::markTestSkipped('This system does not publish descriptor open modes.');
        }
        $input = $this->directory . '/input.txt';
        file_put_contents($input, 'KEEP');
        $script = self::childScript('/dev/fd/3', '"payload"');
        $run = ChildProcess::run(['sh', '-c', '"$0" -r "$1" 3< "$2"', \PHP_BINARY, $script, $input]);

        self::assertSame(3, $run['exitCode'], $run['stdout'] . $run['stderr']);
        self::assertStringContainsString('only for reading', $run['stderr']);
        self::assertSame('KEEP', file_get_contents($input));
    }

    #[Test]
    public function itCompletesANonBlockingStandardOutputToASlowReader(): void
    {
        $script = self::childScript('/dev/stdout', 'str_repeat("x", 300000)', 'stream_set_blocking(STDOUT, false);');
        $run = ChildProcess::run(['sh', '-c', '"$0" -r "$1" | { sleep 1; wc -c; }', \PHP_BINARY, $script]);

        self::assertSame(0, $run['exitCode'], $run['stderr']);
        self::assertSame('300000', trim($run['stdout']));
    }

    private static function childScript(string $spelling, string $content, string $before = ''): string
    {
        return \sprintf(
            'require %s; %s $targets = new \\%s(new \\%s(), \\%s::register());'
            . ' try { $targets->judge("--output", %s); $targets->claim(static fn(): null => null); $targets->write("--output", %s); $targets->abandon(); }'
            . ' catch (\\Throwable $failure) { fwrite(STDERR, $failure->getMessage()); exit(3); }',
            var_export(\dirname(__DIR__, 5) . '/vendor/autoload.php', true),
            $before,
            RunTargets::class,
            LoggerFactory::class,
            \Qualimetrix\Infrastructure\Console\Exhaustion\OutOfMemoryHint::class,
            var_export($spelling, true),
            $content,
        );
    }

    private static function targets(): RunTargets
    {
        return new RunTargets(new LoggerFactory(), \Qualimetrix\Infrastructure\Console\Exhaustion\OutOfMemoryHint::register());
    }

    /** @return list<string> */
    private function entries(?string $directory = null): array
    {
        $entries = scandir($directory ?? $this->directory);
        self::assertIsArray($entries);

        return array_values(array_diff($entries, ['.', '..']));
    }

    private static function remove(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            chmod($path, 0o755);
            foreach (array_diff((array) scandir($path), ['.', '..']) as $entry) {
                self::remove($path . '/' . $entry);
            }
            rmdir($path);

            return;
        }
        unlink($path);
    }
}
