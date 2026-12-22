<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Cache\Integration\Snapshot;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\SnapshotRoot;
use Qualimetrix\Subprocess\ChildProcess;

require_once \dirname(__DIR__, 5) . '/scripts/subprocess/ChildProcess.php';

#[CoversClass(SnapshotRoot::class)]
final class RootProcessTest extends TestCase
{
    private string $parent;

    protected function setUp(): void
    {
        if (!\function_exists('pcntl_fork') || !\function_exists('pcntl_alarm') || !\function_exists('posix_kill') || !\function_exists('posix_geteuid')) {
            self::markTestSkipped('Requires POSIX processes');
        }
        $this->parent = realpath(sys_get_temp_dir()) . '/qmx-root-' . bin2hex(random_bytes(12));
        mkdir($this->parent, 0700);
        chmod($this->parent, 0700);
    }

    protected function tearDown(): void
    {
        if (!isset($this->parent)) {
            return;
        }
        $directory = $this->parent . '/qmx-history-v1';
        if (is_dir($directory)) {
            $names = scandir($directory);
            self::assertIsArray($names);
            foreach ($names as $name) {
                if ($name !== '.' && $name !== '..') {
                    unlink($directory . '/' . $name);
                }
            }
            rmdir($directory);
        }
        rmdir($this->parent);
    }

    /** @return iterable<string, array{string}> */
    public static function cuts(): iterable
    {
        yield 'election' => ['mkdir'];
        foreach (['writers', 'catalog', 'state'] as $name) {
            foreach (['create', 'link', 'discard'] as $action) {
                yield "$action $name" => ["$action:$name"];
            }
        }
        yield 'catalog release' => ['unlock:catalog'];
        yield 'barrier release' => ['unlock:writers'];
        yield 'handoff' => ['returned'];
    }

    #[Test]
    #[DataProvider('modes')]
    public function itClosesOnlyItsOwnControlStreamsAcrossNestedCalls(string $mode): void
    {
        $this->probe(<<<'PHP'
function controls() {
    $files = [];
    foreach (get_resources('stream') as $id => $stream) {
        $uri = stream_get_meta_data($stream)['uri'] ?? '';
        if (dirname($uri) === $GLOBALS['directory']) {
            $files[$id] = basename($uri);
        }
    }
    ksort($files);
    return $files;
}
attempt('initialize');
check(controls() === [], 'initializer leaked control streams');
$sentinel = fopen("$directory/state", 're');
$before = controls();
check(array_values($before) === ['state'], 'missing independent stream');
$owner = pending();
try {
    $owner->$scenario(0);
    $held = controls();
    $opened = array_values(array_diff_key($held, $before));
    sort($opened);
    check($opened === ['catalog', 'writers'], 'wrong held streams');
    attempt('enterWriter', RootRefusal::Busy);
    check(controls() === $held, 'nested refusal changed control streams');
    $owner->assertActive();
    $onUnlock = static function ($role) use ($owner) {
        if ($role === 'catalog') {
            $owner->release();
            $GLOBALS['nested'] = controls();
        }
    };
} finally {
    $owner->release();
}
check(isset($nested) && $nested === $held, 'nested release changed control streams');
check(controls() === $before, 'release changed the initial stream set');
fclose($sentinel);
PHP, $mode);
    }

    #[Test]
    public function itElectsOneCreatorAmongSimultaneousMkdirAttempts(): void
    {
        $this->probe(<<<'PHP'
[$coordinator, $worker] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
[$start, $gate] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
$pids = [];
for ($i = 0; $i < 3; ++$i) {
    $pid = pcntl_fork();
    check($pid >= 0, 'fork failed');
    if ($pid !== 0) {
        $pids[] = $pid;
        continue;
    }
    pcntl_alarm(5);
    fclose($coordinator);
    fclose($start);
    $beforeMkdir = static function () use ($worker, $gate) {
        check(fwrite($worker, 'R') === 1, 'ready failed');
        // Closing the start endpoint broadcasts EOF to all contenders.
        check(fread($gate, 1) === '' && feof($gate), 'missing start');
    };
    $onCut = static function ($event) use ($worker) {
        if ($event === 'mkdir') {
            $GLOBALS['won'] = true;
            check(fwrite($worker, 'W') === 1, 'winner signal failed');
            check(fread($worker, 1) === 'P', 'premature publication');
        }
        check(isset($GLOBALS['won']), "loser mutated the root: $event");
    };
    $owner = pending();
    try {
        $owner->initialize(0);
        check(isset($won), 'loser initialized the empty root');
    } catch (RootFailure $failure) {
        check(!isset($won) && $failure->reason === RootRefusal::Incomplete, $failure->getMessage());
        check(fwrite($worker, 'L') === 1, 'loser signal failed');
    } finally {
        $owner->release();
    }
    exit(0);
}
fclose($worker);
fclose($gate);
stream_set_timeout($coordinator, 3);
try {
    check(stream_get_contents($coordinator, 3) === 'RRR', 'mkdir barrier failed');
    fclose($start);
    $results = str_split(stream_get_contents($coordinator, 3));
    sort($results);
    check($results === ['L', 'L', 'W'], 'unexpected election: ' . implode($results));
    check(array_keys(inventory()) === ['.'], 'published before handoff');
    check(fwrite($coordinator, 'P') === 1, 'winner release failed');
} finally {
    if (is_resource($start)) {
        fclose($start);
    }
    fclose($coordinator);
    $ok = true;
    foreach ($pids as $pid) {
        $ok = pcntl_waitpid($pid, $status) === $pid && pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0 && $ok;
    }
}
check($ok, 'competitor failed');
attempt('enterExclusive');
PHP);
    }

    /** @return iterable<string, array{string}> */
    public static function controls(): iterable
    {
        yield from self::locks();
        yield 'marker' => ['state'];
    }

    #[Test]
    #[DataProvider('controls')]
    public function itPreservesLinkedControlsWhenStageRemovalFails(string $role): void
    {
        $this->probe(<<<'PHP'
$onCut = static function ($event) use ($scenario) {
    if ($event === "link:$scenario") {
        $GLOBALS['failDiscard'] = true;
    }
};
$owner = pending();
try {
    $owner->initialize(0);
    throw new RuntimeException('ignored failed discard');
} catch (RootFailure $failure) {
    check($failure->reason === RootRefusal::Unavailable, $failure->getMessage());
    check(!$owner->completed() && $owner->cleanupFailed(), 'lost discard failure');
} finally {
    unset($onCut, $failDiscard);
    $owner->release();
}
check(isset($residue), 'missing discard attempt');
$before = inventory();
$names = ['.', $residue, 'writers'];
if ($scenario !== 'writers') {
    $names[] = 'catalog';
}
if ($scenario === 'state') {
    $names[] = 'state';
}
sort($names);
check(array_keys($before) === $names, 'unexpected stranded controls');
check($before[$residue] === $before[$scenario] && $before[$scenario][2] === 2, 'missing linked stage');
foreach (['initialize', 'enterWriter', 'enterExclusive'] as $method) {
    attempt($method, RootRefusal::Incomplete);
    check(inventory() === $before, "changed stranded controls: $method");
}
PHP, $role);
    }

    /** @return iterable<string, array{string}> */
    public static function stateCuts(): iterable
    {
        yield 'before link' => ['create:state'];
        yield 'inside link' => ['link:state'];
        yield 'after link' => ['discard:state'];
    }

    #[Test]
    #[DataProvider('stateCuts')]
    public function itCompletesHandoffBeforeReportingCancellationDuringStatePublication(string $cut): void
    {
        $this->probe(<<<'PHP'
$owner = pending();
$onCut = static function ($event) use ($scenario, $owner) {
    if ($event === $scenario) {
        $owner->cancel();
        $GLOBALS['protected'] = !available('writers') && !available('catalog');
    }
};
try {
    $owner->initialize(0);
    throw new RuntimeException('ignored cancellation');
} catch (RootFailure $failure) {
    check($failure->reason === RootRefusal::Cancelled, $failure->getMessage());
    check($protected ?? false, 'missing protected cancellation');
    check($owner->completed() && !$owner->cleanupFailed(), 'incomplete handoff');
    check(available('writers') && available('catalog'), 'initializer retained locks');
} finally {
    unset($onCut);
    $owner->release();
}
$before = inventory();
attempt('enterWriter');
attempt('enterExclusive');
check($before === inventory(), 'changed generation after cancellation');
PHP, $cut);
    }

    #[Test]
    #[DataProvider('cuts')]
    public function itOnlyReopensCompleteControlsAfterKillingTheCreator(string $cut): void
    {
        $this->probe(<<<'PHP'
$status = forkAndWait(function () use ($scenario) {
    $GLOBALS['onCut'] = static function ($event) use ($scenario) {
        if ($event === $scenario) {
            posix_kill(posix_getpid(), SIGKILL);
        }
    };
    $GLOBALS['onUnlock'] = static fn($role) => cut("unlock:$role");
    $creator = pending();
    try {
        $creator->initialize(0);
        check(available('writers') && available('catalog'), 'initializer retained locks');
        cut('returned');
    } finally {
        $creator->release();
    }
});
check(pcntl_wifsignaled($status) && pcntl_wtermsig($status) === SIGKILL, 'missed crash point');
$before = inventory();
$complete = in_array($scenario, ['discard:state', 'unlock:catalog', 'unlock:writers', 'returned'], true);
foreach (['initialize', 'enterWriter', 'enterExclusive'] as $method) {
    attempt($method, $complete ? null : RootRefusal::Incomplete);
    check(inventory() === $before, "changed interrupted inventory: $method");
}
PHP, $cut);
    }

    #[Test]
    public function itRejectsAnotherInitializerWhileTheWinnerIsStillInMkdir(): void
    {
        $this->probe(<<<'PHP'
$onCut = static function ($event) {
    if ($event !== 'mkdir') {
        return;
    }
    $before = inventory();
    competitor(static function () {
        attempt('initialize', RootRefusal::Incomplete);
        attempt('enterWriter', RootRefusal::Incomplete);
    });
    check(inventory() === $before, 'competitor changed the live empty directory');
    $GLOBALS['observed'] = true;
};
attempt('initialize');
check(isset($observed), 'mkdir not observed');
$before = inventory();
competitor(static fn() => attempt('initialize'));
check($before === inventory(), 'reinitialized a complete root');
PHP);
    }

    #[Test]
    #[TestWith(['mode'])]
    #[TestWith(['cwd'])]
    #[TestWith(['late'])]
    public function itRechecksDirectoryAuthorityAfterClosingState(string $change): void
    {
        $this->probe(<<<'PHP'
attempt('initialize');
$cwd = getcwd();
foreach (['initialize', 'enterWriter', 'enterExclusive', 'assertActive'] as $method) {
    $owner = pending();
    if ($method === 'assertActive') {
        $owner->enterWriter(0);
    }
    $afterStateClose = static function () use ($scenario, $directory) {
        if ($scenario === 'late') {
            $GLOBALS['onMarker'] = static fn() => chmod($directory, 0755);
            return;
        }
        check($scenario === 'mode' ? chmod($directory, 0755) : chdir($directory), 'change failed');
    };
    try {
        if ($method === 'assertActive') {
            $owner->assertActive();
        } else {
            $owner->$method(0);
        }
        throw new RuntimeException("unexpected success: $method");
    } catch (RootFailure $failure) {
        check($failure->reason === RootRefusal::Unsafe, $failure->getMessage());
        check(available('writers') && available('catalog'), 'cleanup stopped early');
    } finally {
        unset($afterStateClose, $onMarker);
        $owner->release();
        chdir($cwd);
        chmod($directory, 0700);
    }
}
attempt('enterExclusive');
PHP, $change);
    }

    #[Test]
    #[TestWith(['writers'])]
    #[TestWith(['catalog'])]
    public function itPreservesTheFirstExplicitCleanupCauseAlongsideSilentFailure(string $throwing): void
    {
        $this->probe(<<<'PHP'
attempt('initialize');
$owner = pending();
$owner->enterWriter(0);
$cause = new RuntimeException('unlock interrupted');
$seen = [];
$onUnlock = static function ($role) use ($scenario, $cause, &$seen) {
    $seen[] = $role;
    if ($role === $scenario) {
        throw $cause;
    }
    return false;
};
try {
    $owner->release();
    throw new RuntimeException('missing cleanup failure');
} catch (RootFailure $failure) {
    check($seen === ['catalog', 'writers'], 'incomplete cleanup');
    check($owner->cleanupFailed() && $failure->getPrevious() === $cause, 'lost explicit failure');
}
unset($onUnlock);
attempt('enterExclusive');
PHP, $throwing);
    }

    #[Test]
    public function itKeepsTheCallersFailureDuringSilentUnlockFailure(): void
    {
        $this->probe(<<<'PHP'
attempt('initialize');
$owner = pending();
$owner->enterExclusive(0);
$silentUnlock = 'writers';
$primary = new RuntimeException('external work');
$first = null;
try {
    throw $primary;
} catch (RuntimeException $error) {
    $first = $error;
} finally {
    try {
        $owner->release();
    } catch (RootFailure $failure) {
        check($failure->reason === RootRefusal::Unavailable, 'wrong cleanup reason');
        $first ??= $failure;
        $reported = true;
    }
}
check($first === $primary && isset($reported) && $owner->cleanupFailed(), 'lost independent outcomes');
unset($silentUnlock);
attempt('enterExclusive');
PHP);
    }

    #[Test]
    #[TestWith(['held', 'throw'])]
    #[TestWith(['acquiring', 'throw'])]
    #[TestWith(['held', 'silent'])]
    #[TestWith(['acquiring', 'silent'])]
    public function itReportsUnlockFailureAlongsideFailedCatalogVerification(string $phase, string $fault): void
    {
        $this->probe(<<<'PHP'
attempt('initialize');
$owner = pending();
$replace = static function ($role) use ($directory) {
    if ($role === 'catalog') {
        check(rename("$directory/catalog", "$directory/saved"), 'rename failed');
        $GLOBALS['replaced'] = true;
    }
};
$onUnlock = static function ($role) use ($event) {
    if ($role === 'catalog') {
        $GLOBALS['injected'] = true;
        if ($event === 'silent') {
            return false;
        }
        throw new RuntimeException('injected unlock failure');
    }
};
try {
    if ($scenario === 'acquiring') {
        $onLocked = $replace;
        $owner->enterWriter(0);
        throw new RuntimeException('acquisition unexpectedly succeeded');
    }
    $owner->enterWriter(0);
    check(!$owner->cleanupFailed(), 'premature cleanup failure');
    $replace('catalog');
    $owner->assertActive();
    throw new RuntimeException('accepted missing catalog');
} catch (RootFailure $failure) {
    check($failure->reason === RootRefusal::Unsafe, $failure->getMessage());
    check(isset($replaced, $injected), 'missing injection');
    check($owner->cleanupFailed(), 'lost automatic release failure');
    check(available('writers') && available('saved'), 'cleanup stopped early');
} finally {
    unset($onLocked, $onUnlock);
    $owner->release();
    if (isset($replaced)) {
        rename("$directory/saved", "$directory/catalog");
    }
}
attempt('enterExclusive');
PHP, $phase, $fault);
    }

    #[Test]
    public function itRejectsShortReadsAndStateReplacementDuringClose(): void
    {
        $this->probe(<<<'PHP'
attempt('initialize');
$shortRead = true;
attempt('enterWriter', RootRefusal::Unavailable);
unset($shortRead);
$afterStateClose = static function () use ($directory) {
    rename("$directory/state", "$directory/saved");
    copy("$directory/saved", "$directory/state");
    chmod("$directory/state", 0600);
};
try {
    attempt('enterExclusive', RootRefusal::Unsafe);
} finally {
    unset($afterStateClose);
    rename("$directory/saved", "$directory/state");
}
attempt('enterExclusive');
PHP);
    }

    #[Test]
    public function itNeverMistakesItsOwnDirectoryForARivalAfterRepeatedChurn(): void
    {
        $this->probe(<<<'PHP'
$onCut = static function ($event) use ($parent) {
    if ($event === 'mkdir') {
        $GLOBALS['afterScan'] = static function () use ($parent) {
            mkdir("$parent/ast-v1");
            $GLOBALS['afterScan'] = static function () use ($parent) {
                $GLOBALS['afterScan'] = static fn() => rmdir("$parent/ast-v1");
            };
        };
    }
};
attempt('initialize', RootRefusal::Unstable);
check(scandir($directory) === ['.', '..'], 'unexpected control');
attempt('initialize', RootRefusal::Incomplete);
PHP);
    }

    #[Test]
    public function itAllowsOneAstDetachBetweenParentScansAfterElection(): void
    {
        $this->probe(<<<'PHP'
mkdir($parent . '/ast-v1');
$onCut = static function ($event) use ($parent) {
    if ($event === 'mkdir') {
        $GLOBALS['afterScan'] = static function () use ($parent) {
            check(rename("$parent/ast-v1", "$parent/.clearing-0123456789abcdef"), 'detach failed');
            $GLOBALS['detached'] = true;
        };
    }
};
attempt('initialize');
check(isset($detached), 'missing concurrent AST detach');
check(rmdir("$parent/.clearing-0123456789abcdef"), 'AST directory changed');
attempt('enterWriter');
PHP);
    }

    #[Test]
    public function itDoesNotPublishAfterLosingTheMkdirElection(): void
    {
        $this->probe(<<<'PHP'
$beforeMkdir = static function () {
    competitor(static fn() => attempt('initialize'));
    $GLOBALS['winner'] = inventory();
};
$onCut = static fn($event) => throw new RuntimeException("loser mutated the root: $event");
$loser = pending();
try {
    $state = $loser->initialize(0);
    check($state->encode() === file_get_contents("$directory/state"), 'wrong handoff');
} finally {
    $loser->release();
}
check(isset($winner) && $winner === inventory(), 'did not retain the winning generation');
PHP);
    }

    /** @return iterable<string, array{string}> */
    public static function modes(): iterable
    {
        yield 'writer' => ['enterWriter'];
        yield 'exclusive' => ['enterExclusive'];
    }

    #[Test]
    #[DataProvider('modes')]
    public function itFencesInheritedOwnershipAndKeepsBothLocksThroughCancellation(string $mode): void
    {
        $this->probe(<<<'PHP'
attempt('initialize');
$owner = pending();
try {
    $owner->$scenario(0);
    competitor(static function () use ($owner, $scenario) {
        try {
            $owner->assertActive();
            throw new RuntimeException('inherited authority');
        } catch (RootFailure $failure) {
            check($failure->reason === RootRefusal::Unsafe, 'unexpected inherited refusal');
        } finally {
            $owner->release();
        }
        check(available('writers', LOCK_SH) === ($scenario === 'enterWriter'), 'wrong barrier mode');
        check(!available('catalog', LOCK_SH), 'catalog not exclusive');
        attempt('enterWriter', RootRefusal::Busy);
        attempt('enterExclusive', RootRefusal::Busy);
    });
    $owner->assertActive();
    $owner->cancel();
    $owner->cancel();
    check(!available('writers') && !available('catalog'), 'held cancellation released locks');
} finally {
    $owner->release();
}
competitor(static fn() => attempt('enterExclusive'));
PHP, $mode);
    }

    /** @return iterable<string, array{string, string}> */
    public static function releases(): iterable
    {
        foreach (self::modes() as $mode => [$method]) {
            foreach (['release', 'writers', 'catalog'] as $event) {
                yield "$mode: $event" => [$method, $event];
            }
        }
    }

    #[Test]
    #[DataProvider('releases')]
    public function itKeepsTheOriginalBarrierUntilCatalogCloseEvenOnReentry(string $mode, string $event): void
    {
        $this->probe(<<<'PHP'
attempt('initialize');
$owner = pending();
$events = [];
try {
    $owner->$scenario(0);
    // Independent opens remain attached to the original inodes across a rename.
    $w = fopen("$directory/writers", 're');
    $c = fopen("$directory/catalog", 're');
    $onUnlock = static function ($role) use ($owner, &$events, $w, $c) {
        $events[] = "unlock:$role";
        if ($role === 'catalog') {
            $owner->cancel();
            $owner->release();
            $owner->cancel();
        }
        $events[] = [canLock($w), canLock($c)];
    };
    $onClose = static function ($role) use (&$events, $w, $c) {
        $events[] = "closed:$role";
        $events[] = [canLock($w), canLock($c)];
    };
    if ($event === 'release') {
        $owner->release();
    } else {
        rename("$directory/$event", "$directory/lost");
        try {
            $owner->assertActive();
            throw new RuntimeException("accepted lost $event");
        } catch (RootFailure $failure) {
            check($failure->reason !== RootRefusal::Cancelled, 'reentry masked identity failure');
        } finally {
            rename("$directory/lost", "$directory/$event");
        }
    }
    check($events === [
        'unlock:catalog', [false, false], 'closed:catalog', [false, true],
        'unlock:writers', [false, true], 'closed:writers', [true, true],
    ], json_encode($events));
    fclose($w);
    fclose($c);
} finally {
    unset($onUnlock, $onClose);
    $owner->release();
}
attempt('enterExclusive');
PHP, $mode, $event);
    }

    /** @return iterable<string, array{string}> */
    public static function locks(): iterable
    {
        yield 'barrier' => ['writers'];
        yield 'metadata' => ['catalog'];
    }

    #[Test]
    #[DataProvider('locks')]
    public function itNeverRepairsBootstrapAfterUnsupportedLocking(string $role): void
    {
        $this->probe(<<<'PHP'
$unsupported = $scenario;
attempt('initialize', RootRefusal::Unavailable);
check(isset($failedLock), 'flock was never attempted');
unset($unsupported);
check(available('writers') && available('catalog'), 'unsupported lock left ownership behind');
$before = inventory();
check(array_keys($before) === ['.', 'catalog', 'writers'], 'unexpected bootstrap cut');
competitor(static fn() => attempt('initialize', RootRefusal::Incomplete));
check($before === inventory(), 'repaired unsupported root');
PHP, $role);
    }

    #[Test]
    #[DataProvider('locks')]
    public function itDefersReentrantReleaseDuringAcquisition(string $role): void
    {
        $this->probe(<<<'PHP'
attempt('initialize');
$owner = pending();
$onLocked = static function ($role) use ($scenario, $owner) {
    if ($role === $scenario) {
        $owner->release();
        $owner->cancel();
        $GLOBALS['during'] = [available('writers'), available('catalog')];
    }
};
try {
    $owner->enterWriter(0);
    throw new RuntimeException('acquisition ignored cancellation');
} catch (RootFailure $failure) {
    check($failure->reason === RootRefusal::Cancelled, $failure->getMessage());
    check($during === [false, $scenario === 'writers'], 'locks released inside acquisition');
    check(available('writers') && available('catalog'), 'cancelled operation leaked locks');
} finally {
    unset($onLocked);
    $owner->release();
}
attempt('enterExclusive');
PHP, $role);
    }

    #[Test]
    #[DataProvider('modes')]
    public function itPreservesHeldCancellationWhenCatalogUnlockFails(string $mode): void
    {
        $this->probe(<<<'PHP'
attempt('initialize');
$owner = pending();
$owner->$scenario(0);
$owner->cancel();
$onUnlock = static function ($role) {
    if ($role === 'catalog') {
        throw new RuntimeException('injected unlock failure');
    }
};
try {
    $owner->release();
    throw new RuntimeException('lost cleanup failure');
} catch (RootFailure $failure) {
    check($failure->reason === RootRefusal::Cancelled, $failure->getMessage());
    check($owner->completed() && $owner->cleanupFailed(), 'lost independent outcomes');
    check(available('writers') && available('catalog'), 'cleanup stopped early');
} finally {
    unset($onUnlock);
    $owner->release();
}
attempt('enterExclusive');
PHP, $mode);
    }

    #[Test]
    public function itFinishesElectedBootstrapAndRetainsCancellationAcrossUnlockFailure(): void
    {
        $this->probe(<<<'PHP'
$owner = pending();
$onCut = static function ($event) use ($owner) {
    if ($event === 'mkdir') {
        $owner->cancel();
    }
};
$onUnlock = static function ($role) use ($owner) {
    if ($role === 'catalog') {
        $owner->cancel();
        $owner->release();
        throw new RuntimeException('injected unlock failure');
    }
};
try {
    $owner->initialize(0);
    throw new RuntimeException('ignored cancellation');
} catch (RootFailure $failure) {
    check($failure->reason === RootRefusal::Cancelled, $failure->getMessage());
    check($owner->completed() && $owner->cleanupFailed(), 'lost independent outcomes');
    check(available('writers') && available('catalog'), 'cleanup stopped early');
} finally {
    unset($onCut, $onUnlock);
    $owner->release();
}
attempt('enterExclusive');
PHP);
    }

    private function probe(string $body, string $scenario = '', string $event = ''): void
    {
        $script = <<<'PHP'
namespace Qualimetrix\Infrastructure\Cache\Snapshot\Root;

function lstat($path) {
    if (isset($GLOBALS['onMarker']) && basename($path) === 'state') {
        \Probe\check($GLOBALS['onMarker'](), 'late mode change failed');
    }
    return \lstat($path);
}

function stream_get_contents($handle, $limit) {
    $bytes = \stream_get_contents($handle, $limit);
    return isset($GLOBALS['shortRead']) ? substr($bytes, 0, -1) : $bytes;
}

function fclose($handle) {
    $closed = \fclose($handle);
    if (isset($GLOBALS['afterStateClose'])) {
        $GLOBALS['afterStateClose']();
    }
    return $closed;
}

function closedir($handle) {
    \closedir($handle);
    if (isset($GLOBALS['afterScan'])) {
        $action = $GLOBALS['afterScan'];
        unset($GLOBALS['afterScan']);
        $action();
    }
}

function mkdir(...$args) {
    if (isset($GLOBALS['beforeMkdir'])) {
        $GLOBALS['beforeMkdir']();
    }
    $ok = \mkdir(...$args);
    if ($ok) {
        \Probe\cut('mkdir');
    }
    return $ok;
}

namespace Qualimetrix\Core\FileTarget;

function fopen($path, $mode) {
    static $index = 0;
    $handle = \fopen($path, $mode);
    if ($handle && str_starts_with($mode, 'x')) {
        $GLOBALS['stage'] = ['writers', 'catalog', 'state'][$index++];
        \Probe\cut('create:' . $GLOBALS['stage']);
    }
    return $handle;
}
function unlink($path) {
    if (isset($GLOBALS['failDiscard'])) {
        $GLOBALS['residue'] = basename($path);
        return false;
    }
    $ok = \unlink($path);
    if ($ok) {
        \Probe\cut('discard:' . $GLOBALS['stage']);
    }
    return $ok;
}

namespace Qualimetrix\Core\FileTarget\Publication;

function link($source, $path) {
    $ok = \link($source, $path);
    if ($ok) {
        \Probe\cut('link:' . basename($path));
    }
    return $ok;
}
function flock($handle, $operation, &$blocked = null) {
    global $onUnlock, $onLocked, $unsupported;
    $role = basename(stream_get_meta_data($handle)['uri']);
    if ($operation === LOCK_UN) {
        if (($GLOBALS['silentUnlock'] ?? null) === $role) {
            return false;
        }
        if (isset($onUnlock) && $onUnlock($role) === false) {
            return false;
        }
    } elseif ($unsupported === $role) {
        $GLOBALS['failedLock'] = true;
        $blocked = 0;
        return false;
    }
    $ok = \flock($handle, $operation, $blocked);
    if ($ok && $operation !== LOCK_UN && isset($onLocked)) {
        $onLocked($role);
    }
    return $ok;
}
function fclose($handle) {
    global $onClose;
    $role = basename(stream_get_meta_data($handle)['uri']);
    $closed = \fclose($handle);
    if (isset($onClose)) {
        $onClose($role);
    }
    return $closed;
}

namespace Probe;

use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootFailure;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootRefusal;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\SnapshotRoot;
use RuntimeException;

function check($ok, $message) {
    if (!$ok) {
        throw new RuntimeException($message);
    }
}
function cut($event) {
    if (isset($GLOBALS['onCut'])) {
        $GLOBALS['onCut']($event);
    }
}
function pending() {
    return SnapshotRoot::pending(AbsolutePath::fromString($GLOBALS['parent']), AbsolutePath::fromString(getcwd()));
}
function attempt($method, $expected = null) {
    $root = pending();
    try {
        $root->$method(0);
        check($expected === null, "unexpected success: $method");
        if ($method !== 'initialize') {
            $root->assertActive();
        }
    } catch (RootFailure $failure) {
        check($failure->reason === $expected, "$method: " . $failure->getMessage());
    } finally {
        $root->release();
    }
}
function inventory() {
    global $directory;
    clearstatcache(true);
    $entries = [];
    foreach (scandir($directory) as $name) {
        if ($name !== '..') {
            $path = "$directory/$name";
            $s = lstat($path);
            $entries[$name] = [$s['ino'], $s['mode'], $s['nlink'], $name === '.' ? '' : file_get_contents($path)];
        }
    }
    return $entries;
}
function forkAndWait($work) {
    $pid = pcntl_fork();
    check($pid >= 0, 'fork failed');
    if ($pid === 0) {
        pcntl_alarm(5);
        unset($GLOBALS['beforeMkdir'], $GLOBALS['onCut']);
        $work();
        exit(0);
    }
    check(pcntl_waitpid($pid, $status) === $pid, 'wait failed');
    return $status;
}
function competitor($work) {
    $status = forkAndWait($work);
    check(pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0, 'competitor failed');
}
function canLock($handle, $mode = LOCK_EX) {
    if (!flock($handle, $mode | LOCK_NB, $blocked)) {
        check($blocked === 1, 'lock probe failed');
        return false;
    }
    check(flock($handle, LOCK_UN), 'probe unlock failed');
    return true;
}
function available($name, $mode = LOCK_EX) {
    $handle = fopen($GLOBALS['directory'] . '/' . $name, 're');
    try {
        return canLock($handle, $mode);
    } finally {
        fclose($handle);
    }
}

pcntl_alarm(12);
require $argv[1];
[, , $parent, $scenario, $event] = $argv;
$directory = $parent . '/qmx-history-v1';
PHP;
        $run = ChildProcess::run([
            \PHP_BINARY, '-d', 'display_errors=stderr', '-r', $script . "\n" . $body . "\necho 'ok';",
            \dirname(__DIR__, 5) . '/vendor/autoload.php', $this->parent, $scenario, $event,
        ]);
        self::assertSame(0, $run['exitCode'], $run['stderr']);
        self::assertSame('ok', $run['stdout'], $run['stderr']);
        self::assertSame('', $run['stderr']);
    }
}
