<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Cache\Integration\Snapshot;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Infrastructure\Cache\Snapshot\Publication\LinkInspection;
use Qualimetrix\Subprocess\ChildProcess;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

require_once \dirname(__DIR__, 5) . '/scripts/subprocess/ChildProcess.php';

#[CoversClass(LinkInspection::class)]
final class LinkInspectionProcessTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function scenarios(): iterable
    {
        foreach (['link', 'open', 'read', 'probe', 'close'] as $step) {
            foreach (['false', 'warning', 'throw'] as $effect) {
                yield "$step-$effect" => ["$step-$effect"];
            }
        }
        foreach ([
            'short', 'stall', 'early-eof', 'trailing', 'no-eof', 'eof-warning', 'eof-throw',
            'join', 'leave', 'cancel', 'release', 'fork', 'unlock', 'cancel-unlock', 'cancel-close',
            'ledger-inode', 'ledger-bytes',
        ] as $scenario) {
            yield $scenario => [$scenario];
        }
    }

    #[Test]
    #[DataProvider('scenarios')]
    public function itChecksPhysicalEvidenceAndReleasesBothLocks(string $scenario): void
    {
        if (!\function_exists('posix_geteuid') || ($scenario === 'fork' && !\function_exists('pcntl_fork'))) {
            self::markTestSkipped('Requires native POSIX support.');
        }
        $parent = realpath(sys_get_temp_dir()) . '/qmx-link-' . bin2hex(random_bytes(12));
        mkdir($parent, 0700);
        try {
            $run = ChildProcess::run([
                \PHP_BINARY, '-d', 'display_errors=stderr', '-r', self::PROBE,
                \dirname(__DIR__, 5), $parent, $scenario,
            ]);
            self::assertSame(0, $run['exitCode'], $run['stderr']);
            self::assertSame('ok', $run['stdout'], $run['stderr']);
            self::assertSame('', $run['stderr']);
        } finally {
            $entries = new RecursiveDirectoryIterator($parent, FilesystemIterator::SKIP_DOTS);
            foreach (new RecursiveIteratorIterator($entries, RecursiveIteratorIterator::CHILD_FIRST) as $path => $_) {
                if (is_dir($path) && !is_link($path)) {
                    rmdir($path);
                } else {
                    unlink($path);
                }
            }
            rmdir($parent);
        }
    }

    private const string PROBE = <<<'PHP'
namespace Qualimetrix\Core\FileTarget\Publication;

function link($source, $target) {
    global $candidate;
    $ok = \link($source, $target);
    if ($target !== ($candidate ?? null)) {
        return $ok;
    }
    \Probe\check($ok, 'native link failed');
    return \Probe\inject('link', true);
}

function flock($handle, $mode, &$blocked = null) {
    global $unlocks, $scenario, $injected;
    $ok = \flock($handle, $mode, $blocked);
    if (isset($unlocks) && $mode === LOCK_UN) {
        $unlocks[] = basename(stream_get_meta_data($handle)['uri']);
        if (count($unlocks) === 1 && str_ends_with($scenario, 'unlock')) {
            $injected = true;
            return false;
        }
    }
    return $ok;
}

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Publication;

function fopen($path, $mode) {
    global $candidate, $scenario, $opens, $stream;
    \Probe\check($path === $candidate && $mode[0] === 'r' && !str_contains($mode, '+'), 'wrong payload open');
    ++$opens;
    if ($scenario === 'open-false' || $scenario === 'open-throw') {
        return \Probe\inject('open', false);
    }
    $stream = \fopen($path, $mode);
    return \Probe\inject('open', $stream);
}

function fread($handle, $length) {
    global $scenario, $size, $reads, $stream, $stage, $candidate, $inspection, $injected, $probes;
    \Probe\check($handle === $stream && ++$reads < 1000, 'wrong stream or unbounded retry');
    $remaining = $size - ftell($handle);
    if ($remaining === 0) {
        \Probe\check($length === 1 && ++$probes === 1, 'expected a single one-byte probe');
        $end = \fread($handle, $length);
        if ($scenario === 'trailing') {
            $injected = true;
            return '!';
        }
        return \Probe\inject('probe', $end);
    }
    \Probe\check($length > 0 && $length <= min(65536, $remaining), 'unbounded payload read');
    if ($scenario === 'short' && $length > 1024) {
        $injected = true;
        $length = 1024;
    }
    if ($reads === 2) {
        if ($scenario === 'stall' || $scenario === 'early-eof') {
            $injected = true;
            return '';
        }
        if (str_starts_with($scenario, 'read-')) {
            return \Probe\inject('read', \fread($handle, $length));
        }
    }
    $part = \fread($handle, $length);
    if ($reads === 1) {
        if ($scenario === 'join' || $scenario === 'leave') {
            $injected = $scenario === 'join' ? \link($candidate, $stage) : unlink($stage);
        } elseif (str_starts_with($scenario, 'cancel') || $scenario === 'release') {
            $method = $scenario === 'release' ? 'release' : 'cancel';
            $inspection->$method();
            $inspection->$method();
            \Probe\locks(true);
            $injected = true;
        }
    }
    return $part;
}

function feof($handle) {
    global $scenario, $size, $injected, $positive;
    if ($scenario === 'early-eof' && $injected) {
        return true;
    }
    $end = \feof($handle);
    if (ftell($handle) === $size && $end) {
        $positive = true;
        if ($scenario === 'no-eof') {
            $injected = true;
            return false;
        }
        return \Probe\inject('eof', true);
    }
    return $end;
}

function fclose($handle) {
    global $scenario, $closes, $stream, $injected;
    \Probe\check($handle === $stream && ++$closes === 1, 'wrong payload close');
    $ok = \fclose($handle);
    if (str_starts_with($scenario, 'ledger-')) {
        \Probe\changeLedger($scenario);
        $injected = true;
    }
    if ($scenario === 'fork') {
        $pid = pcntl_fork();
        \Probe\check($pid >= 0, 'fork failed');
        if ($pid > 0) {
            \Probe\check(pcntl_waitpid($pid, $status) === $pid && pcntl_wifexited($status)
                && pcntl_wexitstatus($status) === 0, 'child returned evidence or released parent locks');
            \Probe\locks(true);
            $injected = true;
        }
    }
    return $scenario === 'cancel-close' ? false : \Probe\inject('close', $ok);
}

namespace Probe;

use Qualimetrix\Core\FileTarget\FileIdentity;
use Qualimetrix\Core\FileTarget\Publication\StagedReplacement;
use Qualimetrix\Core\FileTarget\Resolution\TargetPath;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Cache\Snapshot\Publication\LinkInspection;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootFailure;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootRefusal;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\SnapshotRoot;

function check($ok, $message) {
    // Exceptions inside native calls may themselves become expected refusals.
    if (!$ok) {
        fwrite(STDERR, $message);
        exit(1);
    }
}
function inject($step, $result) {
    global $scenario, $injected;
    if (!str_starts_with($scenario, "$step-")) {
        return $result;
    }
    $injected = true;
    if ($scenario === "$step-throw") {
        throw new \RuntimeException($step);
    }
    if ($scenario === "$step-warning") {
        trigger_error($step, E_USER_WARNING);
        return $result;
    }
    return false;
}
function changeLedger($scenario) {
    global $root, $ledger, $rows;
    $path = "$root/ledger";
    $original = fileinode($path);
    if ($scenario === 'ledger-inode') {
        check(file_put_contents("$root/new", $ledger) === strlen($ledger), 'cannot copy ledger');
        check(chmod("$root/new", 0600) && rename("$root/new", $path), 'cannot replace ledger');
        clearstatcache(true);
        check(fileinode($path) !== $original, 'ledger inode did not change');
        return;
    }
    $rows[3][6] = 4;
    $body = '';
    foreach ($rows as $row) {
        $body .= json_encode($row, JSON_THROW_ON_ERROR) . "\n";
    }
    $changed = $body . json_encode(['end', hash('sha256', $body)]) . "\n";
    check(strlen($changed) === strlen($ledger) && $changed !== $ledger, 'invalid edit');
    check(file_put_contents($path, $changed) === strlen($changed), 'cannot edit ledger');
    clearstatcache(true);
    check(fileinode($path) === $original, 'ledger inode changed');
    $ledger = $changed;
}
function locks($held) {
    global $root;
    foreach (['writers', 'catalog'] as $name) {
        $handle = fopen("$root/$name", 're');
        $free = flock($handle, ($held ? LOCK_SH : LOCK_EX) | LOCK_NB, $blocked);
        fclose($handle);
        check($held ? !$free && $blocked === 1 : $free, "unexpected $name ownership");
    }
}

[, $repo, $parent, $scenario] = $argv;
require "$repo/vendor/autoload.php";
if (function_exists('pcntl_alarm')) {
    pcntl_alarm(10);
}
$owner = getmypid();
$base = AbsolutePath::fromString($parent);
$cwd = AbsolutePath::fromString(getcwd());
$generation = SnapshotRoot::pending($base, $cwd)->initialize(0)->generation;
$root = "$parent/qmx-history-v1";
$project = str_repeat('a', 64);
$snapshot = str_repeat('b', 64);
$directory = "$root/$project";
mkdir($directory, 0700);
$stage = "$directory/.qmx-000000000001";
$candidate = "$directory/$snapshot";
$bytes = str_repeat("x\0", 65537);
$size = strlen($bytes);
$digest = hash('sha256', $bytes);
$writer = StagedReplacement::createReserved(AbsolutePath::fromString($directory), FileIdentity::fromStat(stat($directory)), basename($stage));
$writer->seal([$bytes]);
$inode = fileinode($stage);
$rows = [
    ['qmx-ledger-v2', $generation, 4, 1, 1, 1, 0, 1, ['before', $project, 1, 0, 0]],
    ['P', $project, fileinode($directory)],
    ['R', 1, $project, 'automatic', $size, null, $inode, 'attempting'],
    ['I', $project, 1, $inode, 'automatic', $size, 3, $digest, $digest, $digest, $snapshot, $digest, $digest, 1, 2, 1, null],
];
$body = '';
foreach ($rows as $row) {
    $body .= json_encode($row, JSON_THROW_ON_ERROR) . "\n";
}
$ledger = $body . json_encode(['end', hash('sha256', $body)]) . "\n";
check(file_put_contents("$root/ledger", $ledger) === strlen($ledger), 'ledger write failed');
$injected = false;
$linkFault = str_starts_with($scenario, 'link-');
try {
    $writer->publishNew(TargetPath::resolve($candidate), static function () {});
    check(!$linkFault, 'uncertain publication succeeded');
} catch (\RuntimeException $error) {
    check($linkFault && $injected, $error->getMessage());
} finally {
    $writer->abandon();
}
if ($scenario === 'join') {
    check(unlink($stage), 'cannot start with candidate alone');
}
$opens = $reads = $probes = $closes = 0;
$positive = false;
$unlocks = [];
$inspection = LinkInspection::pending($base, $cwd);
$success = $linkFault || $scenario === 'short' || $scenario === 'fork';
$cancelled = str_starts_with($scenario, 'cancel') || $scenario === 'release';
try {
    $evidence = $inspection->inspect($generation, 1, $size, 0);
    check(getmypid() === $owner && $success && $evidence->linkedStage, 'unexpected evidence');
    check($probes === 1 && $positive, 'missing positive EOF after probe');
} catch (RootFailure $failure) {
    if (getmypid() !== $owner) {
        check($unlocks === [], 'child unlocked inherited descriptors');
        exit(0);
    }
    check(!$success, (string) $failure);
    check(!str_starts_with($scenario, 'ledger-') || $failure->reason === RootRefusal::Unsafe, 'missed final ledger change');
    check(!$cancelled || $failure->reason === RootRefusal::Cancelled, 'lost cancellation');
    check(!in_array($scenario, ['open-throw', 'read-throw', 'probe-throw', 'eof-throw'], true), 'masked native exception');
} catch (\RuntimeException $error) {
    check($injected && $scenario === $error->getMessage() . '-throw' && $scenario !== 'close-throw', 'wrong native exception');
}
check($injected && $opens === 1, 'fault not reached or candidate reopened');
check(!$cancelled || $reads === 1, 'read continued after cancellation');
check($closes === (isset($stream) ? 1 : 0) && !is_resource($stream ?? null), 'payload leaked');
check($unlocks === ['catalog', 'writers'], 'wrong release order');
$failedCleanup = str_starts_with($scenario, 'close-') || $scenario === 'cancel-close' || str_ends_with($scenario, 'unlock');
check($inspection->cleanupFailed() === $failedCleanup, 'wrong cleanup status');
locks(false);
clearstatcache(true);
check(fileinode($candidate) === $inode && file_get_contents($candidate) === $bytes, 'candidate changed');
check($scenario === 'leave' ? !file_exists($stage) : fileinode($stage) === $inode, 'unexpected stage disposition');
check(file_get_contents("$root/ledger") === $ledger, 'ledger changed');
echo 'ok';
PHP;
}
