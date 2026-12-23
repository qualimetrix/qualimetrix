<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Cache\Integration\Snapshot;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\PublicationLease;
use Qualimetrix\Subprocess\ChildProcess;

require_once \dirname(__DIR__, 5) . '/scripts/subprocess/ChildProcess.php';

#[CoversClass(PublicationLease::class)]
final class PublicationLeaseTest extends TestCase
{
    #[Test]
    #[TestWith(['initialize'])]
    #[TestWith(['enterWriter'])]
    #[TestWith(['enterExclusive'])]
    #[TestWith(['enter'])]
    public function itOpensTheReplacementLedgerAfterCatalogAcquisition(string $operation): void
    {
        $this->probe(<<<'PHP'
$subject = $fault === 'enter' ? $lease : SnapshotRoot::pending($base, $cwd);
$beforeCatalog = static function () {
    global $events;
    check($events === [] && !isset($GLOBALS['expectedLedger']), 'unexpected preflight activity');
    replaceLedgerUnderCatalog();
};
$subject->$fault(0);
unset($beforeCatalog);
check(isset($expectedLedger), 'missed catalog acquisition');
validated(true, $fault === 'initialize', $fault === 'initialize');
if ($fault !== 'initialize') {
    $events = [];
    $subject->assertActive();
    validated();
    $subject->release();
}
PHP, 'enter', $operation);
    }

    #[Test]
    public function itRereadsTheCurrentLedgerOnEveryRejoinAndCleanup(): void
    {
        $this->probe(<<<'PHP'
foreach (['reenterCatalog', 'enterCleanup'] as $method) {
    $events = [];
    $lease->leaveCatalog();
    validated(false, true);
    $events = [];
    replaceLedgerUnderCatalog();
    $lease->assertBarrier();
    check($events === [], 'barrier inspected documents');
    locks(false);
    $lease->$method(0);
    validated(true);
    $events = [];
    $method === 'enterCleanup' ? $lease->assertCleanup() : $lease->assertActive();
    validated();
}
PHP, 'interval');
    }

    /** @return iterable<string, array{string, string}> */
    public static function interruptions(): iterable
    {
        foreach (['precheck', 'drop', 'rejoin', 'cleanup', 'assertCleanup'] as $phase) {
            foreach (['cancel', 'release'] as $action) {
                yield "$phase: $action" => [$phase, $action];
            }
        }
    }

    #[Test]
    #[DataProvider('interruptions')]
    public function itDefersReentrantInterruptionToTheOwningTransition(string $phase, string $action): void
    {
        $this->probe(<<<'PHP'
if (in_array($phase, ['rejoin', 'cleanup'], true)) {
    $lease->leaveCatalog();
} elseif ($phase === 'assertCleanup') {
    $lease->enterCleanup(0);
}
$events = [];
$cut = match ($phase) {
    'drop' => 'unlock',
    'rejoin', 'cleanup' => 'locked',
    default => 'stateRead',
};
$inject = static function ($event) use ($cut, $lease, $fault) {
    if ($event !== $cut || isset($GLOBALS['hit'])) {
        return;
    }
    $GLOBALS['hit'] = $event;
    $lease->$fault();
    denied(fn() => $lease->enterCleanup(0));
    locks(true);
    $GLOBALS['returned'] = true;
};
if ($phase === 'cleanup') {
    $lease->enterCleanup(0);
} elseif ($phase === 'assertCleanup') {
    $lease->assertCleanup();
} else {
    refused(RootRefusal::Cancelled, $phase === 'rejoin'
        ? fn() => $lease->reenterCatalog(0)
        : fn() => $lease->leaveCatalog());
}
unset($inject);
check(($hit ?? null) === $cut && isset($returned), "missed interruption: $phase");
validated(in_array($phase, ['rejoin', 'cleanup'], true), $phase === 'drop');
$pair = $phase !== 'drop';
locks($pair);
if ($phase !== 'cleanup' && $phase !== 'assertCleanup') {
    refused(RootRefusal::Cancelled, $pair ? fn() => $lease->assertActive() : fn() => $lease->assertBarrier());
    locks($pair);
    $events = [];
    $lease->enterCleanup(0);
    validated(!$pair);
}
$events = [];
$lease->assertCleanup();
validated();
locks(true);
check(!$lease->cleanupFailed(), 'spurious cleanup failure');
PHP, $phase, $action);
    }

    /** @return iterable<string, array{string, string}> */
    public static function unlockFailures(): iterable
    {
        foreach (['drop', 'rejoin', 'cleanup'] as $phase) {
            foreach (['false', 'throw'] as $fault) {
                yield "$phase: $fault" => [$phase, $fault];
            }
        }
    }

    #[Test]
    #[DataProvider('unlockFailures')]
    public function itPoisonsOnFailedCatalogUnlockEvenAfterNativeContention(string $phase, string $fault): void
    {
        $this->probe(<<<'PHP'
if ($phase !== 'drop') {
    $lease->leaveCatalog();
    check(flock($m, LOCK_EX | LOCK_NB), 'cannot establish contention');
}
$events = [];
$failUnlock = $fault;
$operation = match ($phase) {
    'drop' => fn() => $lease->leaveCatalog(),
    'rejoin' => fn() => $lease->reenterCatalog(0),
    'cleanup' => fn() => $lease->enterCleanup(0),
};
refused($phase === 'drop' ? RootRefusal::Unavailable : RootRefusal::Busy, $operation);
unset($failUnlock);
check(($injected ?? null) === $fault, "missed $fault during $phase");
if ($phase !== 'drop') {
    check($events === ['busy', 'unlock', 'closed'], 'wrong contention path: ' . json_encode($events));
    check(flock($m, LOCK_UN), 'cannot release competitor');
} else {
    check(array_slice($events, -2) === ['unlock', 'closed'], 'drop did not close M');
}
check($lease->cleanupFailed(), 'lost secondary failure');
poisoned();
unset($watch);
$lease->release();
check($lease->cleanupFailed(), 'release erased cleanup outcome');
PHP, $phase, $fault);
    }

    /** @return iterable<string, array{string, string}> */
    public static function integrityLosses(): iterable
    {
        foreach (['enter', 'leave', 'rejoin', 'cleanup', 'assertCleanup'] as $phase) {
            foreach (['frozen', 'invalid', 'binding', 'replaced', 'writers', 'ledger', 'markerAfterLedger', 'badTrailer'] as $fault) {
                yield "$phase: $fault" => [$phase, $fault];
            }
        }
    }

    #[Test]
    #[TestWith(['cancel', 'locked'])]
    #[TestWith(['release', 'locked'])]
    #[TestWith(['cancel', 'stateRead'])]
    #[TestWith(['release', 'stateRead'])]
    #[TestWith(['cancel', 'ledgerRead'])]
    #[TestWith(['release', 'ledgerRead'])]
    public function itClosesTheInitialPairOnInterruption(string $action, string $cut): void
    {
        $this->probe(<<<'PHP'
[$action, $cut] = explode(':', $fault);
$inject = static function ($event) use ($lease, $action, $cut) {
    if ($event === $cut) {
        $GLOBALS['hit'] = true;
        $lease->$action();
    }
};
refused(RootRefusal::Cancelled, fn() => $lease->enter(0));
check(isset($hit) && array_count_values($events)[$cut] === 1 && available($w) && available($m), 'initial cancellation lost');
denied(fn() => $lease->enter(0));
denied(fn() => $lease->enterCleanup(0));
PHP, 'enter', "$action:$cut");
    }

    #[Test]
    #[TestWith(['drop', 'false'])]
    #[TestWith(['drop', 'throw'])]
    #[TestWith(['release', 'false'])]
    #[TestWith(['release', 'throw'])]
    public function itReportsFailedUnlockEvenWhenCancellationIsLatched(string $phase, string $fault): void
    {
        $this->probe(<<<'PHP'
$failUnlock = $fault;
$inject = static function ($event) use ($lease) {
    if ($event === 'unlock') {
        $lease->cancel();
        $GLOBALS['cancelled'] = true;
    }
};
if ($phase === 'release') {
    unset($watch);
    $lease->cancel();
}
try {
    $phase === 'drop' ? $lease->leaveCatalog() : $lease->release();
    throw new \LogicException('ignored unlock failure');
} catch (RootFailure $failure) {
    check(isset($cancelled, $injected) && $lease->cleanupFailed(), 'missed combined failure');
    check($failure->reason === RootRefusal::Unavailable, 'cancellation hid failed unlock');
    if ($fault === 'throw') {
        check($failure->getPrevious()?->getMessage() === 'injected unlock failure', 'lost unlock cause');
    }
}
unset($failUnlock, $inject);
if ($phase === 'drop') {
    poisoned();
} else {
    check(available($w) && available($m), 'terminal release retained controls');
}
PHP, $phase, $fault);
    }

    #[Test]
    #[TestWith(['rejoin', 'directory'])]
    #[TestWith(['rejoin', 'catalog'])]
    #[TestWith(['cleanup', 'directory'])]
    #[TestWith(['cleanup', 'catalog'])]
    public function itRequiresTheOriginalDirectoryAndCatalogAcrossIntervals(string $phase, string $fault): void
    {
        $this->probe(<<<'PHP'
$lease->leaveCatalog();
$path = $fault === 'directory' ? $directory : "$directory/catalog";
$saved = $path . '.saved';
check(rename($path, $saved), 'cannot retain original');
try {
    if ($fault === 'directory') {
        check(mkdir($directory, 0700), 'replacement directory missing');
        foreach (['catalog', 'ledger', 'state', 'writers'] as $name) {
            check(rename("$saved/$name", "$directory/$name"), 'cannot retain original control in replacement');
        }
    } else {
        check(touch($path) && chmod($path, 0600), 'replacement catalog missing');
    }
    clearstatcache(true);
    check(fileinode($path) !== fileinode($saved), 'identity did not change');
    refused(RootRefusal::Unsafe, $phase === 'rejoin'
        ? fn() => $lease->reenterCatalog(0)
        : fn() => $lease->enterCleanup(0));
} finally {
    if ($fault === 'directory') {
        foreach (['catalog', 'ledger', 'state', 'writers'] as $name) {
            rename("$directory/$name", "$saved/$name");
        }
        rmdir($directory);
    } else {
        unlink($path);
    }
    rename($saved, $path);
}
poisoned();
PHP, $phase, $fault);
    }

    #[Test]
    public function itKeepsTheInitialRefusalWhenAutomaticReleaseAlsoFails(): void
    {
        $this->probe(<<<'PHP'
$failUnlock = 'false';
$inject = static function ($event) use ($lease) {
    if ($event === 'locked') {
        $lease->cancel();
    }
};
refused(RootRefusal::Cancelled, fn() => $lease->enter(0));
check(isset($injected) && $lease->cleanupFailed(), 'lost automatic release failure');
denied(fn() => $lease->enterCleanup(0));
PHP, 'enter');
    }

    #[Test]
    #[DataProvider('integrityLosses')]
    public function itPreservesIntegrityFailureDespiteSimultaneousCancellation(string $phase, string $fault): void
    {
        $this->probe(<<<'PHP'
if ($phase === 'rejoin' || $phase === 'cleanup') {
    $lease->leaveCatalog();
} elseif ($phase === 'assertCleanup') {
    $lease->enterCleanup(0);
}
$path = "$directory/state";
$original = file_get_contents($path);
if ($fault === 'badTrailer') {
    $path = "$directory/ledger";
    $original = file_get_contents($path);
    check(file_put_contents($path, substr_replace($original, '!', -4, 1)) === strlen($original), 'trailer change failed');
} elseif ($fault === 'binding') {
    $lines = explode("\n", $original);
    [$lines[4], $lines[5]] = [$lines[5], $lines[4]];
    $body = implode("\n", array_slice($lines, 0, 6)) . "\n";
    check(file_put_contents($path, $body . hash('sha256', $body) . "\n") === strlen($original), 'binding change failed');
} elseif ($fault === 'frozen' || $fault === 'invalid') {
    $body = str_replace("\nactive\n", "\nfrozen\n", substr($original, 0, -65));
    $bytes = $fault === 'frozen' ? $body . hash('sha256', $body) . "\n" : substr_replace($original, '!', -2, 1);
    check(file_put_contents($path, $bytes) === strlen($original), 'failed to alter marker');
}
$cut = $phase === 'rejoin' || $phase === 'cleanup' ? 'locked' : 'stateRead';
$events = [];
$inject = static function ($event) use ($cut, $lease, $fault, $path, $directory) {
    if ($event === $cut && !isset($GLOBALS['hit'])) {
        $lease->cancel();
        $GLOBALS['hit'] = true;
    }
    if (($event === 'stateClosed' && in_array($fault, ['replaced', 'writers'], true))
        || ($event === 'ledgerClosed' && in_array($fault, ['ledger', 'markerAfterLedger'], true))) {
        check(!isset($GLOBALS['changed']), 'duplicate replacement');
        $target = in_array($fault, ['replaced', 'markerAfterLedger'], true) ? $path : "$directory/$fault";
        $GLOBALS['changed'] = replaceIdentical($target);
    }
};
$reason = match ($fault) {
    'frozen' => RootRefusal::Frozen,
    'invalid', 'binding', 'badTrailer' => RootRefusal::Invalid,
    'replaced', 'writers', 'ledger', 'markerAfterLedger' => RootRefusal::Unsafe,
};
$operation = match ($phase) {
    'enter' => fn() => $lease->enter(0),
    'leave' => fn() => $lease->leaveCatalog(),
    'rejoin' => fn() => $lease->reenterCatalog(0),
    'cleanup' => fn() => $lease->enterCleanup(0),
    'assertCleanup' => fn() => $lease->assertCleanup(),
};
refused($reason, $operation);
unset($inject);
check(isset($hit) && array_count_values($events)[$cut] === 1 && in_array('stateRead', $events, true), "missed cancellation or validation: $phase");
check($reason !== RootRefusal::Unsafe || isset($changed), 'missed control replacement');
if ($fault === 'ledger' || $fault === 'markerAfterLedger') {
    check(array_slice($events, 0, -($phase === 'enter' ? 3 : 2)) === [
        ...($phase === 'leave' || $phase === 'assertCleanup' ? [] : ['locked']),
        'stateRead', 'stateClosed', 'ledgerRead', 'ledgerClosed',
    ], 'wrong ledger replacement phase');
}
check(array_slice($events, -2) === ($phase === 'enter' ? ['closed', 'unlockW'] : ['unlock', 'closed']), 'lost M close');
check(!$lease->cleanupFailed(), 'integrity loss reported as close failure');
check(file_put_contents($path, $original) === strlen($original), 'restore failed');
if ($phase === 'enter') {
    check(available($w) && available($m), 'failed admission retained locks');
    denied(fn() => $lease->enter(0));
} else {
    poisoned();
}
PHP, $phase, $fault);
    }

    /** @return iterable<string, array{string}> */
    public static function inheritedPhases(): iterable
    {
        foreach (['pair', 'interval', 'cleanup'] as $phase) {
            yield $phase => [$phase];
        }
    }

    #[Test]
    #[DataProvider('inheritedPhases')]
    public function itOnlyClosesInheritedCopiesInTheChild(string $phase): void
    {
        $this->probe(<<<'PHP'
if ($phase === 'interval') {
    $lease->leaveCatalog();
} elseif ($phase === 'cleanup') {
    $lease->enterCleanup(0);
}
$assert = match ($phase) {
    'pair' => fn() => $lease->assertActive(),
    'interval' => fn() => $lease->assertBarrier(),
    'cleanup' => fn() => $lease->assertCleanup(),
};
$pid = pcntl_fork();
check($pid >= 0, 'fork failed');
if ($pid === 0) {
    pcntl_alarm(4);
    $events = [];
    refused(RootRefusal::Unsafe, $assert);
    $lease->release();
    check(!in_array('unlock', $events, true) && !in_array('unlockW', $events, true), 'child unlocked parent');
    foreach (get_resources('stream') as $stream) {
        if ($stream !== $w && $stream !== $m) {
            check(dirname(stream_get_meta_data($stream)['uri'] ?? '') !== $directory, 'inherited control left open');
        }
    }
    locks($phase !== 'interval');
    exit(0);
}
reap($pid);
locks($phase !== 'interval');
$assert();
PHP, $phase);
    }

    #[Test]
    public function itExcludesContinuousExclusiveProbesAndAdmitsASharedCompetitor(): void
    {
        $this->probe(<<<'PHP'
[$owner, $peer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
$pid = pcntl_fork();
check($pid >= 0, 'fork failed');
if ($pid === 0) {
    pcntl_alarm(6);
    fclose($owner);
    $probe = fopen("$directory/writers", 're');
    check(fread($peer, 1) === 'G', 'missing admission');
    do {
        check(!available($probe), 'exclusive probe crossed W');
        $read = [$peer];
        $write = $except = null;
        $ready = stream_select($read, $write, $except, 0, 0);
        check($ready !== false, 'probe select failed');
        $command = $ready ? fread($peer, 1) : '';
        check($command !== false && !feof($peer), 'owner disappeared');
        if ($command === '?') {
            check(fwrite($peer, '!') === 1, 'probe acknowledgement failed');
        }
    } while ($command !== 'S');
    check(flock($probe, LOCK_SH | LOCK_NB), 'second shared owner excluded');
    check(fwrite($peer, 'H') === 1, 'missing shared signal');
    check(fread($peer, 1) === 'R', 'missing release');
    check(flock($probe, LOCK_UN), 'shared release failed');
    exit(0);
}
fclose($peer);
stream_set_timeout($owner, 2);
$lease->enter(0);
$watch = true;
check(fwrite($owner, 'G') === 1, 'start failed');
$sample = static function () use ($owner) {
    check(fwrite($owner, '?') === 1 && fread($owner, 1) === '!', 'missing exclusive probe');
};
$sample();
$lease->leaveCatalog();
$sample();
$lease->reenterCatalog(0);
$sample();
$lease->leaveCatalog();
$lease->enterCleanup(0);
$lease->assertCleanup();
$sample();
check(fwrite($owner, 'S') === 1 && fread($owner, 1) === 'H', 'shared competitor failed');
unset($watch);
$lease->release();
check(!available($w) && available($m), 'wrong locks after owner release');
check(fwrite($owner, 'R') === 1, 'cannot release reader');
reap($pid);
PHP, 'observer');
    }

    private function probe(string $body, string $phase, string $fault = ''): void
    {
        if (!\function_exists('pcntl_fork') || !\function_exists('pcntl_alarm') || !\function_exists('posix_geteuid')) {
            self::markTestSkipped('Requires POSIX processes');
        }
        $parent = realpath(sys_get_temp_dir()) . '/qmx-publication-' . bin2hex(random_bytes(12));
        mkdir($parent, 0700);
        chmod($parent, 0700);
        $script = <<<'PHP'
namespace Qualimetrix\Core\FileTarget\Publication;

function flock($handle, $operation, &$blocked = null) {
    $role = \Probe\role($handle);
    if ($role === 'catalog' && $operation === (LOCK_EX | LOCK_NB) && isset($GLOBALS['beforeCatalog'])) {
        $GLOBALS['beforeCatalog']();
    }
    if ($operation === LOCK_UN) {
        \Probe\observe(match ($role) { 'catalog' => 'unlock', 'writers' => 'unlockW' });
        if ($role === 'catalog' && isset($GLOBALS['failUnlock'])) {
            $GLOBALS['injected'] = $GLOBALS['failUnlock'];
            if ($GLOBALS['failUnlock'] === 'throw') {
                throw new \RuntimeException('injected unlock failure');
            }
            return false;
        }
    }
    $ok = \flock($handle, $operation, $blocked);
    if ($role === 'catalog' && $operation !== LOCK_UN) {
        \Probe\observe($ok ? 'locked' : ($blocked === 1 ? 'busy' : 'failed'));
    }
    return $ok;
}
function fclose($handle) {
    $role = \Probe\role($handle);
    $ok = \fclose($handle);
    if ($role === 'catalog') {
        \Probe\observe('closed');
    }
    return $ok;
}

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Root;

function fopen($path, $mode) {
    if (isset($GLOBALS['m']) && $path === $GLOBALS['directory'] . '/ledger') {
        \Probe\exclusiveCatalog();
    }
    return \fopen($path, $mode);
}
function stream_get_contents($handle, $limit) {
    $role = \Probe\role($handle);
    $bytes = \stream_get_contents($handle, $limit);
    \Probe\observe($role . 'Read');
    return $bytes;
}
function fgets($handle, $limit) {
    static $bytes = '';
    if (ftell($handle) === 0) {
        $bytes = '';
    }
    $line = \fgets($handle, $limit);
    if (isset($GLOBALS['m'])) {
        \Probe\exclusiveCatalog();
    }
    if ($line !== false) {
        $bytes .= $line;
    } else {
        if (isset($GLOBALS['m'], $GLOBALS['expectedLedger'])) {
            \Probe\check([fstat($handle)['ino'], $bytes] === $GLOBALS['expectedLedger'], 'stale ledger read');
        }
        \Probe\observe('ledgerRead');
    }
    return $line;
}
function fclose($handle) {
    $role = \Probe\role($handle);
    $ok = \fclose($handle);
    \Probe\observe($role . 'Closed');
    return $ok;
}

namespace Probe;

use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\PublicationLease;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootFailure;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootRefusal;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\SnapshotRoot;

function check($ok, $message) {
    if (!$ok) {
        throw new \RuntimeException($message);
    }
}
function role($handle) {
    global $directory;
    return match (stream_get_meta_data($handle)['uri']) {
        "$directory/catalog" => 'catalog',
        "$directory/writers" => 'writers',
        "$directory/state" => 'state',
        "$directory/ledger" => 'ledger',
        default => null,
    };
}
function validated($acquired = false, $dropped = false, $released = false) {
    global $events;
    check($events === [
        ...($acquired ? ['locked'] : []),
        'stateRead', 'stateClosed', 'ledgerRead', 'ledgerClosed',
        ...($dropped ? ['unlock', 'closed'] : []),
        ...($released ? ['unlockW'] : []),
    ], 'wrong validation sequence: ' . json_encode($events));
}
function exclusiveCatalog() {
    global $m;
    check(!flock($m, LOCK_SH | LOCK_NB, $blocked) && $blocked === 1, 'ledger outside exclusive catalog');
}
function replaceIdentical($path) {
    clearstatcache(true);
    $old = fileinode($path);
    $bytes = file_get_contents($path);
    check($old !== false && $bytes !== false, 'missing original control');
    check(copy($path, "$path.new") && chmod("$path.new", 0600), 'copy failed');
    check(rename("$path.new", $path), 'rename failed');
    clearstatcache(true);
    $new = fileinode($path);
    check($new !== false && $new !== $old && file_get_contents($path) === $bytes, 'wrong replacement');
    return [$new, $bytes];
}
function replaceLedgerUnderCatalog() {
    global $directory, $m, $expectedLedger;
    locks(false);
    check(flock($m, LOCK_EX | LOCK_NB), 'peer could not acquire catalog');
    try {
        $lines = file("$directory/state", FILE_IGNORE_NEW_LINES);
        check($lines[0] === 'qmx-history-v1+ledger2+slots8', 'wrong state magic');
        $body = '["qmx-ledger-v2","' . $lines[2] . '",0,0,0,0,0,0]' . "\n";
        $expectedLedger = replaceIdentical("$directory/ledger");
        check($expectedLedger[1] === $body . '["end","' . hash('sha256', $body) . '"]' . "\n", 'wrong initial ledger');
    } finally {
        check(flock($m, LOCK_UN), 'peer could not release catalog');
    }
}
function observe($event) {
    global $events, $inject, $w, $watch;
    $events[] = $event;
    if (isset($watch) && ($event === 'unlockW' || available($w))) {
        $GLOBALS['gap'] = $event;
    }
    if (isset($inject)) {
        $inject($event);
    }
}
function available($handle) {
    if (!flock($handle, LOCK_EX | LOCK_NB, $blocked)) {
        check($blocked === 1, 'unexpected lock failure');
        return false;
    }
    check(flock($handle, LOCK_UN), 'probe unlock failed');
    return true;
}
function locks($pair) {
    global $w, $m;
    check(!available($w) && available($m) === !$pair, 'unexpected physical ownership');
}
function refused($reason, $call) {
    try {
        $call();
    } catch (RootFailure $failure) {
        check($failure->reason === $reason, "expected $reason->name, got " . $failure->reason->name);
        return;
    }
    throw new \RuntimeException("missing refusal: $reason->name");
}
function denied($call) {
    try {
        $call();
    } catch (\LogicException) {
        return;
    }
    throw new \RuntimeException('unexpected authority');
}
function poisoned() {
    global $lease, $events;
    locks(false);
    $before = $events;
    denied(fn() => $lease->assertBarrier());
    denied(fn() => $lease->assertActive());
    denied(fn() => $lease->reenterCatalog(0));
    denied(fn() => $lease->enterCleanup(0));
    denied(fn() => $lease->assertCleanup());
    check($events === $before, 'poisoned lease touched controls');
    locks(false);
}
function reap($pid) {
    check(pcntl_waitpid($pid, $status) === $pid && pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0, 'child failed');
}

pcntl_alarm(10);
require $argv[1];
[, , $parent, $phase, $fault] = $argv;
$directory = "$parent/qmx-history-v1";
$base = AbsolutePath::fromString($parent);
$cwd = AbsolutePath::fromString(getcwd());
$root = SnapshotRoot::pending($base, $cwd);
$root->initialize(0);
$root->release();
$lease = PublicationLease::pending($base, $cwd);
$w = fopen("$directory/writers", 're');
$m = fopen("$directory/catalog", 're');
if ($phase !== 'observer' && $phase !== 'enter') {
    $lease->enter(0);
    $watch = true;
}
$events = [];
PHP;
        $finish = <<<'PHP'
unset($watch);
check(!isset($gap), 'barrier lost at ' . ($gap ?? 'unknown'));
$lease->release();
check(available($w) && available($m), 'locks survived release');
echo 'ok';
PHP;
        try {
            $run = ChildProcess::run([
                \PHP_BINARY, '-d', 'display_errors=stderr', '-r', $script . "\n" . $body . "\n" . $finish,
                \dirname(__DIR__, 5) . '/vendor/autoload.php', $parent, $phase, $fault,
            ]);
            self::assertSame(0, $run['exitCode'], $run['stderr']);
            self::assertSame('ok', $run['stdout'], $run['stderr']);
            self::assertSame('', $run['stderr']);
        } finally {
            $directory = $parent . '/qmx-history-v1';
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
            rmdir($parent);
        }
    }
}
