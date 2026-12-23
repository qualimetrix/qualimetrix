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
final class PublicationIntervalTest extends TestCase
{
    #[Test]
    public function itRefusesProtectedDirectoryPressureBeforeCreatingEvenTheFirstLedgerStage(): void
    {
        $this->probe('preflight');
    }

    #[Test]
    public function itRechecksTheForeignRecordInodeWithoutReadingItsPayloadBeforeIntent(): void
    {
        $this->probe('foreign');
    }

    #[Test]
    #[TestWith(['final-catalog'])]
    #[TestWith(['final-writers'])]
    public function itReturnsTheConfirmedRecordDespiteCancellationAtFinalUnlock(string $fault): void
    {
        $this->probe($fault);
    }

    #[Test]
    #[TestWith(['publish-pid'])]
    #[TestWith(['abort-pid'])]
    public function itReleasesBothLocksIfTheInitialPidReadThrows(string $fault): void
    {
        $this->probe($fault);
    }

    #[Test]
    public function itRejectsDifferentSealedBytesBeforeRejoiningTheCatalog(): void
    {
        $this->probe('stage-edit');
    }

    #[Test]
    public function itRefusesAReplacedLedgerBeforeDroppingTheCatalog(): void
    {
        $this->probe('stale');
    }

    #[Test]
    public function itRechecksTheWriterBarrierBeforeTheFirstByte(): void
    {
        $this->probe('early-writers');
    }

    #[Test]
    #[TestWith(['unlock'])]
    #[TestWith(['close'])]
    public function itAbandonsTheEmptyStageWithoutReentryAfterFailedCatalogRelease(string $fault): void
    {
        $this->probe($fault);
    }

    #[Test]
    #[TestWith(['edit'])]
    #[TestWith(['replace'])]
    #[TestWith(['writers'])]
    #[TestWith(['catalog'])]
    #[TestWith(['timeout'])]
    public function itRequiresTheOriginalControlsAndBoundLedgerOnReentry(string $fault): void
    {
        $this->probe($fault);
    }

    #[Test]
    #[TestWith(['cancel'])]
    #[TestWith(['release'])]
    public function itKeepsTheWriterBarrierThroughCancellationDuringSeal(string $fault): void
    {
        $this->probe($fault);
    }

    #[Test]
    #[TestWith(['fork'])]
    #[TestWith(['fork-linked'])]
    #[TestWith(['fork-released'])]
    public function itAllowsOnlyTheOriginalPublisherToFinishAfterFork(string $fault): void
    {
        if (!\function_exists('pcntl_fork')) {
            self::markTestSkipped('Requires fork');
        }
        $this->probe($fault);
    }

    private function probe(string $fault): void
    {
        if (!\function_exists('posix_geteuid') || !\function_exists('pcntl_alarm')) {
            self::markTestSkipped('Requires POSIX ownership and process deadlines');
        }
        $script = <<<'PHP'
namespace Qualimetrix\Core\FileTarget\Publication;

function link($from, $to) {
    global $armed, $fault, $session, $publish, $child;
    $ok = \link($from, $to);
    if ($ok && isset($armed) && $fault === 'fork-linked') {
        try {
            $publish();
            throw new \RuntimeException('reentered publisher');
        } catch (\LogicException) {
            \Probe\check($session->publicationState() === 'attempting', 'lost active publisher');
        }
        $child = pcntl_fork();
        if ($child !== 0) {
            \Probe\waitForChild($child);
            clearstatcache(true);
            \Probe\check(fileinode($from) === fileinode($to) && lstat($to)['nlink'] === 2, 'child disturbed pair');
            \Probe\check(\Probe\locks() === 'busy:busy:free', 'child released owner locks');
        }
    }
    return $ok;
}

function flock($handle, $operation, &$blocked = null) {
    global $armed, $fault, $events, $injected;
    if (isset($armed)) {
        $name = basename(stream_get_meta_data($handle)['uri']);
        $events[] = ($operation === LOCK_UN ? 'unlock:' : 'lock:') . $name;
        if ($operation === LOCK_UN && $fault === "final-$name" && in_array('lock:catalog', $events, true)) {
            global $session, $cancelledAt;
            \Probe\check(!isset($cancelledAt), 'repeated final unlock');
            $cancelledAt = $name;
            $session->cancel();
        }
        if ($operation === LOCK_UN && $name === 'catalog' && $fault === 'unlock' && !$injected) {
            $injected = true;
            return false;
        }
    }
    $ok = \flock($handle, $operation, $blocked);
    if ($ok && isset($armed) && $operation === LOCK_UN && $name === 'catalog' && $fault === 'early-writers' && !$injected) {
        global $root, $parent;
        $injected = true;
        \Probe\check(rename("$root/writers", "$parent/original"), 'cannot retain original barrier');
        \Probe\check(copy("$parent/original", "$root/writers") && chmod("$root/writers", 0600), 'cannot replace barrier');
    }
    if ($ok && isset($armed) && $operation === LOCK_UN && $name === 'writers' && $fault === 'fork-released') {
        global $child;
        $child = pcntl_fork();
        if ($child !== 0) {
            \Probe\waitForChild($child);
        }
    }
    return $ok;
}
function fclose($handle) {
    global $armed, $fault, $events, $injected;
    $name = basename(stream_get_meta_data($handle)['uri']);
    $closed = \fclose($handle);
    if (isset($armed) && $name === 'catalog') {
        $events[] = 'close:catalog';
        if ($fault === 'close' && !$injected && $closed) {
            $injected = true;
            return false;
        }
    }
    return $closed;
}
function fwrite($handle, $bytes) {
    global $stage, $events, $fault;
    if (isset($stage) && stream_get_meta_data($handle)['uri'] === $stage) {
        \Probe\check($fault !== 'early-writers', 'wrote after losing the barrier');
        $events[] = 'write';
        \Probe\check(\Probe\locks() === 'free:busy:free', 'expected only shared writers at first write');
    }
    return \fwrite($handle, $bytes);
}
function fflush($handle) {
    global $stage;
    $ok = \fflush($handle);
    if ($ok && isset($stage) && stream_get_meta_data($handle)['uri'] === $stage) {
        \Probe\interrupt();
    }
    return $ok;
}

namespace Qualimetrix\Core\FileTarget;

function fopen($path, $mode) {
    global $mutations, $forbidMutation;
    if (isset($mutations) && str_starts_with($mode, 'x')) {
        $mutations[] = $path;
        if ($forbidMutation) {
            return false;
        }
    }
    return \fopen($path, $mode);
}

function fclose($handle) {
    global $stage, $events, $fault, $altered;
    if (isset($stage) && stream_get_meta_data($handle)['uri'] === $stage) {
        $events[] = 'close:stage';
        if ($fault === 'stage-edit' && !isset($altered)) {
            $closed = \fclose($handle);
            $altered = 'mutate';
            \Probe\check($closed && file_put_contents($stage, $altered) === strlen($altered), 'stage edit failed');
            return $closed;
        }
    }
    return \fclose($handle);
}

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Registration;

function mkdir($path, ...$args) {
    global $mutations, $forbidMutation;
    if (isset($mutations)) {
        $mutations[] = $path;
        if ($forbidMutation) {
            return false;
        }
    }
    return \mkdir($path, ...$args);
}

function getmypid() {
    global $armed, $fault, $injected, $primary;
    if (isset($armed) && str_ends_with($fault, '-pid') && !$injected) {
        $injected = true;
        throw $primary;
    }
    return \getmypid();
}

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Publication;

function fopen($path, $mode) {
    global $reads;
    if (isset($reads)) {
        $reads[] = $path;
    }
    return \fopen($path, $mode);
}

namespace Probe;

use Qualimetrix\Analysis\Snapshot\Contract\Retention\Capacity\Budget;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\Capacity\Limits;
use Qualimetrix\Analysis\Snapshot\Retention\Admission\Admission;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\Descriptor\ObservationStamp;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\LedgerInventory;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\PublicationClaim;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\LedgerCodec;
use Qualimetrix\Infrastructure\Cache\Snapshot\Publication\PublicationAdmission;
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
function locks() {
    global $root;
    $probe = <<<'LOCKS'
foreach ([['catalog', LOCK_EX], ['writers', LOCK_EX], ['writers', LOCK_SH]] as [$name, $mode]) {
    $handle = fopen("$argv[1]/$name", 're');
    $free = flock($handle, $mode | LOCK_NB, $blocked);
    $results[] = $free ? 'free' : ($blocked === 1 ? 'busy' : 'error');
    fclose($handle);
}
echo implode(':', $results);
LOCKS;
    $run = ChildProcess::run([PHP_BINARY, '-r', $probe, $root]);
    check($run['exitCode'] === 0 && $run['stderr'] === '', $run['stderr']);
    return $run['stdout'];
}
function waitForChild($child) {
    check($child > 0 && pcntl_waitpid($child, $status) === $child && pcntl_wifexited($status)
        && pcntl_wexitstatus($status) === 0, 'inherited publication did not refuse');
}
function historyImage() {
    global $root, $ledger, $foreign;
    clearstatcache(true);
    $paths = array_map(fn($name) => "$root/$name", array_diff(scandir($root), ['.', '..']));
    $paths[] = $foreign;
    return [scandir($root), scandir(dirname($foreign)), array_map('fileinode', $paths),
        file_get_contents($ledger), file_get_contents($foreign)];
}
function refuseExplicitProjects($fresh) {
    global $mutations, $forbidMutation;
    $before = historyImage();
    $forbidMutation = true;
    foreach (['a', 'c'] as $letter) {
        $session = $fresh();
        $claim = new PublicationClaim(str_repeat($letter, 64), 'explicit', null);
        try {
            $session->begin($claim, 100, 0);
            throw new \RuntimeException('protected directory limit ignored');
        } catch (RootFailure $failure) {
            check($failure->reason === RootRefusal::Limit, 'wrong preflight refusal');
        }
        check(!$session->cleanupFailed() && locks() === 'free:free:free', 'preflight retained locks');
        check($session->candidate() === null && $session->publicationState() === 'pending', 'exposed refused candidate');
        foreach ([fn() => $session->begin($claim, 100, 0), fn() => $session->publish(0)] as $retry) {
            try {
                $retry();
                throw new \RuntimeException('reused refused session');
            } catch (\LogicException) {
            }
        }
        check($mutations === [] && historyImage() === $before, 'preflight attempted mutation or changed history');
    }
    $forbidMutation = false;
}
function interrupt() {
    global $events, $fault, $session, $root, $ledger, $expected, $inode, $generation, $rival, $injected, $child;
    $events[] = 'flush';
    check($fault !== 'stale', 'wrote after ledger replacement');
    check(!$injected && locks() === 'free:busy:free', 'expected only shared writers during transfer');
    $injected = true;
    if ($fault === 'cancel' || $fault === 'release') {
        $session->$fault();
        $session->$fault();
        check(locks() === 'free:busy:free', 'reentrant cancellation dropped writers');
    } elseif ($fault === 'fork') {
        $child = pcntl_fork();
        if ($child === 0) {
            return;
        }
        waitForChild($child);
        check(locks() === 'free:busy:free' && file_get_contents($ledger) === $expected, 'child disturbed owner');
    } elseif ($fault === 'timeout') {
        $rival = fopen("$root/catalog", 're');
        check(flock($rival, LOCK_EX | LOCK_NB), 'could not occupy catalog');
    } elseif ($fault === 'foreign') {
        global $foreign, $prior, $replacement, $mutations, $forbidMutation;
        check(file_put_contents("$root/new", 'prior') === 5 && chmod("$root/new", 0600)
            && rename("$root/new", $foreign), 'foreign swap failed');
        clearstatcache(true);
        $replacement = fileinode($foreign);
        check($replacement !== false && $replacement !== $prior->inode, 'foreign inode unchanged');
        $mutations = [];
        $forbidMutation = true;
    } elseif ($fault === 'edit') {
        $old = LedgerCodec::decode(file($ledger), $generation);
        $new = new LedgerInventory($old->header->advance(), $old->projects, $old->records, $old->reservations);
        $bytes = implode('', iterator_to_array(LedgerCodec::encode($new), false));
        check($bytes !== $expected && strlen($bytes) === strlen($expected), 'expected same-size valid edit');
        check(file_put_contents($ledger, $bytes) === strlen($bytes), 'edit failed');
        $expected = $bytes;
    } elseif (in_array($fault, ['replace', 'writers', 'catalog'], true)) {
        $path = $fault === 'replace' ? $ledger : "$root/$fault";
        $before = fileinode($path);
        check(copy($path, "$root/new") && chmod("$root/new", 0600) && rename("$root/new", $path), 'swap failed');
        clearstatcache();
        check(fileinode($path) !== $before, 'same inode after swap');
        $inode = fileinode($ledger);
    }
}

pcntl_alarm(10);
[, $repo, $parent, $fault] = $argv;
require "$repo/vendor/autoload.php";
require_once "$repo/scripts/subprocess/ChildProcess.php";
$events = [];
$injected = false;
$root = "$parent/qmx-history-v1";
$ledger = "$root/ledger";
$base = AbsolutePath::fromString($parent);
$cwd = AbsolutePath::fromString(getcwd());
$generation = SnapshotRoot::pending($base, $cwd)->initialize(0)->generation;
$key = str_repeat('a', 64);
$stamp = new ObservationStamp($key, $key, $key, $key, 1, 2, 1);
$bytes = 'opaque';
$populated = in_array($fault, ['preflight', 'foreign'], true);
$budget = $populated ? new Budget(3, 300, 2, 200) : new Budget(1, 100, 0, 0);
$admission = new PublicationAdmission(new Admission(), new Limits($budget, $budget, $populated ? 2 : 1, $populated ? 1 : 0, 100));
$fresh = fn() => RegistrationSession::forPublication($base, $cwd, $admission, $bytes, $stamp);
if ($populated) {
    $other = str_repeat('b', 64);
    $seed = RegistrationSession::forPublication($base, $cwd, $admission, 'prior', $stamp);
    check($seed->begin(new PublicationClaim($other, 'explicit', null), 100, 0) === 1, 'wrong seed transaction');
    $prior = $seed->publish(0);
    $foreign = "$root/$other/{$prior->payload->snapshot}";
    $reads = $mutations = [];
    $forbidMutation = false;
    if ($fault === 'preflight') {
        refuseExplicitProjects($fresh);
    }
}
$session = $fresh();
$transaction = $session->begin(new PublicationClaim($key, 'automatic', null), 100, 0);
check($transaction === ($populated ? 2 : 1), 'wrong transaction');
if ($populated) {
    check(($mutations[0] ?? null) === "$root/.qmx-000000000000", 'missed first ledger stage');
}
$project = "$root/$key";
$stage = sprintf('%s/.qmx-%012x', $project, $transaction);
$original = fileinode($stage);
$expected = file_get_contents($ledger);
$inode = fileinode($ledger);
$names = scandir($root);
$publish = fn() => $session->publish(0);
$armed = true;
$pidFault = str_ends_with($fault, '-pid');
$primary = new \RuntimeException('PID read interrupted');
if ($fault === 'stale') {
    check(copy($ledger, "$root/new") && chmod("$root/new", 0600) && rename("$root/new", $ledger), 'swap failed');
    clearstatcache(true);
    check(fileinode($ledger) !== $inode, 'same inode after swap');
    $inode = fileinode($ledger);
    $injected = true;
}
try {
    if ($fault === 'abort-pid') {
        $session->abort();
        throw new \RuntimeException('abort unexpectedly succeeded');
    }
    $record = $publish();
    if (str_starts_with($fault, 'final-')) {
        check(isset($cancelledAt) && "final-$cancelledAt" === $fault, 'missed final cancellation');
    } elseif ($fault !== 'preflight') {
        check(str_starts_with($fault, 'fork') && isset($child) && $child > 0, 'unexpected publication');
    }
    check($injected, 'missed transfer');
    check($session->publicationState() === 'committed' && $session->candidate() == $record, 'missing result');
    check(!$session->cleanupFailed() && locks() === 'free:free:free', 'owner failed to release');
    check(scandir($project) === ['.', '..', $record->payload->snapshot], 'wrong project names');
    check(file_get_contents("$project/{$record->payload->snapshot}") === $bytes, 'wrong committed bytes');
    unset($armed);
    $confirmed = SnapshotRoot::pending($base, $cwd)->observeCatalog(0)->inventory;
    check($confirmed->reservations === [] && $confirmed->work === null
        && $confirmed->records == ($populated ? [$prior, $record] : [$record]), 'unconfirmed history');
    if ($populated) {
        check($record->order === 2 && $record->claim->category === 'automatic', 'wrong successor');
        check(fileinode($foreign) === $prior->inode && file_get_contents($foreign) === 'prior', 'lost prior payload');
        check(in_array($stage, $reads, true) && !in_array($foreign, $reads, true), 'wrong payload reads');
    }
    echo 'ok';
    exit(0);
} catch (RootFailure $failure) {
    if (str_starts_with($fault, 'final-') || $fault === 'preflight') {
        throw $failure;
    }
    check(!$pidFault, 'PID failure replaced the primary exception');
    $reason = match ($fault) {
        'unlock', 'close' => RootRefusal::Unavailable,
        'cancel', 'release' => RootRefusal::Cancelled,
        'timeout' => RootRefusal::Busy,
        'stage-edit' => RootRefusal::Invalid,
        default => RootRefusal::Unsafe,
    };
    check($failure->reason === $reason, 'unexpected refusal: ' . $failure->reason->value);
} catch (\RuntimeException $failure) {
    if (!$pidFault) {
        throw $failure;
    }
    check($failure === $primary, 'lost primary exception');
    $session->release();
    $session->release();
    check(locks() === 'free:free:free', 'PID failure retained locks');
}
if (in_array($fault, ['fork-linked', 'fork-released'], true)) {
    check($child === 0 && $session->publicationState() === 'committed', 'wrong process or commit state');
    $session->release();
    exit(0);
}
check($injected && $session->publicationState() === 'pending', 'missed injection or attempted link');
if ($fault === 'fork') {
    check($child === 0 && !in_array('lock:catalog', $events, true), 'wrong process rejoined');
    $session->release();
    exit(0);
}
$early = in_array($fault, ['unlock', 'close'], true);
check($session->cleanupFailed() === $early, 'wrong cleanup status');
if ($fault === 'early-writers') {
    check($events === ['unlock:catalog', 'close:catalog', 'close:stage', 'unlock:writers'], 'wrote or reentered after barrier loss');
    $probe = fopen("$parent/original", 're');
    check(flock($probe, LOCK_EX | LOCK_NB), 'retained original writer lock');
    fclose($probe);
} elseif ($pidFault || $fault === 'stale') {
    check($events === ['close:stage', 'unlock:catalog', 'close:catalog', 'unlock:writers'], 'wrong pre-transfer cleanup');
} elseif ($early) {
    check($events === ['unlock:catalog', 'close:catalog', 'close:stage', 'unlock:writers'], 'continued after failed release');
} else {
    check(in_array('write', $events, true) && in_array('flush', $events, true), 'missed transfer');
    check(in_array('close:stage', $events, true) && end($events) === 'unlock:writers', 'wrong release order');
    if (in_array($fault, ['cancel', 'release', 'stage-edit'], true)) {
        check(!in_array('lock:catalog', $events, true), 'reentered after failed transfer');
    }
    if (in_array($fault, ['timeout', 'edit', 'replace', 'foreign'], true)) {
        check(count(array_keys($events, 'lock:catalog', true)) === 1, 'expected one reentry attempt');
    }
}
if (isset($rival)) {
    check(locks() === 'busy:free:free', 'lost rival or retained barrier');
    fclose($rival);
}
check(locks() === 'free:free:free', 'terminal failure retained locks');
$before = $events;
foreach ([$publish, fn() => $session->abort()] as $operation) {
    try {
        $operation();
        throw new \RuntimeException('reused failed session');
    } catch (\LogicException) {
    }
}
$session->release();
$session->release();
check($events === $before && $session->cleanupFailed() === $early, 'terminal operation changed state');
clearstatcache();
check(scandir($root) === $names && scandir($project) === ['.', '..', basename($stage)], 'unexpected residue');
check(fileinode($ledger) === $inode && file_get_contents($ledger) === $expected, 'bound ledger changed');
if ($fault === 'foreign') {
    check($mutations === [] && $session->candidate() === null, 'advanced toward intent after foreign swap');
    check(in_array($stage, $reads, true) && !in_array($foreign, $reads, true), 'wrong payload reads');
    check(fileinode($foreign) === $replacement && file_get_contents($foreign) === 'prior', 'disturbed foreign replacement');
}
$contents = $early || $pidFault || in_array($fault, ['stale', 'early-writers'], true) ? '' : ($altered ?? $bytes);
check(fileinode($stage) === $original && fileperms($stage) === 0100600 && file_get_contents($stage) === $contents, 'unexpected stage');
echo 'ok';
PHP;
        $parent = realpath(sys_get_temp_dir()) . '/qmx-interval-' . bin2hex(random_bytes(12));
        mkdir($parent, 0700);
        try {
            $run = ChildProcess::run([
                \PHP_BINARY, '-d', 'display_errors=stderr', '-r', $script, \dirname(__DIR__, 5), $parent, $fault,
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
