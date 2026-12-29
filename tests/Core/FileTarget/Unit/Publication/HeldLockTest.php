<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Core\FileTarget\Unit\Publication;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Core\FileTarget\FileTargetFailure;
use Qualimetrix\Core\FileTarget\FileTargetFailureKind;
use Qualimetrix\Core\FileTarget\Publication\HeldLock;
use Qualimetrix\Core\FileTarget\Resolution\TargetPath;
use Qualimetrix\Subprocess\ChildProcess;

require_once \dirname(__DIR__, 5) . '/scripts/subprocess/ChildProcess.php';

#[CoversClass(HeldLock::class)]
final class HeldLockTest extends TestCase
{
    #[Test]
    public function itCannotAcquireAfterPendingRelease(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'qmx-lock-');
        self::assertIsString($path);
        $pending = HeldLock::pending();
        $pending->release();
        $pending->release();
        try {
            $this->expectException(FileTargetFailure::class);
            $pending->acquireFor(TargetPath::resolve($path), 0.1);
        } finally {
            unlink($path);
        }
    }

    #[Test]
    public function itReleasesDuringExhaustionInsideFlockBeforeSendingDiagnostics(): void
    {
        if (!\function_exists('pcntl_fork') || !\function_exists('posix_kill')) {
            self::markTestSkipped('Requires POSIX processes');
        }
        $path = tempnam(sys_get_temp_dir(), 'qmx-lock-');
        self::assertIsString($path);
        $script = <<<'PHP'
namespace Qualimetrix\Core\FileTarget\Publication {
    function flock($handle, $operation) {
        $ok = \flock($handle, $operation);
        if ($ok && $operation === (LOCK_EX | LOCK_NB) && $GLOBALS['pid'] > 0) {
            $GLOBALS['inside'] = true;
            str_repeat('x', 64 * 1024 * 1024);
        }
        return $ok;
    }
}
namespace {
    use Qualimetrix\Core\FileTarget\Publication\HeldLock;
    use Qualimetrix\Core\FileTarget\Resolution\TargetPath;
    require $argv[1];
    $target = TargetPath::resolve($argv[2]);
    $pending = HeldLock::pending();
    $reserve = str_repeat('x', 1024 * 1024);
    [$a, $b] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
    $pid = pcntl_fork();
    if ($pid < 0) {
        exit(10);
    }
    if ($pid === 0) {
        fclose($a);
        stream_set_timeout($b, 5);
        if (fread($b, 1) !== 'R') {
            exit(11);
        }
        $lock = HeldLock::acquire(TargetPath::resolve($argv[2]), 0.5);
        $lock->release();
        fwrite($b, 'A');
        exit(0);
    }
    fclose($b);
    stream_set_timeout($a, 5);
    register_shutdown_function(static function () use ($pending, $a, $pid) {
        unset($GLOBALS['reserve']);
        $pending->release();
        try {
            fwrite($a, 'R');
            if (fread($a, 1) === 'A' && !empty($GLOBALS['inside'])) {
                echo 'acquired before diagnostics';
            }
        } finally {
            if (pcntl_waitpid($pid, $status, WNOHANG) === 0) {
                posix_kill($pid, SIGKILL);
                pcntl_waitpid($pid, $status);
            }
        }
    });
    $pending->acquireFor($target, 0.1);
}
PHP;
        try {
            $run = ChildProcess::run([\PHP_BINARY, '-d', 'memory_limit=32M', '-d', 'display_errors=stderr', '-r', $script, \dirname(__DIR__, 5) . '/vendor/autoload.php', $path]);
            self::assertNotSame(0, $run['exitCode']);
            self::assertStringContainsString('Allowed memory size', $run['stderr']);
            self::assertSame('acquired before diagnostics', $run['stdout'], $run['stderr']);
        } finally {
            unlink($path);
        }
    }

    #[Test]
    public function itCreatesAnAbsentLockAndLeavesItForFutureOwners(): void
    {
        $base = realpath(sys_get_temp_dir()) . '/qmx-lock-' . bin2hex(random_bytes(6));
        mkdir($base);
        $path = $base . '/lock';

        try {
            $lock = HeldLock::acquire(TargetPath::resolve($path), 0.2);
            self::assertFileExists($path);
            $lock->release();
            self::assertFileExists($path);
        } finally {
            unlink($path);
            rmdir($base);
        }
    }

    #[Test]
    public function itContendsOnTheLockAnotherPublisherCreatedAtTheJudgedName(): void
    {
        $base = realpath(sys_get_temp_dir()) . '/qmx-lock-' . bin2hex(random_bytes(6));
        mkdir($base, 0700);
        $path = $base . '/lock';
        $absent = TargetPath::resolve($path);
        $first = HeldLock::acquire(TargetPath::resolve($path), 0.2);
        try {
            $inode = fileinode($path);
            try {
                HeldLock::acquire($absent, 0.01);
                self::fail('The second writer bypassed the existing lock.');
            } catch (FileTargetFailure $failure) {
                self::assertSame(FileTargetFailureKind::Unopenable, $failure->kind);
                self::assertStringContainsString('another process', $failure->getMessage());
            }
            $first->release();
            $second = HeldLock::acquire($absent, 0.2);
            $second->release();
            self::assertSame($inode, fileinode($path));
        } finally {
            $first->release();
            unlink($path);
            rmdir($base);
        }
    }

    #[Test]
    public function itRefusesAFirstLockInAReplacementDirectory(): void
    {
        $base = realpath(sys_get_temp_dir()) . '/qmx-lock-' . bin2hex(random_bytes(6));
        mkdir($base, 0700);
        $absent = TargetPath::resolve($base . '/lock');
        rename($base, $base . '.old');
        mkdir($base, 0700);
        touch($base . '/lock');
        try {
            $this->expectException(FileTargetFailure::class);
            HeldLock::acquire($absent, 0.2);
        } finally {
            unlink($base . '/lock');
            rmdir($base);
            rmdir($base . '.old');
        }
    }

    #[Test]
    public function itRechecksTheNameAfterLosingTheCreationRace(): void
    {
        if (\DIRECTORY_SEPARATOR !== '/') {
            self::markTestSkipped('Requires symbolic links.');
        }
        $base = realpath(sys_get_temp_dir()) . '/qmx-lock-' . bin2hex(random_bytes(6));
        mkdir($base, 0700);
        touch($base . '/other');
        $script = <<<'PHP'
            namespace Qualimetrix\Core\FileTarget\Publication {
                function link($source, $destination) {
                    \symlink('other', $destination);
                    return false;
                }
            }
            namespace {
                require $argv[1];
                $target = \Qualimetrix\Core\FileTarget\Resolution\TargetPath::resolve($argv[2]);
                try {
                    \Qualimetrix\Core\FileTarget\Publication\HeldLock::acquire($target, 0.2);
                } catch (\Qualimetrix\Core\FileTarget\FileTargetFailure $error) {
                    echo $error->kind->name;
                }
            }
            PHP;
        try {
            $result = ChildProcess::run([\PHP_BINARY, '-r', $script, \dirname(__DIR__, 5) . '/vendor/autoload.php', $base . '/lock']);
            self::assertSame(0, $result['exitCode'], $result['stderr']);
            self::assertSame('IdentityChanged', $result['stdout']);
        } finally {
            unlink($base . '/lock');
            unlink($base . '/other');
            rmdir($base);
        }
    }

    #[Test]
    public function itOpensAnExistingLockWithoutChangingItsContent(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'qmx-lock-');
        self::assertIsString($path);
        file_put_contents($path, 'sentinel');

        try {
            $lock = HeldLock::acquire(TargetPath::resolve($path), 0.2);
            $lock->release();
            self::assertSame('sentinel', file_get_contents($path));
        } finally {
            unlink($path);
        }
    }

    #[Test]
    public function itStaysBoundToTheFirstLockWhileWaiting(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'qmx-lock-');
        self::assertIsString($path);
        $first = HeldLock::acquire(TargetPath::resolve($path), 0.2);
        $script = <<<'PHP'
            namespace Qualimetrix\Core\FileTarget\Publication {
                function usleep($duration) {
                    $path = $GLOBALS['argv'][2];
                    \rename($path, $path . '.previous');
                    \touch($path);
                }
            }
            namespace {
                require $argv[1];
                $target = \Qualimetrix\Core\FileTarget\Resolution\TargetPath::resolve($argv[2]);
                try {
                    \Qualimetrix\Core\FileTarget\Publication\HeldLock::acquire($target, 0.5);
                } catch (\Qualimetrix\Core\FileTarget\FileTargetFailure $error) {
                    echo $error->kind->name;
                }
            }
            PHP;
        try {
            $result = ChildProcess::run([\PHP_BINARY, '-r', $script, \dirname(__DIR__, 5) . '/vendor/autoload.php', $path]);
            self::assertSame(0, $result['exitCode'], $result['stderr']);
            self::assertSame('IdentityChanged', $result['stdout']);
        } finally {
            $first->release();
            if (is_file($path . '.previous')) {
                unlink($path . '.previous');
            }
            unlink($path);
        }
    }

    #[Test]
    public function itRefusesAChangedLockIdentityBeforeOpeningIt(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'qmx-lock-');
        self::assertIsString($path);
        file_put_contents($path, 'sentinel');
        $judged = TargetPath::resolve($path);
        rename($path, $path . '.original');
        file_put_contents($path, 'different lock');

        try {
            try {
                HeldLock::acquire($judged, 0.2);
                self::fail('Changed lock must be refused');
            } catch (FileTargetFailure $failure) {
                self::assertSame(FileTargetFailureKind::IdentityChanged, $failure->kind);
            }
            self::assertSame('different lock', file_get_contents($path));
            self::assertSame('sentinel', file_get_contents($path . '.original'));
        } finally {
            unlink($path . '.original');
            unlink($path);
        }
    }

    #[Test]
    public function itRefusesANativeLockErrorImmediatelyWithItsReason(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'qmx-lock-');
        self::assertIsString($path);
        $root = \dirname(__DIR__, 5);
        $script = <<<'PHP'
namespace Qualimetrix\Core\FileTarget\Publication {
    function flock($handle, int $operation): bool
    {
        if ($operation === (\LOCK_EX | \LOCK_NB)) {
            $GLOBALS['lock_attempts'] = ($GLOBALS['lock_attempts'] ?? 0) + 1;
            \trigger_error('Bad file descriptor from qmx probe', \E_USER_WARNING);

            return false;
        }

        return true;
    }
}
namespace {
    require $argv[1];
    $kind = null;
    $message = null;
    try {
        \Qualimetrix\Core\FileTarget\Publication\HeldLock::acquire(
            \Qualimetrix\Core\FileTarget\Resolution\TargetPath::resolve($argv[2]),
            0.05,
        );
    } catch (\Qualimetrix\Core\FileTarget\FileTargetFailure $failure) {
        $kind = $failure->kind->name;
        $message = $failure->getMessage();
    }
    echo \json_encode(['attempts' => $GLOBALS['lock_attempts'] ?? 0, 'kind' => $kind, 'message' => $message]);
}
PHP;

        try {
            $run = ChildProcess::run([\PHP_BINARY, '-r', $script, $root . '/vendor/autoload.php', $path]);
            self::assertSame(0, $run['exitCode'], $run['stderr']);
            $result = json_decode($run['stdout'], true, 512, \JSON_THROW_ON_ERROR);
            self::assertSame('Unopenable', $result['kind']);
            self::assertSame(1, $result['attempts'], 'A native hard error must not be retried as contention.');
            self::assertStringContainsString('Bad file descriptor', $result['message']);
        } finally {
            unlink($path);
        }
    }

    #[Test]
    public function itKeepsWaitingForTheLockWhenWallClockJumpsForward(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'qmx-lock-');
        self::assertIsString($path);
        file_put_contents($path, 'sentinel');
        $root = \dirname(__DIR__, 5);
        $script = <<<'PHP'
namespace Qualimetrix\Core\FileTarget\Publication {
    function microtime(bool $asFloat = false): float
    {
        $GLOBALS['wall_calls'] = ($GLOBALS['wall_calls'] ?? 0) + 1;

        return $GLOBALS['wall_calls'] === 1 ? 100.0 : 10000.0;
    }

    function hrtime(bool $asNumber = false): int
    {
        $GLOBALS['mono_calls'] = ($GLOBALS['mono_calls'] ?? 0) + 1;

        return $GLOBALS['mono_calls'] * 1000000;
    }

    function flock($handle, int $operation): bool
    {
        if ($operation === (\LOCK_EX | \LOCK_NB)) {
            $GLOBALS['attempts'] = ($GLOBALS['attempts'] ?? 0) + 1;

            return $GLOBALS['attempts'] >= 3;
        }

        return true;
    }
}

namespace {
    require $argv[1];
    $lock = null;
    $kind = null;
    try {
        $lock = \Qualimetrix\Core\FileTarget\Publication\HeldLock::acquire(
            \Qualimetrix\Core\FileTarget\Resolution\TargetPath::resolve($argv[2]),
            0.05,
        );
    } catch (\Qualimetrix\Core\FileTarget\FileTargetFailure $failure) {
        $kind = $failure->kind->name;
    } finally {
        $lock?->release();
    }

    echo \json_encode(['acquired' => $lock !== null, 'attempts' => $GLOBALS['attempts'] ?? 0, 'kind' => $kind]);
}
PHP;

        try {
            $run = ChildProcess::run([\PHP_BINARY, '-r', $script, $root . '/vendor/autoload.php', $path]);
            self::assertSame(0, $run['exitCode'], $run['stderr']);
            $result = json_decode($run['stdout'], true, 512, \JSON_THROW_ON_ERROR);
            self::assertTrue($result['acquired'], (string) $result['kind']);
            self::assertSame(3, $result['attempts']);
            self::assertSame('sentinel', file_get_contents($path));
        } finally {
            unlink($path);
        }
    }
}
