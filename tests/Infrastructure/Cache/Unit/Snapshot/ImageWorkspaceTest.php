<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Cache\Unit\Snapshot;

use Closure;
use Generator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Core\FileTarget\FileTargetFailure;
use Qualimetrix\Core\FileTarget\FileTargetFailureKind;
use Qualimetrix\Infrastructure\Cache\Snapshot\SQLite\ImageWorkspace;
use Qualimetrix\Infrastructure\Cache\Snapshot\SQLite\WorkspaceCleanup;
use Qualimetrix\Infrastructure\Cache\Snapshot\SQLite\WorkspaceDirectory;
use Qualimetrix\Infrastructure\Cache\Snapshot\SQLite\WorkspaceFile;
use Qualimetrix\Subprocess\ChildProcess;
use RuntimeException;
use WeakReference;

require_once \dirname(__DIR__, 5) . '/scripts/subprocess/ChildProcess.php';

#[CoversClass(ImageWorkspace::class)]
#[CoversClass(WorkspaceCleanup::class)]
#[CoversClass(WorkspaceDirectory::class)]
#[CoversClass(WorkspaceFile::class)]
final class ImageWorkspaceTest extends TestCase
{
    #[Test]
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    #[TestWith(['directory'])]
    #[TestWith(['image'])]
    #[TestWith(['journal'])]
    #[TestWith(['remove'])]
    public function itDefersInterruptsUntilScratchOwnershipIsSettledWithOrWithoutSignalMasks(string $point): void
    {
        $script = <<<'PHP'
            namespace Qualimetrix\Core\FileTarget {
                function fopen($path, $mode, ...$args) {
                    $handle = \fopen($path, $mode, ...$args);
                    if ($handle && str_starts_with($mode, 'x') && str_starts_with($path, sys_get_temp_dir() . '/qmx-')) {
                        \interrupt('image');
                    }
                    return $handle;
                }
            }
            namespace Qualimetrix\Infrastructure\Cache\Snapshot\SQLite {
                function mkdir($path, $mode) {
                    $ok = \mkdir($path, $mode);
                    if ($ok) {
                        \interrupt('directory');
                    }
                    return $ok;
                }
                function fopen($path, $mode) {
                    $handle = \fopen($path, $mode);
                    if ($handle && str_ends_with($path, '-journal')) {
                        \interrupt('journal');
                    }
                    return $handle;
                }
                function unlink($path) {
                    if (!str_ends_with($path, '-journal')) {
                        \interrupt('remove');
                    }
                    return \unlink($path);
                }
            }
            namespace {
                use Qualimetrix\Infrastructure\Cache\Snapshot\SQLite\ImageWorkspace;
                require $argv[1];
                function interrupt($point) {
                    if ($point === $GLOBALS['argv'][3]) {
                        posix_kill(getmypid(), SIGTERM);
                    }
                }
                $handler = static function (int $signal): void {
                    throw new RuntimeException('interrupted', $signal);
                };
                pcntl_signal(SIGTERM, $handler);
                pcntl_async_signals(true);
                $workspace = null;
                try {
                    $workspace = ImageWorkspace::create($argv[2]);
                    $workspace->path();
                    $workspace->close();
                } catch (RuntimeException $error) {
                    echo $error->getMessage(), ':', $error->getCode();
                } finally {
                    $workspace?->release();
                }
                if (!pcntl_async_signals() || pcntl_signal_get_handler(SIGTERM) !== $handler) {
                    exit(2);
                }
                pcntl_async_signals(false);
                $GLOBALS['argv'][3] = 'none';
                posix_kill(getmypid(), SIGTERM);
                $next = ImageWorkspace::create($argv[2]);
                $next->path();
                $next->close();
                if (pcntl_async_signals()) {
                    exit(3);
                }
            }
            PHP;
        foreach (['', 'pcntl_sigprocmask'] as $disabled) {
            $scratch = \constant('QMX_TEST_PROCESS_ROOT') . '/signals-' . bin2hex(random_bytes(6));
            mkdir($scratch, 0700);
            $result = ChildProcess::run([
                \PHP_BINARY, '-d', 'sys_temp_dir=' . $scratch, '-d', 'disable_functions=' . $disabled,
                '-d', 'zend.exception_ignore_args=0', '-r', $script, \dirname(__DIR__, 5) . '/vendor/autoload.php', __DIR__, $point,
            ]);
            self::assertSame(0, $result['exitCode'], $result['stderr']);
            self::assertSame('', $result['stderr']);
            self::assertSame('interrupted:' . \SIGTERM, $result['stdout']);
            self::assertSame(['.', '..'], scandir($scratch));
        }
    }

    #[Test]
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function itDoesNotQueueAnInterruptWhenDispatchIsDisabled(): void
    {
        $script = <<<'PHP'
            namespace Qualimetrix\Infrastructure\Cache\Snapshot\SQLite;
            function mkdir($path, $mode) {
                $ok = \mkdir($path, $mode);
                if ($ok && posix_kill(getmypid(), SIGTERM)) {
                    echo 'sent;';
                }
                return $ok;
            }
            require $argv[1];
            pcntl_signal(SIGTERM, static function () { echo 'received;'; });
            pcntl_async_signals(true);
            $workspace = ImageWorkspace::create($argv[2]);
            $workspace->close();
            echo pcntl_async_signals() ? 'async' : 'sync';
            PHP;
        $result = ChildProcess::run([
            \PHP_BINARY, '-d', 'disable_functions=pcntl_sigprocmask,pcntl_signal_dispatch',
            '-r', $script, \dirname(__DIR__, 5) . '/vendor/autoload.php', __DIR__,
        ]);
        self::assertSame(0, $result['exitCode'], $result['stderr']);
        self::assertSame('received;sent;async', $result['stdout']);
    }

    #[Test]
    #[RequiresPhpExtension('pcntl')]
    public function itRestoresTheMaskIfAHandlerThrowsAsBlockingStarts(): void
    {
        $script = <<<'PHP'
            namespace Qualimetrix\Infrastructure\Cache\Snapshot\SQLite;
            function pcntl_sigprocmask($how, $signals, &$old = null) {
                $ok = \pcntl_sigprocmask($how, $signals, $old);
                if ($how === SIG_BLOCK && in_array(SIGTERM, $signals, true)) {
                    throw new \RuntimeException('interrupted');
                }
                return $ok;
            }
            require $argv[1];
            \pcntl_sigprocmask(SIG_SETMASK, [SIGUSR1]);
            try {
                ImageWorkspace::create($argv[2]);
            } catch (\RuntimeException $error) {
                echo $error->getMessage();
            }
            \pcntl_sigprocmask(SIG_BLOCK, [SIGUSR1], $after);
            if ($after !== [SIGUSR1]) {
                exit(2);
            }
            PHP;
        $result = ChildProcess::run([\PHP_BINARY, '-r', $script, \dirname(__DIR__, 5) . '/vendor/autoload.php', __DIR__]);
        self::assertSame(0, $result['exitCode'], $result['stderr']);
        self::assertSame('interrupted', $result['stdout']);
    }

    #[Test]
    #[RequiresPhpExtension('pcntl')]
    public function itMasksInterruptsOnlyDuringRemovalAndRestoresTheCallerStateEvenOnFailure(): void
    {
        $script = <<<'PHP'
            namespace Qualimetrix\Infrastructure\Cache\Snapshot\SQLite;
            function unlink($path) {
                pcntl_sigprocmask(SIG_BLOCK, [SIGUSR1], $mask);
                $GLOBALS['masks'][] = $mask;
                return \unlink($path);
            }
            require $argv[1];
            $handler = static function (): void {};
            pcntl_signal(SIGTERM, $handler);
            pcntl_sigprocmask(SIG_SETMASK, [SIGUSR1, SIGINT]);
            pcntl_sigprocmask(SIG_BLOCK, [SIGUSR1], $original);
            foreach ([false, true] as $fail) {
                $workspace = ImageWorkspace::create($argv[2]);
                $directory = dirname($workspace->path());
                if ($fail) {
                    touch($directory . '/foreign');
                }
                try {
                    $workspace->close();
                    if ($fail) {
                        exit(1);
                    }
                } catch (\RuntimeException $error) {
                    if (!$fail) {
                        throw $error;
                    }
                    \unlink($directory . '/foreign');
                    rmdir($directory);
                }
                pcntl_sigprocmask(SIG_BLOCK, [SIGUSR1], $after);
                if ($original !== $after || pcntl_signal_get_handler(SIGTERM) !== $handler) {
                    exit(2);
                }
            }
            echo json_encode($GLOBALS['masks'], JSON_THROW_ON_ERROR);
            PHP;
        $result = ChildProcess::run([\PHP_BINARY, '-r', $script, \dirname(__DIR__, 5) . '/vendor/autoload.php', __DIR__]);
        self::assertSame(0, $result['exitCode'], $result['stderr']);
        self::assertSame('', $result['stderr']);
        $masks = json_decode($result['stdout'], true, flags: \JSON_THROW_ON_ERROR);
        self::assertCount(4, $masks);
        foreach ($masks as $mask) {
            self::assertEqualsCanonicalizing([\SIGINT, \SIGTERM, \SIGUSR1], $mask);
        }
    }

    #[Test]
    public function itHoldsTwoIndependentPrivateImagesAndStreamsBinaryBytes(): void
    {
        $left = ImageWorkspace::create(__DIR__);
        $right = ImageWorkspace::create(__DIR__);
        $path = $left->path();
        $other = $right->path();
        self::assertNotSame(\dirname($path), \dirname($other));
        self::assertSame(0700, fileperms(\dirname($path)) & 0777);
        self::assertSame(0600, fileperms($path) & 0777);
        self::assertSame(0, filesize($path));
        $bytes = str_repeat("\0\n\xff", 44_000);
        $left->write(['', $bytes, 'end']);
        $chunks = iterator_to_array($left->chunks());
        self::assertSame([65_536, 65_536, 931], array_map(strlen(...), $chunks));
        self::assertSame($bytes . 'end', implode('', $chunks));
        self::assertSame($chunks, iterator_to_array($left->chunks()));
        $left->close();
        $left->close();
        self::assertDirectoryDoesNotExist(\dirname($path));
        self::assertFileExists($other);
        $right->close();
        self::assertDirectoryDoesNotExist(\dirname($other));
    }

    #[Test]
    public function itRetainsTheLeaseOnlyThroughTheActiveIterator(): void
    {
        $workspace = ImageWorkspace::create(__DIR__);
        $workspace->write(['one']);
        $path = $workspace->path();
        $iterator = $workspace->chunks();
        unset($workspace);
        self::assertInstanceOf(Generator::class, $iterator);
        self::assertSame('one', $iterator->current());
        self::assertFileExists($path);
        unset($iterator);
        self::assertDirectoryDoesNotExist(\dirname($path));
    }

    #[Test]
    public function itPreservesProducerFailureAndRefusesPartialBytesAndRetries(): void
    {
        $workspace = ImageWorkspace::create(__DIR__);
        $path = $workspace->path();
        $failure = new FileTargetFailure(FileTargetFailureKind::PartialWrite, 'producer', 'source failure');
        $producer = static function () use ($failure): Generator {
            yield "partial\0";
            throw $failure;
        };
        try {
            $workspace->write($producer());
            self::fail('Expected producer failure');
        } catch (RuntimeException $error) {
            self::assertSame($failure, $error);
        }
        self::refuses($workspace->path(...));
        self::refuses(static fn() => iterator_to_array($workspace->chunks()));
        self::refuses(static fn() => $workspace->write(['retry']));
        $workspace->close();
        self::assertDirectoryDoesNotExist(\dirname($path));
    }

    #[Test]
    public function itConsumesEvenAnEmptyExtractionOnce(): void
    {
        $workspace = ImageWorkspace::create(__DIR__);
        $workspace->write([]);
        self::refuses(static fn() => $workspace->write(['retry']));
        $workspace->close();
        self::refuses($workspace->path(...));
    }

    #[Test]
    public function itReadsAnExternallyWrittenImageAfterJournalRemovalAndRejectsOversize(): void
    {
        $workspace = ImageWorkspace::create(__DIR__);
        $path = $workspace->path();
        $journal = $path . '-journal';
        self::assertSame(0600, fileperms($journal) & 0777);
        file_put_contents($journal, 'pending');
        file_put_contents($path, 'image');
        self::refuses(static fn() => iterator_to_array($workspace->chunks()));
        unlink($journal);
        self::assertSame(['image'], iterator_to_array($workspace->chunks()));
        self::refuses(static fn() => $workspace->write(['overwrite']));
        $handle = fopen($path, 'r+');
        self::assertIsResource($handle);
        self::assertTrue(ftruncate($handle, 536_870_913));
        fclose($handle);
        self::refuses(static fn() => iterator_to_array($workspace->chunks()));
        $workspace->close();
        self::assertDirectoryDoesNotExist(\dirname($path));
    }

    #[Test]
    #[TestWith([''])]
    #[TestWith(['-journal'])]
    #[TestWith(['-wal'])]
    #[TestWith(['-shm'])]
    public function itPreservesReplacementsAndForeignFiles(string $suffix): void
    {
        $workspace = ImageWorkspace::create(__DIR__);
        $path = $workspace->path() . $suffix;
        if (file_exists($path)) {
            unlink($path);
        }
        file_put_contents($path, 'foreign');
        try {
            self::refuses($workspace->path(...));
            self::refuses($workspace->close(...));
            self::assertSame('foreign', file_get_contents($path));
        } finally {
            unlink($path);
            rmdir(\dirname($path));
        }
    }

    #[Test]
    public function itRefusesAReplacedParentEvenWithTheOriginalFile(): void
    {
        $workspace = ImageWorkspace::create(__DIR__);
        $workspace->write(['image']);
        $path = $workspace->path();
        $directory = \dirname($path);
        rename($directory, $directory . '-old');
        mkdir($directory, 0700);
        rename($directory . '-old/' . basename($path), $path);
        try {
            self::refuses($workspace->path(...));
            self::refuses($workspace->close(...));
            self::assertSame('image', file_get_contents($path));
        } finally {
            unlink($path);
            rmdir($directory);
            rmdir($directory . '-old');
        }
    }

    #[Test]
    public function itRejectsAnOutputHardLinkAndPreservesItOnClose(): void
    {
        $workspace = ImageWorkspace::create(__DIR__);
        $path = $workspace->path();
        $alias = \dirname($path) . '-output';
        link($path, $alias);
        try {
            self::refuses(static fn() => $workspace->write(['data']));
            $workspace->close();
            self::assertSame('', file_get_contents($alias));
        } finally {
            unlink($alias);
        }
    }

    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function itUnregistersWithoutRetainingTheWorkspace(bool $exhausted): void
    {
        $callback = null;
        $removed = 0;
        $register = static function (Closure $handler) use (&$callback, &$removed): Closure {
            $callback = $handler;

            return static function () use (&$removed): void {
                ++$removed;
            };
        };
        $workspace = ImageWorkspace::create(__DIR__, $register);
        $weak = WeakReference::create($workspace);
        $path = $workspace->path();
        file_put_contents($path . '-journal', 'pending');
        self::assertInstanceOf(Closure::class, $callback);
        if ($exhausted) {
            $callback();
            self::assertDirectoryDoesNotExist(\dirname($path));
        }
        unset($workspace);
        self::assertNull($weak->get());
        $callback();
        self::assertSame(1, $removed);
        self::assertDirectoryDoesNotExist(\dirname($path));
    }

    #[Test]
    public function itRefusesAccessAfterExhaustionCleanup(): void
    {
        // Debuggers can retain thrown exception frames. Test reachability separately.
        $callback = null;
        $workspace = ImageWorkspace::create(__DIR__, static function (Closure $handler) use (&$callback): Closure {
            $callback = $handler;

            return static function (): void {};
        });
        self::assertInstanceOf(Closure::class, $callback);
        $callback();
        self::refuses($workspace->path(...));
    }

    #[Test]
    public function itReportsTheFirstCleanupFailureAndStillReleasesTheImage(): void
    {
        $workspace = ImageWorkspace::create(__DIR__);
        $path = $workspace->path();
        $journal = $path . '-journal';
        rename($journal, $journal . '-old');
        file_put_contents($journal, 'replacement');
        try {
            $workspace->close();
            self::fail('Ignored a replaced journal.');
        } catch (RuntimeException $error) {
            self::assertSame('Snapshot workspace file changed.', $error->getMessage());
            self::assertFileDoesNotExist($path);
            self::assertSame('replacement', file_get_contents($journal));
            $workspace->close();
        } finally {
            unlink($journal);
            unlink($journal . '-old');
            rmdir(\dirname($path));
        }
    }

    #[Test]
    public function itRefusesScratchInsideTheCanonicalProject(): void
    {
        self::refuses(static fn() => ImageWorkspace::create(sys_get_temp_dir() . '/.'));
    }

    #[Test]
    #[TestWith(['create', 'Cannot create private snapshot image.'])]
    #[TestWith(['write', 'Cannot write private snapshot image.'])]
    public function itRedactsCoreScratchDiagnostics(string $operation, string $expected): void
    {
        $script = <<<'PHP'
            namespace Qualimetrix\Core\FileTarget {
                function fopen($path, $mode) {
                    if ($GLOBALS['argv'][3] === 'create' && str_starts_with(basename(dirname($path)), 'qmx-')) {
                        trigger_error('native details: ' . $path, E_USER_WARNING);
                        return false;
                    }
                    return \fopen($path, $mode);
                }
            }
            namespace Qualimetrix\Core\FileTarget\Publication {
                function fwrite($handle, $bytes) {
                    trigger_error('native details: ' . stream_get_meta_data($handle)['uri'], E_USER_WARNING);
                    return false;
                }
            }
            namespace {
                require $argv[1];
                try {
                    $workspace = Qualimetrix\Infrastructure\Cache\Snapshot\SQLite\ImageWorkspace::create($argv[2]);
                    $workspace->write(['payload']);
                } catch (RuntimeException $error) {
                    echo $error->getMessage();
                    if ($error->getPrevious() !== null) {
                        exit(2);
                    }
                }
            }
            PHP;
        $result = ChildProcess::run([\PHP_BINARY, '-r', $script, \dirname(__DIR__, 5) . '/vendor/autoload.php', __DIR__, $operation]);
        self::assertSame(0, $result['exitCode']);
        self::assertSame('', $result['stderr']);
        self::assertSame($expected, $result['stdout']);
    }

    #[Test]
    #[TestWith([0777])]
    #[TestWith([0500])]
    public function itRefusesUnsafeOrUnwritableScratch(int $mode): void
    {
        $base = sys_get_temp_dir() . '/qmx-test-' . bin2hex(random_bytes(8));
        mkdir($base, 0700);
        chmod($base, $mode);
        try {
            if ($mode === 0500 && is_writable($base)) {
                self::markTestSkipped('Process can bypass mode bits.');
            }
            $script = <<<'PHP'
                require $argv[1];
                try {
                    Qualimetrix\Infrastructure\Cache\Snapshot\SQLite\ImageWorkspace::create($argv[2]);
                } catch (RuntimeException) {
                    exit(0);
                }
                exit(1);
                PHP;
            $result = ChildProcess::run([\PHP_BINARY, '-d', 'sys_temp_dir=' . $base, '-r', $script, \dirname(__DIR__, 5) . '/vendor/autoload.php', __DIR__]);
            self::assertSame(0, $result['exitCode'], $result['stderr']);
            self::assertSame('', $result['stderr']);
            self::assertSame(['.', '..'], scandir($base));
        } finally {
            chmod($base, 0700);
            rmdir($base);
        }
    }

    private static function refuses(Closure $operation): void
    {
        try {
            $operation();
            self::fail('Expected a workspace refusal');
        } catch (RuntimeException $failure) {
            self::assertNotSame('', $failure->getMessage());
        }
    }
}
