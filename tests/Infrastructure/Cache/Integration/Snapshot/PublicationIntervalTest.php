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
    public function itAllowsOnlyTheOriginalPublisherToRejoinAfterForkDuringSeal(): void
    {
        if (!\function_exists('pcntl_fork')) {
            self::markTestSkipped('Requires fork');
        }
        $this->probe('fork');
    }

    private function probe(string $fault): void
    {
        if (!\function_exists('posix_geteuid') || !\function_exists('pcntl_alarm')) {
            self::markTestSkipped('Requires POSIX ownership and process deadlines');
        }
        $script = <<<'PHP'
namespace Qualimetrix\Core\FileTarget\Publication;

function flock($handle, $operation, &$blocked = null) {
    global $armed, $fault, $events, $injected;
    if (isset($armed)) {
        $name = basename(stream_get_meta_data($handle)['uri']);
        $events[] = ($operation === LOCK_UN ? 'unlock:' : 'lock:') . $name;
        if ($operation === LOCK_UN && $name === 'catalog' && $fault === 'unlock' && !$injected) {
            $injected = true;
            return false;
        }
    }
    return \flock($handle, $operation, $blocked);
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
    global $stage, $events;
    if (isset($stage) && stream_get_meta_data($handle)['uri'] === $stage) {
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

function fclose($handle) {
    global $stage, $events;
    if (isset($stage) && stream_get_meta_data($handle)['uri'] === $stage) {
        $events[] = 'close:stage';
    }
    return \fclose($handle);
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
function interrupt() {
    global $events, $fault, $session, $root, $ledger, $expected, $inode, $generation, $rival, $injected, $child;
    $events[] = 'flush';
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
        check($child > 0 && pcntl_waitpid($child, $status) === $child && pcntl_wifexited($status)
            && pcntl_wexitstatus($status) === 0, 'inherited publication did not refuse');
        check(locks() === 'free:busy:free' && file_get_contents($ledger) === $expected, 'child disturbed owner');
    } elseif ($fault === 'timeout') {
        $rival = fopen("$root/catalog", 're');
        check(flock($rival, LOCK_EX | LOCK_NB), 'could not occupy catalog');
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
$budget = new Budget(1, 100, 0, 0);
$admission = new PublicationAdmission(new Admission(), new Limits($budget, $budget, 1, 0, 100));
$session = RegistrationSession::forPublication($base, $cwd, $admission);
$key = str_repeat('a', 64);
$stamp = new ObservationStamp($key, $key, $key, $key, 1, 2, 1);
check($session->begin(new PublicationClaim($key, 'automatic', null), 100, 0) === 1, 'wrong transaction');
$project = "$root/$key";
$stage = "$project/.qmx-000000000001";
$original = fileinode($stage);
$expected = file_get_contents($ledger);
$inode = fileinode($ledger);
$names = scandir($root);
$bytes = 'opaque';
$publish = fn() => $session->publish($bytes, $stamp, 0);
$armed = true;
try {
    $record = $publish();
    check($fault === 'fork' && $child > 0 && $injected, 'unexpected publication');
    check($session->publicationState() === 'committed' && $session->candidate() == $record, 'missing result');
    check(!$session->cleanupFailed() && locks() === 'free:free:free', 'owner failed to release');
    check(scandir($project) === ['.', '..', $record->payload->snapshot], 'wrong project names');
    check(file_get_contents("$project/{$record->payload->snapshot}") === $bytes, 'wrong committed bytes');
    echo 'ok';
    exit(0);
} catch (RootFailure $failure) {
    $reason = match ($fault) {
        'unlock', 'close' => RootRefusal::Unavailable,
        'cancel', 'release' => RootRefusal::Cancelled,
        'timeout' => RootRefusal::Busy,
        default => RootRefusal::Unsafe,
    };
    check($failure->reason === $reason, 'unexpected refusal: ' . $failure->reason->value);
}
check($injected && $session->publicationState() === 'pending', 'missed injection or attempted link');
if ($fault === 'fork') {
    check($child === 0 && !in_array('lock:catalog', $events, true), 'wrong process rejoined');
    $session->release();
    exit(0);
}
$early = in_array($fault, ['unlock', 'close'], true);
check($session->cleanupFailed() === $early, 'wrong cleanup status');
if ($early) {
    check($events === ['unlock:catalog', 'close:catalog', 'close:stage', 'unlock:writers'], 'continued after failed release');
} else {
    check(in_array('write', $events, true) && in_array('flush', $events, true), 'missed transfer');
    check(in_array('close:stage', $events, true) && end($events) === 'unlock:writers', 'wrong release order');
    if (in_array($fault, ['cancel', 'release'], true)) {
        check(!in_array('lock:catalog', $events, true), 'reentered after cancellation');
    }
    if (in_array($fault, ['timeout', 'edit', 'replace'], true)) {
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
check(fileinode($stage) === $original && file_get_contents($stage) === ($early ? '' : $bytes), 'unexpected stage');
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
