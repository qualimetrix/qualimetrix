<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Cache\Integration\Snapshot;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Infrastructure\Cache\Snapshot\Registration\RegistrationSession;
use Qualimetrix\Subprocess\ChildProcess;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

require_once \dirname(__DIR__, 5) . '/scripts/subprocess/ChildProcess.php';

#[CoversClass(RegistrationSession::class)]
final class RegistrationFailureTest extends TestCase
{
    #[Test]
    public function itCannotRetireAnUnverifiedBindingOnLateCancellation(): void
    {
        $this->probe('bound-cancel', <<<'PHP'
check(failure($begin)->reason === RootRefusal::Cancelled, 'missed cancellation during bound readback');
check(isset($cancelled) && !in_array('unlink', $events, true), 'removed an unverified stage');
terminal(false);
unset($armed);
$image = SnapshotRoot::pending($base, $cwd)->observeCatalog(0)->inventory;
check(count($image->reservations) === 1 && $image->reservations[0]->phase === 'bound', 'lost bound registration');
$row = $image->reservations[0];
$stage = "$root/{$claim->project}/{$row->leaf}";
check($row->transaction === 3 && fileinode($stage) === $row->inode && filesize($stage) === 0, 'wrong stage');
$next = RegistrationSession::pending($base, $cwd);
check(failure(fn() => $next->begin($claim, 100, 0))->reason === RootRefusal::Incomplete, 'adopted a residue');
PHP);
    }

    #[Test]
    #[TestWith(['lost'])]
    #[TestWith(['lost-unlock'])]
    #[TestWith(['rename'])]
    #[TestWith(['rename-abandon'])]
    #[TestWith(['edit'])]
    #[TestWith(['cancel'])]
    #[TestWith(['release'])]
    public function itPreservesTheSealedProposalAndStopsBeforeAnyFurtherMutation(string $fault): void
    {
        $this->probe($fault, <<<'PHP'
$lost = str_starts_with($fault, 'lost');
$rename = str_starts_with($fault, 'rename');
$expected = bytes(ReservationProgress::reserve($old, $claim, 100));
$error = failure($begin);
if ($lost) {
    check($error->reason === RootRefusal::Unsafe, 'catalog verification was masked');
    check($events === ['seal', 'lost', 'catalog', 'abandon', 'writers'], 'wrong emergency release order');
    check($atClose === 'free:busy', 'expected only W at abandon');
} else {
    $middle = $rename ? ['rename'] : [$fault];
    check($events === ['seal', ...$middle, 'abandon', 'catalog', 'writers'], 'wrong normal release order');
    check($atClose === 'busy:busy', 'pair released before abandon');
    if ($rename) {
        check($error->getPrevious()?->reason === 'cannot publish replacement', 'rename failure was masked');
    } elseif ($fault !== 'edit') {
        check($error->reason === RootRefusal::Cancelled, 'missed begin cancellation');
        check($atInterrupt === 'busy:busy', 'reentrant release dropped locks');
    }
}
terminal(in_array($fault, ['lost-unlock', 'rename-abandon'], true));
check(scandir($root) === ['.', '..', basename($slot), 'catalog', 'ledger', 'state', 'writers'], 'unexpected residue');
check(fileinode($slot) === $sealed && file_get_contents($slot) === $expected, 'proposal changed');
check(fileinode($ledger) === $original && file_get_contents($ledger) === ($fault === 'edit' ? $edited : bytes($old)), 'destination changed');
PHP);
    }

    #[Test]
    public function itCannotAbortTheParentsRegistrationInAnInheritedSession(): void
    {
        if (!\function_exists('pcntl_fork')) {
            self::markTestSkipped('Requires fork');
        }
        $this->probe('fork', <<<'PHP'
unset($armed);
check($begin() === 3, 'wrong transaction');
$bound = file_get_contents($ledger);
$pid = pcntl_fork();
if ($pid === 0) {
    check(failure(fn() => $session->abort())->reason === RootRefusal::Unsafe, 'child retained authority');
    $session->release();
    exit(0);
}
check($pid > 0 && pcntl_waitpid($pid, $status) === $pid && pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0, 'fork failed');
check(locks() === 'busy:busy' && file_get_contents($ledger) === $bound, 'child disturbed owner');
$session->abort();
terminal(false);
PHP);
    }

    #[Test]
    #[TestWith(['omitted'])]
    #[TestWith(['collision'])]
    public function itCannotBypassAnOmittedOrLateControlSlot(string $fault): void
    {
        $this->probe($fault, <<<'PHP'
$hidden = $fault === 'omitted' ? '.qmx-000000000007' : null;
if (isset($hidden)) {
    file_put_contents("$root/$hidden", 'foreign');
}
failure($begin);
terminal(false);
check(file_get_contents($ledger) === bytes($old) && fileinode($ledger) === $original, 'ledger changed');
check(file_get_contents(isset($hidden) ? "$root/$hidden" : $slot) === 'foreign', 'slot replaced');
check(isset($hidden) ? ($skipped >= 2 && !file_exists($slot)) : $collided, 'missed fault');
PHP);
    }

    #[Test]
    public function itStopsAfterTheFirstRenameWhenOnlyTheSealedReaderCloseFails(): void
    {
        $this->probe('abandon', <<<'PHP'
$error = failure($begin);
check($error->getPrevious()?->reason === 'cannot close reserved file', 'explicit abandon failure lost');
check($events === ['seal', 'rename', 'abandon', 'catalog', 'writers'], 'continued after failed abandon');
check($atClose === 'busy:busy', 'early unlock after rename');
terminal(true);
check(!file_exists($slot) && fileinode($ledger) === $sealed, 'lost published inode');
check(file_get_contents($ledger) === bytes(ReservationProgress::reserve($old, $claim, 100)), 'lost reservation');
check(!file_exists("$root/$claim->project"), 'created project after failed close');
PHP);
    }

    #[Test]
    #[TestWith(['read'])]
    #[TestWith(['readback'])]
    #[TestWith(['scan'])]
    public function itKeepsTheTransientReadFailureWithoutChargingTheSessionForItsClose(string $fault): void
    {
        $this->probe($fault, <<<'PHP'
$primary = new RootFailure(RootRefusal::Invalid);
check(failure($begin) === $primary, 'close displaced read failure');
check($secondary === true, 'missed transient close');
terminal(false);
check(file_exists($slot) === ($fault === 'readback') && file_get_contents($ledger) === bytes($old), 'advanced after failed read');
PHP);
    }

    #[Test]
    #[TestWith(['cancel'])]
    #[TestWith(['release'])]
    #[TestWith(['discard'])]
    public function itFinishesOwnAbortUnderThePairAndReportsAnExplicitCloseFailure(string $fault): void
    {
        $this->probe($fault, <<<'PHP'
unset($armed);
check($begin() === 3, 'wrong transaction');
$bound = file_get_contents($ledger);
$project = "$root/$claim->project";
check(is_file("$project/.qmx-000000000003"), 'missing payload stage');
$armed = $aborting = true;
if ($fault === 'discard') {
    $error = failure(fn() => $session->abort());
    check($error->getPrevious()?->reason === 'cannot close reserved file', 'explicit close failure lost');
    check($events === ['unlink', 'discard', 'catalog', 'writers'], 'retried discard or retired R');
    check(file_get_contents($ledger) === $bound, 'retired uncertain reservation');
} else {
    $session->abort();
    check($atInterrupt === 'busy:busy', 'early unlock in abort');
    check($events === [$fault, 'unlink', 'discard', 'seal', 'rename', 'abandon', 'catalog', 'writers'], 'incomplete abort');
}
terminal($fault === 'discard');
check(scandir($project) === ['.', '..'], 'payload survived discard');
if ($fault !== 'discard') {
    unset($armed);
    $after = SnapshotRoot::pending($base, $cwd)->observeCatalog(0)->inventory;
    check($after->reservations === [] && $after->header->transactions === 3 && $after->header->revision === 12, 'wrong abort image');
}
PHP);
    }

    private function probe(string $fault, string $body): void
    {
        if (!\function_exists('posix_geteuid') || !\function_exists('pcntl_alarm')) {
            self::markTestSkipped('Requires POSIX ownership and process deadlines');
        }
        $script = <<<'PHP'
namespace Qualimetrix\Core\FileTarget\Publication;

function fstat($handle) {
    global $armed, $sealed, $fault, $events;
    if (isset($armed, $sealed) && str_starts_with($fault, 'lost') && \Probe\nameOf($handle) === 'catalog') {
        $events[] = 'lost';
        return false;
    }
    return \fstat($handle);
}
function flock($handle, $operation, &$blocked = null) {
    global $armed, $fault, $events, $sealed;
    if (isset($armed) && $operation === LOCK_UN) {
        $events[] = $role = \Probe\nameOf($handle);
        if ($role === 'catalog' && $fault === 'lost-unlock') {
            return false;
        }
    } elseif (isset($armed, $sealed)) {
        $events[] = 'reacquire';
    }
    return \flock($handle, $operation, $blocked);
}
function rename($from, $to) {
    global $armed, $events, $fault;
    if (isset($armed)) {
        $events[] = 'rename';
        if (str_starts_with($fault, 'rename')) {
            return false;
        }
    }
    return \rename($from, $to);
}

namespace Qualimetrix\Core\FileTarget;

function fopen($path, $mode) {
    global $armed, $slot, $fault, $collided;
    if (isset($armed) && $fault === 'collision' && $path === $slot && $mode === 'x+e') {
        $collided = true;
        file_put_contents($slot, 'foreign');
    }
    return \fopen($path, $mode);
}
function unlink($path) {
    if (isset($GLOBALS['armed'])) {
        $GLOBALS['events'][] = 'unlink';
    }
    return \unlink($path);
}
function fclose($handle) {
    global $armed, $events, $slot, $sealed, $fault, $ledger, $edited, $atClose, $aborting;
    if (!isset($armed)) {
        return \fclose($handle);
    }
    $path = stream_get_meta_data($handle)['uri'];
    if ($path === $slot && !isset($sealed)) {
        $sealed = fstat($handle)['ino'];
        $ok = \fclose($handle);
        $events[] = 'seal';
        if ($fault === 'edit') {
            \Probe\check(file_put_contents($ledger, $edited) === strlen($edited), 'edit failed');
            $events[] = 'edit';
        } elseif (!isset($aborting)) {
            \Probe\interrupt();
        }
        return $ok;
    }
    if ($path === $slot) {
        $events[] = 'abandon';
        $atClose = \Probe\locks();
        return \fclose($handle) && !in_array($fault, ['rename-abandon', 'abandon'], true);
    }
    if (str_ends_with($path, '/.qmx-000000000003')) {
        $events[] = 'discard';
        return \fclose($handle) && $fault !== 'discard';
    }
    return \fclose($handle);
}

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Root;

function fgets($handle, $limit) {
    global $armed, $aborting, $fault, $primary, $failedHandle, $slot;
    if ($fault === 'bound-cancel' && isset($armed) && \Probe\nameOf($handle) === 'ledger') {
        $line = \fgets($handle, $limit);
        if (is_string($line) && str_contains($line, '"bound"')) {
            $GLOBALS['cancelled'] = true;
            $GLOBALS['session']->cancel();
        }
        return $line;
    }
    if (isset($armed) && \Probe\nameOf($handle) === ($fault === 'readback' ? basename($slot) : 'ledger')) {
        if ($fault === 'read' || $fault === 'readback') {
            $failedHandle = $handle;
            throw $primary;
        }
        if (isset($aborting)) {
            \Probe\interrupt();
        }
    }
    return \fgets($handle, $limit);
}
function fclose($handle) {
    global $failedHandle, $secondary;
    if ($handle === $failedHandle) {
        $secondary = \fclose($handle);
        return false;
    }
    return \fclose($handle);
}
function readdir($handle) {
    global $armed, $fault, $primary, $failedHandle, $hidden, $skipped;
    if (isset($armed) && $fault === 'scan') {
        $failedHandle = $handle;
        throw $primary;
    }
    $name = \readdir($handle);
    if ($name === $hidden) {
        ++$skipped;
        return \readdir($handle);
    }
    return $name;
}
function closedir($handle) {
    global $failedHandle, $secondary;
    \closedir($handle);
    if ($handle === $failedHandle) {
        $secondary = true;
        throw new RootFailure(RootRefusal::Unavailable);
    }
}

namespace Probe;

use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\LedgerHeader;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\LedgerInventory;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\PublicationClaim;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\ReservationProgress;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\LedgerCodec;
use Qualimetrix\Infrastructure\Cache\Snapshot\Registration\RegistrationSession;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootFailure;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootRefusal;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\SnapshotRoot;
use Qualimetrix\Subprocess\ChildProcess;

function check($ok, $message) {
    if (!$ok) {
        throw new \RuntimeException($message . ': ' . json_encode($GLOBALS['events']));
    }
}
function nameOf($handle) {
    return basename(stream_get_meta_data($handle)['uri']);
}
function bytes($inventory) {
    return implode('', iterator_to_array(LedgerCodec::encode($inventory), false));
}
function locks() {
    global $root;
    $probe = <<<'LOCKS'
foreach (['catalog', 'writers'] as $name) {
    $handle = fopen("$argv[1]/$name", 're');
    $free = flock($handle, LOCK_EX | LOCK_NB, $blocked);
    $results[] = $free ? 'free' : ($blocked === 1 ? 'busy' : 'error');
    fclose($handle);
}
echo implode(':', $results);
LOCKS;
    $run = ChildProcess::run([PHP_BINARY, '-r', $probe, $root]);
    check($run['exitCode'] === 0 && $run['stderr'] === '', $run['stderr']);
    return $run['stdout'];
}
function interrupt() {
    global $fault, $session, $events, $atInterrupt;
    if (!isset($atInterrupt) && in_array($fault, ['cancel', 'release'], true)) {
        $events[] = $fault;
        $session->$fault();
        $session->$fault();
        $atInterrupt = locks();
    }
}
function failure($operation) {
    try {
        $operation();
    } catch (RootFailure $failure) {
        return $failure;
    }
    throw new \RuntimeException('expected refusal');
}
function terminal($cleanupFailed) {
    global $session, $events, $begin;
    $before = $events;
    check($session->cleanupFailed() === $cleanupFailed, 'wrong cleanup status');
    check(locks() === 'free:free', 'terminal operation retained locks');
    foreach ([$begin, fn() => $session->abort()] as $operation) {
        try {
            $operation();
        } catch (\LogicException|RootFailure) {
            continue;
        }
        throw new \RuntimeException('reused closed session');
    }
    $session->release();
    $session->release();
    check($events === $before && $session->cleanupFailed() === $cleanupFailed, 'terminal release changed state');
}

pcntl_alarm(10);
[, $repo, $parent, $fault] = $argv;
require "$repo/vendor/autoload.php";
require_once "$repo/scripts/subprocess/ChildProcess.php";
$events = [];
$root = "$parent/qmx-history-v1";
$slot = "$root/.qmx-000000000000";
$ledger = "$root/ledger";
$base = AbsolutePath::fromString($parent);
$cwd = AbsolutePath::fromString(getcwd());
$generation = SnapshotRoot::pending($base, $cwd)->initialize(0)->generation;
$old = new LedgerInventory(new LedgerHeader($generation, 8, 2, 0), [], [], []);
$edited = bytes(new LedgerInventory(new LedgerHeader($generation, 8, 2, 1), [], [], []));
check(strlen($edited) === strlen(bytes($old)) && $edited !== bytes($old), 'invalid edit fixture');
check(file_put_contents($ledger, bytes($old)) === strlen($edited), 'cannot seed ledger');
$original = fileinode($ledger);
$session = RegistrationSession::pending($base, $cwd);
$claim = new PublicationClaim(str_repeat('a', 64), 'automatic', null);
$begin = fn() => $session->begin($claim, 100, 0);
$armed = true;
PHP;
        $parent = realpath(sys_get_temp_dir()) . '/qmx-registration-' . bin2hex(random_bytes(12));
        mkdir($parent, 0700);
        try {
            $run = ChildProcess::run([
                \PHP_BINARY, '-d', 'display_errors=stderr', '-r', $script . "\n" . $body . "\necho 'ok';",
                \dirname(__DIR__, 5), $parent, $fault,
            ]);
            self::assertSame(0, $run['exitCode'], $run['stderr']);
            self::assertSame('ok', $run['stdout'], $run['stderr']);
            self::assertSame('', $run['stderr']);
        } finally {
            $files = new RecursiveDirectoryIterator($parent, RecursiveDirectoryIterator::SKIP_DOTS);
            foreach (new RecursiveIteratorIterator($files, RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
                $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            }
            rmdir($parent);
        }
    }
}
