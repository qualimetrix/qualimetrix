<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Cache\Integration\Snapshot;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Infrastructure\Cache\Snapshot\Registration\RegistrationSession;
use Qualimetrix\Subprocess\ChildProcess;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

require_once \dirname(__DIR__, 5) . '/scripts/subprocess/ChildProcess.php';

#[CoversClass(RegistrationSession::class)]
final class PublicationHistoryTest extends TestCase
{
    #[Test]
    public function itAppendsIdenticalObservationsAndScopesExactPinsToTheirProject(): void
    {
        $this->probe(<<<'PHP'
$first = appendRecord($a, 'explicit');
$second = appendRecord($a, 'explicit');
check($first->epoch === $second->epoch && $first->payload->snapshot !== $second->payload->snapshot, 'reused locator');
check($first->inode !== $second->inode, 'reused payload');
appendRecord($a, 'pin', '0e1');
appendRecord($a, 'pin', '0e2');
appendRecord($b, 'pin', '0e1', build: 'f');
refuse($a, 'pin', '0e1', RootRefusal::PinConflict);
refuse($b, 'pin', '0e1', RootRefusal::PinConflict);
refuse($a, reason: RootRefusal::Incomplete, registrationOnly: true);
appendRecord($a, 'explicit', build: 'f', advanceClock: true);
PHP);
    }

    #[Test]
    public function itFillsTheLastDirectoryAndPreservesAnEmptyProjectSelectedForRemoval(): void
    {
        $this->probe(<<<'PHP'
$limits = limits(2);
$old = appendRecord($a);
$prior = tree();
$session = writer(stamp());
check($session->begin(new PublicationClaim($b, 'automatic', null), 100, 0) === 2, 'wrong abort transaction');
$session->abort();
$after = observed();
check($after->header->revision === 9 && $after->header->transactions === 2 && $after->header->orders === 1, 'wrong abort counters');
check(scandir("$root/$b") === ['.', '..'] && $after->reservations === [], 'lost empty directory');
$remaining = tree();
unset($remaining["$root/$b"], $remaining["$root/ledger"], $prior["$root/ledger"]);
check($remaining === $prior && $after->records == [$old], 'abort changed prior history');
refuse($c);
$limits = limits(1);
refuse($a);
$limits = limits(2);
appendRecord($b);
refuse($c);
appendRecord($a);
PHP);
    }

    #[Test]
    public function itRefusesTwoProtectedProjectsWithoutSpendingTheRemainingAutomaticSlot(): void
    {
        $this->probe(<<<'PHP'
$limits = limits(2);
appendRecord($a, 'explicit');
refuse($b, 'explicit');
refuse($c, 'explicit');
appendRecord($c);
PHP);
    }

    #[Test]
    public function itChargesActualProtectedBytesAndLeavesCapacityForAutomaticHistory(): void
    {
        $this->probe(<<<'PHP'
$limits = limits(4, strlen($bytes));
appendRecord($a, 'explicit');
refuse($a, 'explicit');
refuse($b, 'explicit');
appendRecord($b);
PHP);
    }

    #[Test]
    public function itRefusesTheSixthAutomaticAcrossBuildsButAdmitsANewScope(): void
    {
        $this->probe(<<<'PHP'
foreach (['a', 'b', 'a', 'b', 'a'] as $build) {
    appendRecord($a, build: $build);
}
refuse($a);
appendRecord($a, scope: 'd');
PHP);
    }

    #[Test]
    public function itRejectsAnUnboundPriorLocatorEvenWhenTheLedgerAndNamesAgree(): void
    {
        $this->probe(<<<'PHP'
$old = appendRecord($a);
appendRecord($b);
$before = observed();
$wrong = hash('sha256', 'other locator');
$payload = new PayloadIdentity(strlen($bytes), $old->payload->digest, $wrong);
$bad = new Publication($old->claim, $old->observation, $payload, $old->order, $old->inode, $old->epoch);
$changed = new LedgerInventory($before->header, $before->projects, [$bad, $before->records[1]], []);
check(rename("$root/$a/" . $old->payload->snapshot, "$root/$a/$wrong"), 'cannot move prior record');
$encoded = encode($changed);
check(file_put_contents("$root/ledger", $encoded) === strlen($encoded), 'cannot replace ledger bytes');
check(encode(observed()) === $encoded && fileinode("$root/$a/$wrong") === $old->inode, 'invalid physical fixture');
refuse($b, reason: RootRefusal::Invalid);
PHP);
    }

    #[Test]
    public function itPreservesTheBoundStageWhenAdmissionChangesAfterTransfer(): void
    {
        $this->probe(<<<'PHP'
appendRecord($a);
$policy = new class implements AdmissionInterface {
    public int $calls = 0;
    public function admit(array $projects, Proposal $proposal, Limits $limits): Decision {
        return ++$this->calls === 1
            ? (new Admission())->admit($projects, $proposal, $limits)
            : Decision::refused(Refusal::RootPressure);
    }
};
$session = writer(stamp(), $policy);
$claim = new PublicationClaim($a, 'automatic', null);
check($session->begin($claim, 100, 0) === 2 && $policy->calls === 1, 'missing preflight');
$bound = tree();
$stage = "$root/$a/.qmx-000000000002";
check($bound[$stage]['bytes'] === '', 'expected empty bound stage');
$bound[$stage]['bytes'] = $bytes;
$denyCreation = true;
try {
    $session->publish(0);
    throw new \RuntimeException('published despite policy disagreement');
} catch (RootFailure $failure) {
    check($failure->reason === RootRefusal::Unsafe && $policy->calls === 2, 'wrong disagreement');
}
terminal($session, $claim);
check(!$attempted && tree() === $bound, 'replaced ledger, removed stage or changed prior history');
$inventory = observed();
check($inventory->work === null && count($inventory->reservations) === 1, 'unexpected intent');
$row = $inventory->reservations[0];
check($row->phase === 'bound' && $row->inode === fileinode($stage) && $row->intent === null, 'lost binding');
PHP);
    }

    private function probe(string $scenario): void
    {
        if (!\function_exists('posix_geteuid') || !\function_exists('pcntl_alarm')) {
            self::markTestSkipped('Requires POSIX ownership and process deadlines');
        }
        $script = <<<'PHP'
namespace Qualimetrix\Core\FileTarget;

function fopen($path, $mode) {
    global $denyCreation, $attempted;
    if ($denyCreation && str_starts_with($mode, 'x')) {
        $attempted = true;
        return false;
    }
    return \fopen($path, $mode);
}

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Registration;

function time() {
    return $GLOBALS['epoch'];
}

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Publication;

function time() {
    return $GLOBALS['epoch'];
}
function fopen($path, $mode) {
    if (isset($GLOBALS['published'][$path])) {
        throw new \RuntimeException('opened a prior payload');
    }
    return \fopen($path, $mode);
}

namespace Probe;

use Qualimetrix\Analysis\Snapshot\Contract\Retention\AdmissionInterface;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\Capacity\Budget;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\Capacity\Limits;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\Decision;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\Proposal;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\Refusal;
use Qualimetrix\Analysis\Snapshot\Retention\Admission\Admission;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\Descriptor\ObservationStamp;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\Descriptor\PayloadIdentity;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\LedgerInventory;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\Publication;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\PublicationClaim;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\LedgerCodec;
use Qualimetrix\Infrastructure\Cache\Snapshot\Publication\PublicationAdmission;
use Qualimetrix\Infrastructure\Cache\Snapshot\Registration\RegistrationSession;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootFailure;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootRefusal;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\SnapshotRoot;

function check($ok, $message) {
    if (!$ok) {
        throw new \RuntimeException($message);
    }
}
function limits($directories, $protectedBytes = 500) {
    $budget = new Budget(20, 1000, 10, $protectedBytes);
    return new Limits($budget, $budget, $directories, $directories - 1, 100);
}
function stamp($scope = 'a', $build = 'c') {
    return new ObservationStamp(str_repeat($scope, 64), str_repeat($build, 64), str_repeat('d', 64), str_repeat('e', 64), 1, 2, 1);
}
function writer($stamp, $policy = null) {
    global $base, $cwd, $limits, $bytes;
    $admission = new PublicationAdmission($policy ?? new Admission(), $limits);
    return RegistrationSession::forPublication($base, $cwd, $admission, $bytes, $stamp);
}
function observed() {
    global $base, $cwd;
    return SnapshotRoot::pending($base, $cwd)->observeCatalog(0)->inventory;
}
function encode($inventory) {
    return implode('', iterator_to_array(LedgerCodec::encode($inventory), false));
}
function tree() {
    global $root;
    clearstatcache(true);
    $entries = new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS);
    $image = [];
    foreach (new \RecursiveIteratorIterator($entries, \RecursiveIteratorIterator::SELF_FIRST) as $path => $entry) {
        $stat = lstat($path);
        $image[$path] = ['inode' => $stat['ino'], 'mode' => $stat['mode'], 'bytes' => $entry->isDir() ? null : file_get_contents($path)];
    }
    ksort($image);
    return $image;
}
function terminal($session, $claim) {
    check($session->candidate() === null && $session->publicationState() === 'pending', 'exposed refused candidate');
    foreach ([fn() => $session->begin($claim, 100, 0), fn() => $session->publish(0), fn() => $session->abort()] as $retry) {
        try {
            $retry();
        } catch (\LogicException) {
            continue;
        }
        throw new \RuntimeException('reused refused session');
    }
    $session->release();
    check(!$session->cleanupFailed() && $session->candidate() === null && $session->publicationState() === 'pending', 'unexpected evidence');
}
function refuse($key, $category = 'automatic', $pin = null, $reason = RootRefusal::Limit, $registrationOnly = false) {
    global $base, $cwd, $denyCreation, $attempted;
    $before = tree();
    $claim = new PublicationClaim($key, $category, $pin);
    $denyCreation = true;
    $session = $registrationOnly ? RegistrationSession::pending($base, $cwd) : writer(stamp());
    try {
        $session->begin($claim, 100, 0);
        throw new \RuntimeException('accepted a refused claim');
    } catch (RootFailure $failure) {
        check($failure->reason === $reason, 'unexpected refusal: ' . $failure->reason->name);
    }
    terminal($session, $claim);
    check(!$attempted && tree() === $before, 'preflight attempted a stage or changed the root');
    $denyCreation = false;
    observed();
}
function appendRecord($key, $category = 'automatic', $pin = null, $scope = 'a', $build = 'c', $advanceClock = false) {
    global $root, $bytes, $epoch, $published;
    $before = observed();
    $prior = tree();
    $new = !isset($prior["$root/$key"]);
    $claim = new PublicationClaim($key, $category, $pin);
    $stamp = stamp($scope, $build);
    $session = writer($stamp);
    $transaction = $session->begin($claim, 100, 0);
    check($transaction === $before->header->transactions + 1, 'wrong transaction');
    if ($advanceClock) {
        ++$epoch;
    }
    $record = $session->publish(0);
    check($session->candidate() === $record && $session->publicationState() === 'committed' && !$session->cleanupFailed(), 'wrong terminal state');
    check($record->epoch === $epoch && $record->order === $before->header->orders + 1, 'wrong clock or global order');
    check($record->claim->project === $key && $record->claim->category === $category && $record->claim->pin === $pin, 'wrong claim');
    check($record->observation == $stamp && $record->payload->digest === hash('sha256', $bytes), 'wrong observation or digest');
    $path = "$root/$key/" . $record->payload->snapshot;
    $published[$path] = true;
    $after = observed();
    check($after->header->revision === $before->header->revision + ($new ? 5 : 4), 'wrong revision');
    check($after->header->transactions === $transaction && $after->header->orders === $record->order, 'wrong counters');
    $expected = new LedgerInventory($after->header, $after->projects, [...$before->records, $record], []);
    check(encode($expected) === encode($after), 'changed prior records or left pending work');
    $image = tree();
    check(!isset($prior[$path]) && $image[$path]['inode'] === $record->inode && $image[$path]['bytes'] === $bytes, 'wrong payload');
    unset($image[$path], $image["$root/ledger"], $prior["$root/ledger"]);
    if ($new) {
        unset($image["$root/$key"]);
    }
    check($image === $prior, 'changed prior names, bytes or identities');
    return $record;
}

pcntl_alarm(15);
[, $repo, $parent] = $argv;
require "$repo/vendor/autoload.php";
$epoch = 123456;
$attempted = $denyCreation = false;
$published = [];
$base = AbsolutePath::fromString($parent);
$cwd = AbsolutePath::fromString(getcwd());
$root = "$parent/qmx-history-v1";
SnapshotRoot::pending($base, $cwd)->initialize(0);
$limits = limits(4);
$bytes = "payload\0";
$a = '0e' . str_repeat('0', 61) . '1';
$b = '0e' . str_repeat('0', 61) . '2';
$c = '0e' . str_repeat('0', 61) . '3';
PHP;
        $parent = realpath(sys_get_temp_dir()) . '/qmx-history-' . bin2hex(random_bytes(12));
        mkdir($parent, 0700);
        try {
            $run = ChildProcess::run([
                \PHP_BINARY, '-d', 'display_errors=stderr', '-r', $script . "\n" . $scenario . "\necho 'ok';",
                \dirname(__DIR__, 5), $parent,
            ]);
            self::assertSame(0, $run['exitCode'], $run['stderr']);
            self::assertSame('ok', $run['stdout'], $run['stderr']);
            self::assertSame('', $run['stderr']);
        } finally {
            $entries = new RecursiveDirectoryIterator($parent, RecursiveDirectoryIterator::SKIP_DOTS);
            foreach (new RecursiveIteratorIterator($entries, RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
                $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            }
            rmdir($parent);
        }
    }
}
