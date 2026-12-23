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
final class PublicationFailureTest extends TestCase
{
    #[Test]
    #[TestWith(['false-before', 'pending'])]
    #[TestWith(['warning-before', 'pending'])]
    #[TestWith(['throw-before', 'attempting'])]
    #[TestWith(['collision', 'pending'])]
    #[TestWith(['false-after', 'pending'])]
    #[TestWith(['throw-after', 'attempting'])]
    #[TestWith(['throw-abandon', 'attempting'])]
    #[TestWith(['warning', 'committed'])]
    #[TestWith(['warning-drop', 'committed'])]
    #[TestWith(['swap-source', 'committed'])]
    #[TestWith(['swap-target', 'committed'])]
    #[TestWith(['edit', 'committed'])]
    #[TestWith(['mode', 'committed'])]
    #[TestWith(['cancel', 'committed'])]
    #[TestWith(['release', 'committed'])]
    #[TestWith(['unlink', 'committed'])]
    #[TestWith(['discard-close', 'committed'])]
    #[TestWith(['final-unlock', 'committed'])]
    public function itRetainsTheAttemptAndNeverRetriesOrRollsBackACommit(string $fault, string $state): void
    {
        if (!\function_exists('posix_geteuid') || !\function_exists('pcntl_alarm')) {
            self::markTestSkipped('Requires POSIX ownership and process deadlines');
        }
        $script = <<<'PHP'
namespace Qualimetrix\Core\FileTarget\Publication;

function rename($from, $to) {
    global $armed, $session, $proposal, $events;
    if (isset($armed)) {
        $events[] = 'rename';
        $proposal ??= $session->candidate();
    }
    return \rename($from, $to);
}

function link($from, $to) {
    global $armed, $source, $target, $events, $session, $fault, $primary, $ledger, $intent, $foreign;
    if (!isset($armed)) {
        return \link($from, $to);
    }
    $events[] = 'link';
    \Probe\check($from === $source && $to === dirname($source) . '/' . $session->candidate()->payload->snapshot, 'wrong names');
    $target = $to;
    $intent = [fileinode($ledger), file($ledger)];
    if ($fault === 'warning-before') {
        trigger_error('link unavailable', E_USER_WARNING);
        return false;
    }
    if ($fault === 'false-before') {
        return false;
    }
    if ($fault === 'throw-before') {
        throw $primary;
    }
    if ($fault === 'collision') {
        \Probe\check(file_put_contents($to, 'foreign') === 7, 'collision setup failed');
        $foreign = fileinode($to);
        return \link($from, $to);
    }
    \Probe\check(\link($from, $to), 'native link failed');
    $events[] = 'linked';
    switch ($fault) {
        case 'false-after':
            return false;
        case 'throw-after':
        case 'throw-abandon':
            throw $primary;
        case 'warning':
        case 'warning-drop':
            trigger_error('uncertain link', E_USER_WARNING);
            if ($fault === 'warning-drop') {
                \Probe\check(\unlink($to), 'cannot drop target');
            }
            break;
        case 'swap-source':
        case 'swap-target':
            \Probe\check(file_put_contents("$to.other", 'foreign') === 7, 'cannot seed replacement');
            $foreign = fileinode("$to.other");
            \Probe\check(\rename("$to.other", $fault === 'swap-source' ? $from : $to), 'cannot swap name');
            break;
        case 'edit':
            \Probe\check(file_put_contents($to, 'changed') === 7, 'cannot edit target');
            break;
        case 'mode':
            \Probe\check(chmod($to, 0644), 'cannot change mode');
            break;
        case 'cancel':
        case 'release':
            $session->$fault();
            $session->$fault();
            $events[] = $fault;
            break;
    }
    return true;
}

function flock($handle, $operation, &$blocked = null) {
    global $fault, $target, $events;
    $ok = \flock($handle, $operation, $blocked);
    if (isset($target) && $operation === LOCK_UN) {
        $events[] = $name = basename(stream_get_meta_data($handle)['uri']);
        if ($fault === 'final-unlock' && $name === 'writers') {
            return false;
        }
    }
    return $ok;
}

namespace Qualimetrix\Core\FileTarget;

function unlink($path) {
    global $armed, $source, $events, $fault;
    if (isset($armed)) {
        $events[] = 'unlink';
        \Probe\check($path === $source, 'unexpected removal');
        if ($fault === 'unlink') {
            return false;
        }
    }
    return \unlink($path);
}

function fclose($handle) {
    global $source, $target, $events, $fault;
    if (isset($target) && stream_get_meta_data($handle)['uri'] === $source) {
        $events[] = 'close';
        return \fclose($handle) && !in_array($fault, ['throw-abandon', 'discard-close'], true);
    }
    return \fclose($handle);
}

namespace Probe;

use Qualimetrix\Analysis\Snapshot\Contract\Retention\Capacity\Budget;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\Capacity\Limits;
use Qualimetrix\Analysis\Snapshot\Retention\Admission\Admission;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\Descriptor\ObservationStamp;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\PublicationClaim;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\LedgerCodec;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Maintenance\PublicationProgress;
use Qualimetrix\Infrastructure\Cache\Snapshot\Publication\PublicationAdmission;
use Qualimetrix\Infrastructure\Cache\Snapshot\Registration\RegistrationSession;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootFailure;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootRefusal;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\SnapshotRoot;

function check($ok, $message) {
    if (!$ok) {
        throw new \RuntimeException($message . ': ' . json_encode($GLOBALS['events']));
    }
}

function retained() {
    global $session, $proposal, $state, $cleanup;
    check($session->candidate() === $proposal && $session->publicationState() === $state, 'lost publication evidence');
    check($session->cleanupFailed() === $cleanup, 'wrong cleanup status');
}

pcntl_alarm(10);
[, $repo, $parent, $fault, $state] = $argv;
require "$repo/vendor/autoload.php";
umask(0077);
$events = [];
$root = "$parent/qmx-history-v1";
$ledger = "$root/ledger";
$base = AbsolutePath::fromString($parent);
$cwd = AbsolutePath::fromString(getcwd());
$generation = SnapshotRoot::pending($base, $cwd)->initialize(0)->generation;
$budget = new Budget(2, 100, 0, 0);
$admission = new PublicationAdmission(new Admission(), new Limits($budget, $budget, 1, 0, 100));
$key = str_repeat('a', 64);
$claim = new PublicationClaim($key, 'automatic', null);
$stamp = new ObservationStamp($key, $key, $key, $key, 1, 2, 1);
$session = RegistrationSession::forPublication($base, $cwd, $admission, 'payload', $stamp);
$begin = fn() => $session->begin($claim, 100, 0);
$publish = fn() => $session->publish(0);
check($begin() === 1 && $session->candidate() === null && $session->publicationState() === 'pending', 'wrong initial state');
$project = "$root/$key";
$source = "$project/.qmx-000000000001";
$inode = fileinode($source);
$primary = new \RuntimeException('interrupted link');
$armed = true;
try {
    $publish();
} catch (\RuntimeException $error) {
    if (str_starts_with($fault, 'throw-')) {
        check($error === $primary, 'lost primary exception');
    } elseif (!$error instanceof RootFailure) {
        throw $error;
    } elseif (in_array($fault, ['cancel', 'release'], true)) {
        check($error->reason === RootRefusal::Cancelled, 'lost cancellation');
    } elseif (in_array($fault, ['warning', 'warning-drop'], true)) {
        check($error->getPrevious()?->reason === 'uncertain reserved publication', 'missed warning');
    } elseif ($fault === 'unlink' || $fault === 'discard-close') {
        $reason = $fault === 'unlink' ? 'cannot remove reserved file' : 'cannot close reserved file';
        check($error->getPrevious()?->reason === $reason, 'lost discard failure');
    } elseif ($fault === 'final-unlock') {
        check($error->reason === RootRefusal::Unavailable, 'lost terminal unlock failure');
    }
}
check(isset($error, $proposal, $intent, $target), 'missing failure, proposal or link attempt');
$cleanup = in_array($fault, ['throw-abandon', 'unlink', 'discard-close', 'final-unlock'], true);
retained();
$before = LedgerCodec::decode($intent[1], $generation);
check($before->work?->phase === 'before' && $before->reservations[0]->intent == $proposal, 'wrong durable intent');
check($proposal->inode === $inode && $proposal->payload->digest === hash('sha256', 'payload'), 'wrong sealed candidate');
$linked = !str_ends_with($fault, '-before') && $fault !== 'collision';
$removed = in_array($fault, ['discard-close', 'final-unlock'], true);
$confirmed = $fault === 'final-unlock';
$expected = ['rename', 'link'];
if ($linked) {
    $expected[] = 'linked';
}
if (in_array($fault, ['cancel', 'release'], true)) {
    $expected[] = $fault;
}
if ($removed || $fault === 'unlink') {
    $expected[] = 'unlink';
}
$expected[] = 'close';
if ($confirmed) {
    $expected[] = 'rename';
}
$expected = [...$expected, 'catalog', 'writers'];
check($events === $expected, 'wrong publication or release order');
foreach ([$publish, $begin, fn() => $session->abort()] as $operation) {
    try {
        $operation();
    } catch (\LogicException) {
        continue;
    }
    throw new \RuntimeException('reused terminal session');
}
$session->release();
$session->release();
retained();
unset($operation, $publish, $begin, $session, $error, $primary);
gc_collect_cycles();
check($events === $expected, 'retried mutation or cleanup');
clearstatcache(true);
if ($confirmed) {
    check(LedgerCodec::decode(file($ledger), $generation) == PublicationProgress::confirmPublication($before), 'lost confirmation');
} else {
    check([fileinode($ledger), file($ledger)] === $intent, 'replaced or edited intent');
}
check(scandir($root) === ['.', '..', $key, 'catalog', 'ledger', 'state', 'writers'], 'unexpected root residue');
$files = $removed ? [] : [$source];
if (($linked && $fault !== 'warning-drop') || $fault === 'collision') {
    $files[] = $target;
}
check(scandir($project) === ['.', '..', ...array_map('basename', $files)], 'wrong surviving names');
foreach ($files as $path) {
    $replaced = $path === $source ? $fault === 'swap-source' : in_array($fault, ['swap-target', 'collision'], true);
    $stat = lstat($path);
    check($stat['ino'] === ($replaced ? $foreign : $inode), 'wrong surviving inode');
    check($stat['mode'] === ($fault === 'mode' ? 0100644 : 0100600), 'wrong surviving mode');
    check($stat['nlink'] === (isset($foreign) ? 1 : count($files)), 'wrong link count');
    check(file_get_contents($path) === ($replaced ? 'foreign' : ($fault === 'edit' ? 'changed' : 'payload')), 'wrong surviving bytes');
}
echo 'ok';
PHP;
        $parent = realpath(sys_get_temp_dir()) . '/qmx-publication-' . bin2hex(random_bytes(12));
        mkdir($parent, 0700);
        try {
            $run = ChildProcess::run([
                \PHP_BINARY, '-d', 'display_errors=stderr', '-r', $script, \dirname(__DIR__, 5), $parent, $fault, $state,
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
