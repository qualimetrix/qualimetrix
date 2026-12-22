<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Core\FileTarget\Unit\Publication;

use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Core\FileTarget\FileTargetFailure;
use Qualimetrix\Core\FileTarget\FileTargetFailureKind;
use Qualimetrix\Core\FileTarget\PrivateGroup\PrivateGroupMembership;
use Qualimetrix\Core\FileTarget\Publication\HeldLock;
use Qualimetrix\Core\FileTarget\Publication\LockFile;
use Qualimetrix\Core\FileTarget\Resolution\ResolvedTarget;
use Qualimetrix\Core\FileTarget\Resolution\TargetPath;
use Qualimetrix\Subprocess\ChildProcess;

require_once \dirname(__DIR__, 5) . '/scripts/subprocess/ChildProcess.php';

#[CoversClass(HeldLock::class)]
#[CoversClass(LockFile::class)]
final class HeldLockTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $directory = realpath(sys_get_temp_dir()) . '/qmx-lock-' . bin2hex(random_bytes(12));
        mkdir($directory, 0700);
        $this->path = $directory . '/lock';
        file_put_contents($this->path, 'sentinel');
        chmod($this->path, 0400);
    }

    protected function tearDown(): void
    {
        foreach ([$this->path, $this->path . '.original', $this->path . '.alias'] as $name) {
            if (is_link($name) || file_exists($name)) {
                unlink($name);
            }
        }
        rmdir(\dirname($this->path));
    }

    /** @return iterable<string, array{string, int}> */
    public static function existingModes(): iterable
    {
        yield 'shared' => ['acquireSharedExisting', \LOCK_SH];
        yield 'exclusive' => ['acquireExclusiveExisting', \LOCK_EX];
    }

    /** @return iterable<string, array{string, int}> */
    public static function allModes(): iterable
    {
        yield from self::existingModes();
        yield 'ordinary' => ['acquireFor', \LOCK_EX];
    }

    /** @return iterable<string, array{string}> */
    public static function existingMethods(): iterable
    {
        foreach (self::existingModes() as $name => [$method]) {
            yield $name => [$method];
        }
    }

    private static function refuses(callable $operation, ?FileTargetFailureKind $kind = null): FileTargetFailure
    {
        try {
            $operation();
            self::fail('Expected file target refusal');
        } catch (FileTargetFailure $failure) {
            if ($kind !== null) {
                self::assertSame($kind, $failure->kind, $failure->getMessage());
            }

            return $failure;
        }
    }

    private function assertTerminal(HeldLock $lock, string $method): void
    {
        $target = TargetPath::resolve($this->path);
        self::refuses($lock->assertHeld(...), FileTargetFailureKind::IdentityChanged);
        self::refuses(static fn() => self::attemptLock($lock, $method, $target), FileTargetFailureKind::IdentityChanged);
        $lock->release();
        $lock->release();
    }

    private static function attemptLock(HeldLock $lock, string $method, ResolvedTarget $target, float $timeout = 0): void
    {
        match ($method) {
            'acquireSharedExisting' => $lock->acquireSharedExisting($target, $timeout),
            'acquireExclusiveExisting' => $lock->acquireExclusiveExisting($target, $timeout),
            default => throw new LogicException('Unexpected lock method: ' . $method),
        };
    }

    private static function acquire(string $method, ResolvedTarget $target): HeldLock
    {
        $lock = HeldLock::pending();
        self::attemptLock($lock, $method, $target);
        $lock->assertHeld();

        return $lock;
    }

    #[Test]
    #[DataProvider('existingModes')]
    public function itAllowsOnlyCompatibleIndependentOpens(string $method, int $mode): void
    {
        $target = TargetPath::resolve($this->path);
        $first = self::acquire($method, $target);
        try {
            $first->acquireExclusiveExisting($target, 0);
            self::fail('Cannot acquire twice or promote a shared lock');
        } catch (LogicException) {
            $first->assertHeld();
        }

        foreach (self::existingModes() as [$other, $otherMode]) {
            if ($mode === \LOCK_SH && $otherMode === \LOCK_SH) {
                $second = self::acquire($other, $target);
                $first->assertHeld();
                $second->release();
                continue;
            }
            $second = HeldLock::pending();
            self::refuses(static fn() => self::attemptLock($second, $other, $target), FileTargetFailureKind::LockBusy);
            $this->assertTerminal($second, $other);
        }
        $first->release();
        $this->assertTerminal($first, $method);
        self::acquire('acquireExclusiveExisting', $target)->release();
        clearstatcache();
        self::assertSame(0400, fileperms($this->path) & 0777);
        self::assertSame('sentinel', file_get_contents($this->path));
    }

    #[Test]
    #[DataProvider('existingMethods')]
    public function itConsumesInvalidWaitsBeforeOpeningAndRefusesInactiveOwners(string $method): void
    {
        $target = TargetPath::resolve($this->path);
        $pending = HeldLock::pending();
        self::refuses($pending->assertHeld(...), FileTargetFailureKind::IdentityChanged);
        $pending->release();
        $this->assertTerminal($pending, $method);
        $ordinary = HeldLock::acquire($target, 0);
        self::refuses($ordinary->assertHeld(...), FileTargetFailureKind::IdentityChanged);
        $ordinary->release();

        $zero = HeldLock::pending();
        self::attemptLock($zero, $method, $target, -0.0);
        $zero->assertHeld();
        $zero->release();

        foreach ([-0.1, \INF, -\INF, \NAN] as $timeout) {
            $lock = HeldLock::pending();
            rename($this->path, $this->path . '.original');
            try {
                self::attemptLock($lock, $method, $target, $timeout);
                self::fail('Invalid wait accepted');
            } catch (InvalidArgumentException) {
                // A stale judgement would have failed differently.
            } finally {
                rename($this->path . '.original', $this->path);
            }
            $this->assertTerminal($lock, $method);
            self::acquire($method, $target)->release();
        }
    }

    #[Test]
    #[DataProvider('existingMethods')]
    public function itRequiresAnExistingLiteralPhysicalName(string $method): void
    {
        $alias = $this->path . '.alias';
        symlink($this->path, $alias);
        $absent = $this->path . '.missing';
        $cwd = getcwd();
        self::assertIsString($cwd);
        chdir(\dirname($this->path));
        try {
            foreach ([$absent, $alias, 'file://' . $this->path, 'php://stdout', 'lock', \dirname($this->path) . '/./lock'] as $name) {
                $target = TargetPath::resolve($name);
                $lock = HeldLock::pending();
                self::refuses(static fn() => self::attemptLock($lock, $method, $target));
                $this->assertTerminal($lock, $method);
            }
        } finally {
            chdir($cwd);
        }
        self::assertFileDoesNotExist($absent);
        self::assertTrue(is_link($alias));
        self::assertSame('sentinel', file_get_contents($this->path));
    }

    #[Test]
    #[DataProvider('existingMethods')]
    public function itFencesReplacementBeforeAndAfterAcquisition(string $method): void
    {
        $target = TargetPath::resolve($this->path);
        foreach ([false, true] as $held) {
            $lock = $held ? self::acquire($method, $target) : HeldLock::pending();
            rename($this->path, $this->path . '.original');
            file_put_contents($this->path, 'replacement');
            self::refuses(
                $held ? $lock->assertHeld(...) : static fn() => self::attemptLock($lock, $method, $target),
                FileTargetFailureKind::IdentityChanged,
            );
            self::assertSame('replacement', file_get_contents($this->path));
            rename($this->path . '.original', $this->path);
            self::acquire('acquireExclusiveExisting', $target)->release();
            $this->assertTerminal($lock, $method);
        }
    }

    #[Test]
    #[DataProvider('existingMethods')]
    public function itRechecksTheParentEvenWithTheSameInode(string $method): void
    {
        $target = TargetPath::resolve($this->path);
        $dir = \dirname($this->path);
        foreach ([false, true] as $replace) {
            $lock = self::acquire($method, $target);
            rename($dir, $dir . '.original');
            try {
                if ($replace) {
                    mkdir($dir, 0700);
                    link($dir . '.original/lock', $this->path);
                }
                $failure = self::refuses($lock->assertHeld(...), FileTargetFailureKind::IdentityChanged);
                if (!$replace) {
                    self::assertNotSame('', $failure->detail);
                }
            } finally {
                if ($replace) {
                    unlink($this->path);
                    rmdir($dir);
                }
                rename($dir . '.original', $dir);
            }
            self::acquire('acquireExclusiveExisting', $target)->release();
            $this->assertTerminal($lock, $method);
        }
    }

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
    #[DataProvider('allModes')]
    public function itReleasesDuringExhaustionInsideFlockBeforeSendingDiagnostics(string $method, int $mode): void
    {
        self::requireProcesses();
        $script = <<<'PHP'
namespace Qualimetrix\Core\FileTarget\Publication {
    function flock($handle, $operation, &$blocked = null) {
        $ok = \flock($handle, $operation, $blocked);
        if ($ok && $operation === ((int) $GLOBALS['argv'][4] | LOCK_NB) && $GLOBALS['pid'] > 0) {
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
    pcntl_alarm(10);
    $target = TargetPath::resolve($argv[2]);
    $pending = HeldLock::pending();
    $reserve = str_repeat('x', 1024 * 1024);
    [$a, $b] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
    $pid = pcntl_fork();
    if ($pid < 0) {
        exit(10);
    }
    if ($pid === 0) {
        pcntl_alarm(8);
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
    $pending->{$argv[3]}($target, 0.1);
}
PHP;
        $run = ChildProcess::run([\PHP_BINARY, '-d', 'memory_limit=32M', '-d', 'display_errors=stderr', '-r', $script, \dirname(__DIR__, 5) . '/vendor/autoload.php', $this->path, $method, (string) $mode]);
        self::assertNotSame(0, $run['exitCode']);
        self::assertStringContainsString('Allowed memory size', $run['stderr']);
        self::assertSame('acquired before diagnostics', $run['stdout'], $run['stderr']);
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
    public function itCannotCreateAnOrdinaryLockAfterReleaseDuringPathResolution(): void
    {
        $parent = \dirname($this->path);
        $directory = $parent . '/sub';
        mkdir($directory, 0700);
        chmod($parent, 0770);
        $name = $directory . '/absent';
        $lock = HeldLock::pending();
        $membership = new class ($lock) implements PrivateGroupMembership {
            public int $calls = 0;
            public int $releaseAt = -1;

            public function __construct(private HeldLock $lock) {}

            public function isPrivatePrimaryGroup(int $effectiveUid, int $groupId): bool
            {
                if (++$this->calls === $this->releaseAt) {
                    $this->lock->release();
                }

                return true;
            }
        };
        try {
            $target = TargetPath::resolve($name, $membership);
            self::assertGreaterThan(0, $membership->calls);
            // Interrupt the second walk in acquisition, after the initial identity check.
            $membership->releaseAt = 2 * $membership->calls + 1;
            self::refuses(static fn() => $lock->acquireFor($target, 0), FileTargetFailureKind::IdentityChanged);
            self::assertGreaterThanOrEqual($membership->releaseAt, $membership->calls);
            self::assertFileDoesNotExist($name);
        } finally {
            $lock->release();
            if (file_exists($name)) {
                unlink($name);
            }
            rmdir($directory);
        }
    }

    #[Test]
    public function itChecksOwnershipBeforeLinkingButNeverRemovesAnAlreadyLinkedLock(): void
    {
        $this->probe('acquireFor', \LOCK_EX, <<<'PHP'
namespace Qualimetrix\Core\FileTarget;
function fopen($name, $flags) {
    $handle = \fopen($name, $flags);
    if ($flags === 'x+e' && ($GLOBALS['cut'] ?? null) === 'temporary') {
        $GLOBALS['pending']->release();
    }
    return $handle;
}
namespace Qualimetrix\Core\FileTarget\Publication;
function link($source, $name) {
    ++$GLOBALS['links'];
    $linked = \link($source, $name);
    if ($GLOBALS['cut'] === 'linked') {
        $GLOBALS['pending']->release();
    }
    return $linked;
}
namespace Probe;
use Qualimetrix\Core\FileTarget\Publication\HeldLock;
use Qualimetrix\Core\FileTarget\Resolution\TargetPath;
foreach (['temporary', 'linked'] as $cut) {
    $name = $path . '.absent';
    $pending = HeldLock::pending();
    $links = 0;
    try {
        refusal(fn() => $pending->acquireFor(TargetPath::resolve($name), 0), 'IdentityChanged');
        check($links === (int) ($cut === 'linked') && $attempts === 0, 'publication after release');
        check(file_exists($name) === ($cut === 'linked'), 'unexpected lock name');
        check(glob(dirname($path) . '/.qmx-*') === [], 'temporary name survived');
    } finally {
        if (file_exists($name)) unlink($name);
    }
}
PHP);
    }

    #[Test]
    public function itRefusesReleaseDuringAnOrdinaryLockAttemptBeforeUsingTheHandleAgain(): void
    {
        $this->probe('acquireFor', \LOCK_EX, <<<'PHP'
foreach ([true, false] as $success) {
    $lock = HeldLock::pending();
    $acquire = static function ($handle, $operation, &$blocked) use ($lock, $success) {
        if ($success) {
            check(flock($handle, $operation, $blocked), 'acquisition failed');
        } else {
            $blocked = 1;
        }
        $lock->release();
        return $success;
    };
    refusal(fn() => $lock->acquireFor($target, 0), 'IdentityChanged');
    terminal($lock);
}
PHP);
    }

    #[Test]
    public function itPreservesTheCreationFailureWhenDiscardAlsoFails(): void
    {
        $this->probe('acquireFor', \LOCK_EX, <<<'PHP'
namespace Qualimetrix\Core\FileTarget;
function unlink($name) {
    if ($name !== ($GLOBALS['lockSibling'] ?? null)) {
        return \unlink($name);
    }
    ++$GLOBALS['discards'];
    return false;
}
namespace Qualimetrix\Core\FileTarget\Publication;
function link($source, $name) {
    $GLOBALS['lockSibling'] = $source;
    return !$GLOBALS['failLink'] && \link($source, $name);
}
namespace Probe;
use Qualimetrix\Core\FileTarget\Publication\HeldLock;
use Qualimetrix\Core\FileTarget\Resolution\TargetPath;
foreach ([true, false] as $failLink) {
    $name = $path . '.absent';
    $lockSibling = null;
    $discards = 0;
    try {
        refusal(fn() => HeldLock::acquire(TargetPath::resolve($name), 0), $failLink ? 'NoHardLinks' : 'Unopenable');
        check($discards === 1 && file_exists($name) === !$failLink, 'wrong cleanup path');
    } finally {
        if (file_exists($name)) unlink($name);
        if ($lockSibling !== null && file_exists($lockSibling)) unlink($lockSibling);
    }
}
PHP);
    }

    #[Test]
    public function itAcceptsAnOrdinaryLockCreatedByAnotherWriterBetweenAttempts(): void
    {
        $this->probe('acquireFor', \LOCK_EX, <<<'PHP'
unlink($path);
$absent = TargetPath::resolve($path);
$onClock = static function () use ($path, &$rival) {
    $rival = fopen($path, 'x+');
    check(fwrite($rival, 'sentinel') === 8 && fflush($rival), 'missing rival bytes');
    check(flock($rival, LOCK_EX | LOCK_NB), 'rival did not acquire');
};
$delay = static function () use (&$rival) {
    fclose($rival);
};
$lock = HeldLock::acquire($absent, 0.05);
check($attempts === 2, 'expected a retry after concurrent creation');
$lock->release();
HeldLock::acquire(TargetPath::resolve($path), -0.1)->release();
PHP);
    }

    #[Test]
    public function itStillReportsOrdinaryContentionAsUnopenable(): void
    {
        $target = TargetPath::resolve($this->path);
        $owner = HeldLock::acquire($target, 0);
        try {
            self::refuses(static fn() => HeldLock::acquire($target, 0), FileTargetFailureKind::Unopenable);
        } finally {
            $owner->release();
        }
    }

    #[Test]
    #[DataProvider('allModes')]
    public function itRefusesANativeLockErrorImmediatelyWithItsReason(string $method, int $mode): void
    {
        $this->probe($method, $mode, <<<'PHP'
foreach ([null, 'Bad file descriptor from qmx probe', 'would block'] as $warning) {
    $attempts = 0;
    $acquire = static function ($handle, $operation, &$blocked) use ($warning) {
        $blocked = 0;
        if ($warning !== null) {
            trigger_error($warning, E_USER_WARNING);
        }
        return false;
    };
    $lock = HeldLock::pending();
    $error = refusal(fn() => $lock->$method($target, 0.05), $ordinary ? 'Unopenable' : 'LockFailed');
    check($attempts === 1, 'retried native error');
    check($error->detail !== '' && ($warning === null || str_contains($error->detail, $warning)), 'lost cause');
    terminal($lock);
}
PHP);
    }

    #[Test]
    #[DataProvider('allModes')]
    public function itKeepsWaitingForTheLockWhenWallClockJumpsForward(string $method, int $mode): void
    {
        $this->probe($method, $mode, <<<'PHP'
$acquire = static function ($handle, $operation, &$blocked) {
    if ($GLOBALS['attempts'] < 3) {
        trigger_error('unrelated warning', E_USER_WARNING);
        $blocked = 1;
        return false;
    }
    return flock($handle, $operation, $blocked);
};
$lock = HeldLock::pending();
$lock->$method($target, 0.05);
check($attempts === 3 && ($ordinary || $opens === 1), 'wrong retry or reopen count');
$lock->release();
PHP);
    }

    #[Test]
    #[DataProvider('allModes')]
    public function itGivesReleasePriorityOverTheFinalContentionTimeout(string $method, int $mode): void
    {
        $this->probe($method, $mode, <<<'PHP'
$lock = HeldLock::pending();
$rival = fopen($path, 'r');
check(flock($rival, LOCK_EX | LOCK_NB), 'rival did not acquire');
$delay = static function ($us) use ($lock, $ordinary, &$now, &$onClock) {
    $now += $us * 1000;
    if ($ordinary) {
        $lock->release();
    } else {
        // Existing-only acquisition verifies the descriptor again before consulting the clock.
        $onClock = $lock->release(...);
    }
};
refusal(fn() => $lock->$method($target, 0.001), 'IdentityChanged');
check($attempts === 1 && $now >= 1000000, 'missed final timeout');
fclose($rival);
terminal($lock);
PHP);
    }

    #[Test]
    #[DataProvider('existingModes')]
    public function itVerifiesTheLastContendedAttemptAndCapsTheWait(string $method, int $mode): void
    {
        $this->probe($method, $mode, <<<'PHP'
foreach (['zero', 'swap', 'deadline', 'swap during delay', 'swap before retry'] as $case) {
    $lock = HeldLock::pending();
    $rival = fopen($path, 'r');
    check(flock($rival, LOCK_EX | LOCK_NB), 'rival did not acquire');
    $attempts = $opens = $now = 0;
    $delays = [];
    $acquire = static function ($handle, $operation, &$blocked) use ($case, $path) {
        check(!flock($handle, $operation, $blocked) && $blocked === 1, 'not contended');
        if ($case === 'swap') {
            swap($path);
        }
        return false;
    };
    $delay = static function ($us) use ($case, $path, &$delays, &$now) {
        $delays[] = $us;
        if (str_starts_with($case, 'swap during') || $case === 'swap before retry') {
            swap($path);
        }
        $now += $case === 'swap before retry' ? 1000 : 5000000;
    };
    $timeout = in_array($case, ['zero', 'swap'], true) ? 0 : 0.004;
    $changed = str_starts_with($case, 'swap');
    refusal(fn() => $lock->$method($target, $timeout), $changed ? 'IdentityChanged' : 'LockBusy');
    check($attempts === 1 && $opens === 1, $case);
    check($timeout === 0 ? !$delays : count($delays) === 1 && $delays[0] > 0 && $delays[0] <= 4000, 'delay');
    if ($changed) {
        rename($path . '.original', $path);
    }
    fclose($rival);
    terminal($lock);
}
PHP);
    }

    #[Test]
    #[DataProvider('allModes')]
    public function itClosesWithoutUnlockingIfReleasedDuringOpen(string $method, int $mode): void
    {
        $this->probe($method, $mode, <<<'PHP'
$lock = HeldLock::pending();
$unlocks = $closes = 0;
$open = static function ($path, $flags) use ($lock) {
    $handle = fopen($path, $flags);
    $lock->release();
    return $handle;
};
$unlock = static function () use (&$unlocks) {
    ++$unlocks;
    return true;
};
$close = static function ($handle) use (&$closes) {
    ++$closes;
    return fclose($handle);
};
refusal(fn() => $lock->$method($target, 0), 'IdentityChanged');
terminal($lock);
check($attempts === 0 && $unlocks === 0 && $closes === 1, 'unexpected lock or cleanup count');
PHP);
    }

    #[Test]
    #[DataProvider('existingModes')]
    public function itChecksTheOpenedDescriptorAndNeverPublishesAnInFlightLock(string $method, int $mode): void
    {
        $this->probe($method, $mode, <<<'PHP'
foreach (['open failure', 'wrong descriptor', 'zero inode', 'stream', 'release'] as $case) {
    $lock = HeldLock::pending();
    $attempts = 0;
    $open = static fn($name, $flags) => match ($case) {
        'open failure' => false,
        'wrong descriptor' => tmpfile(),
        default => fopen($name, $flags),
    };
    $stat = static function ($handle) use ($case) {
        $facts = fstat($handle);
        if ($case === 'zero inode') {
            $facts['ino'] = 0;
        } elseif ($case === 'stream') {
            $facts['mode'] = 0010000;
        }
        return $facts;
    };
    $acquire = static function ($handle, $operation, &$blocked) use ($lock) {
        check(flock($handle, $operation, $blocked), 'expected real acquisition');
        refusal($lock->assertHeld(...), 'IdentityChanged');
        $lock->release();
        return true;
    };
    refusal(fn() => $lock->$method($target, 0), $case === 'open failure' ? 'Unopenable' : 'IdentityChanged');
    check($attempts === (int) ($case === 'release'), $case);
    terminal($lock);
}
PHP);
    }

    #[Test]
    #[DataProvider('allModes')]
    public function itRemembersSilentCleanupFailuresWithoutChangingRelease(string $method, int $mode): void
    {
        $this->probe($method, $mode, <<<'PHP'
foreach (['none', 'unlock', 'close'] as $fault) {
    $lock = HeldLock::pending();
    $unlock = static fn($handle) => $fault !== 'unlock' && flock($handle, LOCK_UN);
    $close = static fn($handle) => fclose($handle) && $fault !== 'close';
    $lock->$method($target, 0);
    check(!$lock->cleanupFailed(), 'premature cleanup failure');
    $lock->release();
    $lock->release();
    check($lock->cleanupFailed() === ($fault !== 'none'), 'wrong cleanup outcome: ' . $fault);
    independent();
}
PHP);
    }

    #[Test]
    #[DataProvider('existingModes')]
    public function itReportsSilentUnlockFailureAfterAutomaticRelease(string $method, int $mode): void
    {
        $this->probe($method, $mode, <<<'PHP'
$lock = HeldLock::pending();
$lock->$method($target, 0);
$unlock = static fn() => false;
swap($path);
refusal($lock->assertHeld(...), 'IdentityChanged');
check($lock->cleanupFailed(), 'lost automatic unlock failure');
rename($path . '.original', $path);
terminal($lock);
PHP);
    }

    #[Test]
    public function itRemembersCleanupAcrossOrdinaryRetries(): void
    {
        $this->probe('acquireFor', \LOCK_EX, <<<'PHP'
$lock = HeldLock::pending();
$acquire = static function ($handle, $operation, &$blocked) {
    if ($GLOBALS['attempts'] === 1) {
        $blocked = 1;
        return false;
    }
    return flock($handle, $operation, $blocked);
};
$close = static fn($handle) => fclose($handle) && $GLOBALS['attempts'] !== 1;
$lock->acquireFor($target, 1);
check($attempts === 2 && $lock->cleanupFailed(), 'lost retry cleanup');
$lock->release();
check($lock->cleanupFailed(), 'successful release erased cleanup');
independent();
PHP);
    }

    #[Test]
    #[DataProvider('existingModes')]
    public function itClosesOnceOnReentryAndPreservesTheFirstFailure(string $method, int $mode): void
    {
        $this->probe($method, $mode, <<<'PHP'
foreach (['verification', 'recheck', 'explicit', 'destructor'] as $case) {
    $lock = HeldLock::pending();
    $closes = $unlocks = 0;
    $first = new RuntimeException('unlock');
    $weak = WeakReference::create($lock);
    $unlock = static function () use (&$unlocks, $first, $weak) {
        check(++$unlocks === 1, 'duplicate unlock');
        $weak->get()?->release();
        throw $first;
    };
    $close = static function ($handle) use (&$closes) {
        ++$closes;
        fclose($handle);
        throw new RuntimeException('close');
    };
    $acquire = static function ($handle, $operation, &$blocked) use ($case, $path) {
        check(flock($handle, $operation, $blocked), 'expected real acquisition');
        if ($case === 'verification') {
            swap($path);
        }
        return true;
    };
    if ($case === 'verification') {
        refusal(fn() => $lock->$method($target, 0), 'IdentityChanged');
    } else {
        $lock->$method($target, 0);
        if ($case === 'recheck') {
            swap($path);
            refusal($lock->assertHeld(...), 'IdentityChanged');
        } elseif ($case === 'explicit') {
            try {
                $lock->release();
                throw new RuntimeException('missing unlock failure');
            } catch (Throwable $e) {
                check($e === $first, 'masked unlock failure');
            }
        } else {
            unset($lock);
        }
    }
    if (file_exists($path . '.original')) {
        rename($path . '.original', $path);
    }
    if (isset($lock)) {
        terminal($lock);
        check($lock->cleanupFailed(), 'forgot release exception');
    } else {
        independent();
    }
    check($unlocks === 1 && $closes === 1, $case);
}
PHP);
    }

    #[Test]
    #[DataProvider('allModes')]
    public function itPreservesTheFirstFailureAcrossSignalDelivery(string $method, int $mode): void
    {
        self::requireProcesses();
        $this->probe($method, $mode, <<<'PHP'
pcntl_async_signals(false);
$cancel = new RuntimeException('cancel');
pcntl_signal(SIGUSR1, static fn() => throw $cancel);
function interrupt(): never {
    check(posix_kill(getmypid(), SIGUSR1), 'signal not sent');
    pcntl_signal_dispatch();
    throw new RuntimeException('signal not dispatched');
}
foreach ($ordinary ? ['busy'] : ['busy', 'success', 'unlock'] as $case) {
    $lock = HeldLock::pending();
    $rival = fopen($path, 'r');
    if ($case === 'busy') {
        check(flock($rival, LOCK_EX | LOCK_NB), 'rival did not acquire');
    }
    $acquire = static function ($handle, $operation, &$blocked) use ($case, $path) {
        $ok = flock($handle, $operation, $blocked);
        check($case === 'busy' ? !$ok && $blocked === 1 : $ok, 'unexpected native result');
        if ($case === 'unlock') {
            swap($path);
            return true;
        }
        interrupt();
    };
    $interrupted = false;
    $unlock = static function ($handle) use ($case, &$interrupted) {
        if ($case === 'unlock') {
            check(flock($handle, LOCK_UN), 'unlock failed before signal');
            try {
                interrupt();
            } catch (Throwable $e) {
                $interrupted = $e === $GLOBALS['cancel'];
                throw $e;
            }
        }
        return flock($handle, LOCK_UN);
    };
    if ($case === 'unlock') {
        refusal(fn() => $lock->$method($target, 0), 'IdentityChanged');
        check($interrupted, 'missing cleanup interruption');
        check($lock->cleanupFailed(), 'missing interrupted cleanup');
        rename($path . '.original', $path);
    } else {
        try {
            $lock->$method($target, 0.1);
            throw new RuntimeException('missing cancellation');
        } catch (Throwable $e) {
            check($e === $cancel, 'masked cancellation: ' . $e->getMessage());
        }
    }
    fclose($rival);
    terminal($lock);
}
PHP);
    }

    #[Test]
    #[DataProvider('allModes')]
    public function itClosesInheritedHandlesWithoutUnlockingTheParent(string $method, int $mode): void
    {
        self::requireProcesses();
        $this->probe($method, $mode, <<<'PHP'
$lock = HeldLock::pending();
$foreign = HeldLock::pending();
$lock->$method($target, 0);
$pid = pcntl_fork();
check($pid >= 0, 'fork failed');
if ($pid === 0) {
    pcntl_alarm(5);
    $closes = 0;
    $close = static function ($handle) use (&$closes) {
        ++$closes;
        return fclose($handle);
    };
    refusal(fn() => $foreign->$method($target, 0), 'IdentityChanged');
    if (!$ordinary) {
        refusal($lock->assertHeld(...), 'IdentityChanged');
    }
    $lock->release();
    check($closes === 1, 'child did not close its copy');
    check(!$lock->cleanupFailed(), 'child mistook skipped unlock for failure');
    exit(0);
}
check(pcntl_waitpid($pid, $status) === $pid && pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0, 'child failed');
$other = fopen($path, 'r');
check(!flock($other, LOCK_EX | LOCK_NB, $blocked) && $blocked === 1, 'child unlocked parent');
fclose($other);
if (!$ordinary) {
    $lock->assertHeld();
}
$lock->release();
independent();
PHP);
    }

    #[Test]
    #[DataProvider('existingModes')]
    public function itKeepsTheInheritedLockUntilTheSurvivorClosesIt(string $method, int $mode): void
    {
        self::requireProcesses();
        $this->probe($method, $mode, <<<'PHP'
[$supervisor, $survivor] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
$owner = pcntl_fork();
check($owner >= 0, 'owner fork failed');
if ($owner === 0) {
    pcntl_alarm(6);
    fclose($supervisor);
    $lock = HeldLock::pending();
    $lock->$method($target, 0);
    $child = pcntl_fork();
    check($child >= 0, 'survivor fork failed');
    if ($child > 0) {
        // Avoid shutdown functions and destructors in the original owner.
        posix_kill(getmypid(), SIGKILL);
        exit(1);
    }
    pcntl_alarm(8);
    stream_set_timeout($survivor, 5);
    check(fread($survivor, 1) === 'C', 'missing close request');
    $lock->release();
    fwrite($survivor, 'D');
    check(fread($survivor, 1) === 'A', 'missing acquisition confirmation');
    exit(0);
}
fclose($survivor);
stream_set_timeout($supervisor, 5);
check(pcntl_waitpid($owner, $status) === $owner && pcntl_wifsignaled($status) && pcntl_wtermsig($status) === SIGKILL, 'owner did not die');
$other = fopen($path, 'r');
check(!flock($other, LOCK_EX | LOCK_NB, $blocked) && $blocked === 1, 'lost inherited lock');
fclose($other);
fwrite($supervisor, 'C');
check(fread($supervisor, 1) === 'D', 'missing close confirmation');
independent();
fwrite($supervisor, 'A');
PHP);
    }

    private static function requireProcesses(): void
    {
        if (!\function_exists('pcntl_fork') || !\function_exists('posix_kill') || !\function_exists('pcntl_alarm')) {
            self::markTestSkipped('Requires POSIX processes');
        }
    }

    private function probe(string $method, int $mode, string $body): void
    {
        $script = <<<'PHP'
namespace Qualimetrix\Core\FileTarget\Publication;

function fopen($path, $flags) {
    global $opens, $open;
    ++$opens;
    \Probe\check($flags === 're', 'expected read-only close-on-exec');
    return isset($open) ? $open($path, $flags) : \fopen($path, $flags);
}
function fstat($handle) {
    global $stat;
    return isset($stat) ? $stat($handle) : \fstat($handle);
}
function flock($handle, $operation, &$blocked = null) {
    global $acquire, $attempts, $unlock, $mode;
    if ($operation === LOCK_UN) {
        return isset($unlock) ? $unlock($handle) : \flock($handle, $operation, $blocked);
    }
    \Probe\check($operation === ($mode | LOCK_NB) && ++$attempts <= 5, 'unexpected lock attempt');
    return isset($acquire) ? $acquire($handle, $operation, $blocked) : \flock($handle, $operation, $blocked);
}
function fclose($handle) {
    global $close;
    return isset($close) ? $close($handle) : \fclose($handle);
}
function microtime($asFloat = false) {
    static $calls = 0;
    return ++$calls === 1 ? 100.0 : 10000.0;
}
function hrtime($asNumber = false) {
    if (isset($GLOBALS['onClock'])) {
        $callback = $GLOBALS['onClock'];
        unset($GLOBALS['onClock']);
        $callback();
    }
    return $GLOBALS['now'];
}
function usleep($us) {
    global $delay, $now;
    if (isset($delay)) {
        $delay($us);
    } else {
        $now += $us * 1000;
    }
}

namespace Probe;

use Qualimetrix\Core\FileTarget\FileTargetFailure;
use Qualimetrix\Core\FileTarget\Publication\HeldLock;
use Qualimetrix\Core\FileTarget\Resolution\TargetPath;
use RuntimeException;
use Throwable;
use WeakReference;

function check($ok, $message) {
    if (!$ok) {
        throw new RuntimeException($message);
    }
}
function refusal($operation, $kind) {
    try {
        $operation();
    } catch (FileTargetFailure $e) {
        check($e->kind->name === $kind, "Expected $kind: " . $e->getMessage());
        return $e;
    }
    throw new RuntimeException("Expected $kind");
}
function swap($path) {
    check(rename($path, $path . '.original'), 'rename failed');
    check(file_put_contents($path, 'replacement') > 0, 'replacement failed');
}
function independent() {
    global $path, $target;
    check($target->sameAs(TargetPath::resolve($path)), 'original not restored');
    $other = fopen($path, 'r');
    check(flock($other, LOCK_EX | LOCK_NB), 'original still locked');
    fclose($other);
}
function terminal($lock) {
    global $method, $target;
    independent();
    refusal($lock->assertHeld(...), 'IdentityChanged');
    refusal(fn() => $lock->$method($target, 0), 'IdentityChanged');
    $lock->release();
    $lock->release();
}
require $argv[1];
[, , $path, $method, $mode] = $argv;
$mode = (int) $mode;
$target = TargetPath::resolve($path);
$ordinary = $method === 'acquireFor';
$attempts = $opens = $now = 0;
if (function_exists('pcntl_alarm')) {
    pcntl_alarm(10);
}
PHP;
        $run = ChildProcess::run([\PHP_BINARY, '-d', 'display_errors=stderr', '-r', $script . "\n" . $body . "\necho 'ok';", \dirname(__DIR__, 5) . '/vendor/autoload.php', $this->path, $method, (string) $mode]);
        self::assertSame(0, $run['exitCode'], $run['stderr']);
        self::assertSame('ok', $run['stdout'], $run['stderr']);
        self::assertSame('', $run['stderr']);
        self::assertSame('sentinel', file_get_contents($this->path));
    }
}
