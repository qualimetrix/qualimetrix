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
        foreach (self::controls() as [$name]) {
            foreach (['create', 'link', 'discard'] as $action) {
                yield "$action $name" => ["$action:$name"];
            }
        }
        yield 'before catalog release' => ['unlock:catalog'];
        yield 'before barrier release' => ['unlock:writers'];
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
        yield 'ledger' => ['ledger'];
        yield 'marker' => ['state'];
    }

    #[Test]
    #[DataProvider('controls')]
    public function itPreservesLinkedControlsWhenStageRemovalFails(string $role): void
    {
        $this->probe(<<<'PHP'
$failDiscard = $scenario;
$owner = pending();
try {
    $owner->initialize(0);
    throw new RuntimeException('ignored failed discard');
} catch (RootFailure $failure) {
    check($failure->reason === RootRefusal::Unavailable, $failure->getMessage());
    check(!$owner->completed() && $owner->cleanupFailed(), 'lost discard failure');
} finally {
    unset($failDiscard);
    $owner->release();
}
check(($discardHits ?? 0) === 1 && $lastCut === "link:$scenario", 'wrong failed unlink');
checkPrefix($lastCut);
reopen(false);
PHP, $role);
    }

    #[Test]
    #[TestWith(['ledger'])]
    #[TestWith(['state'])]
    public function itRequiresTheExactBootstrapAddressInBothListings(string $role): void
    {
        $this->probe(<<<'PHP'
$hideStage = "create:$scenario";
$hidden = 0;
attempt('initialize', RootRefusal::Unsafe);
check($lastCut === $hideStage && $hidden === 2, 'missed stage listing or linked a control');
checkPrefix($scenario === 'ledger' ? 'discard:catalog' : 'discard:ledger');
reopen(false);
PHP, $role);
    }

    #[Test]
    #[DataProvider('controls')]
    public function itChecksTheSealedIdentityAfterDiscardForEveryControl(string $role): void
    {
        $this->probe(<<<'PHP'
$onCut = static function ($cut) use ($scenario) {
    if ($cut === "discard:$scenario") {
        substitute($scenario);
        $GLOBALS['swaps'][] = $cut;
    }
};
$owner = pending();
try {
    $owner->initialize(0);
    throw new RuntimeException('accepted substituted control');
} catch (RootFailure $failure) {
    check($failure->reason === RootRefusal::Unsafe, $failure->getMessage());
    check(!$owner->completed() && !$owner->cleanupFailed(), 'wrong substitution outcome');
} finally {
    unset($onCut);
    $owner->release();
}
check(($swaps ?? []) === ["discard:$scenario"] && $lastCut === "discard:$scenario", 'wrong swap phase');
checkPrefix($lastCut);
reopen($scenario === 'state');
PHP, $role);
    }

    #[Test]
    #[TestWith(['catalog'])]
    #[TestWith(['state'])]
    public function itRetainsThePublishedIdentityAcrossTheNextDirectoryScan(string $role): void
    {
        $this->probe(<<<'PHP'
$swapAfter = "discard:$scenario";
$owner = pending();
try {
    $owner->initialize(0);
    throw new RuntimeException('accepted replacement during listing');
} catch (RootFailure $failure) {
    check($failure->reason === RootRefusal::Unsafe, $failure->getMessage());
    check(!$owner->completed() && !$owner->cleanupFailed(), 'wrong listing outcome');
} finally {
    $owner->release();
}
check(($listingSwaps ?? []) === ["discard:$scenario"] && $lastCut === "discard:$scenario", 'wrong swap phase');
checkPrefix($lastCut);
reopen($scenario === 'state');
PHP, $role);
    }

    #[Test]
    #[DataProvider('controls')]
    public function itRefusesAnUnavailableControlAfterRemovingTheStage(string $role): void
    {
        $this->probe(<<<'PHP'
$onCut = static function ($cut) use ($scenario, $directory) {
    if ($cut === "discard:$scenario") {
        check(unlink("$directory/$scenario"), 'removal failed');
        $GLOBALS['removed'][] = $cut;
    }
};
attempt('initialize', RootRefusal::Unavailable);
unset($onCut);
check(($removed ?? []) === ["discard:$scenario"] && $lastCut === "discard:$scenario", 'wrong disappearance phase');
$prior = ['writers' => 'mkdir', 'catalog' => 'discard:writers', 'ledger' => 'discard:catalog', 'state' => 'discard:ledger'];
checkPrefix($prior[$scenario]);
reopen(false);
PHP, $role);
    }

    #[Test]
    #[TestWith(['create:state'])]
    #[TestWith(['discard:state'])]
    public function itRetainsTheVerifiedLedgerIdentityThroughStatePublication(string $phase): void
    {
        $this->probe(<<<'PHP'
$reads = [];
$onLedgerRead = static function ($handle) use (&$reads) {
    check(!available('catalog', LOCK_SH), 'unprotected bootstrap read');
    $reads[] = [$GLOBALS['lastCut'], fstat($handle)['ino']];
};
$onCut = static function ($cut) use ($scenario, &$reads) {
    if ($cut === 'create:state') {
        check($reads === [['discard:ledger', inventory()['ledger'][0]]], 'missing ledger readback before state');
    }
    if ($cut === $scenario) {
        substitute('ledger');
        $GLOBALS['swaps'][] = $cut;
    }
};
$owner = pending();
try {
    $owner->initialize(0);
    throw new RuntimeException('accepted substituted bootstrap ledger');
} catch (RootFailure $failure) {
    check($failure->reason === RootRefusal::Unsafe, $failure->getMessage());
    check(!$owner->completed() && !$owner->cleanupFailed(), 'wrong substitution outcome');
} finally {
    unset($onCut, $onLedgerRead);
    $owner->release();
}
check(($swaps ?? []) === [$scenario] && $lastCut === $scenario, 'wrong substitution timing');
$complete = $scenario === 'discard:state';
checkPrefix($complete ? 'discard:state' : 'discard:ledger');
reopen($complete);
PHP, $phase);
    }

    #[Test]
    #[TestWith(['ledger'])]
    #[TestWith(['state'])]
    public function itStopsAfterTheStagedReaderFailsToCloseFollowingUnlink(string $role): void
    {
        $this->probe(<<<'PHP'
$failReader = $scenario;
$owner = pending();
try {
    $owner->initialize(0);
    throw new RuntimeException('ignored failed reader close');
} catch (RootFailure $failure) {
    check($failure->reason === RootRefusal::Unavailable, $failure->getMessage());
    check(!$owner->completed() && $owner->cleanupFailed(), 'lost reader close failure');
    check(available('writers') && available('catalog'), 'retained locks after failed discard');
} finally {
    unset($failReader);
    $owner->release();
}
check(($readerHits ?? 0) === 1 && $lastCut === "discard:$scenario", 'wrong failed close');
checkPrefix($lastCut);
reopen($scenario === 'state');
PHP, $role);
    }

    /** @return iterable<string, array{string}> */
    public static function documentCuts(): iterable
    {
        foreach (['ledger', 'state'] as $role) {
            foreach (['create', 'link', 'discard'] as $action) {
                yield "$action $role" => ["$action:$role"];
            }
        }
    }

    #[Test]
    #[DataProvider('documentCuts')]
    public function itCompletesHandoffBeforeReportingCancellationDuringDocumentPublication(string $cut): void
    {
        $this->probe(<<<'PHP'
$owner = pending();
$onCut = static function ($event) use ($scenario, $owner) {
    if ($event === $scenario) {
        $owner->cancel();
        $GLOBALS['protected'][] = !available('writers', LOCK_SH) && !available('catalog', LOCK_SH);
    }
};
try {
    $owner->initialize(0);
    throw new RuntimeException('ignored cancellation');
} catch (RootFailure $failure) {
    check($failure->reason === RootRefusal::Cancelled, $failure->getMessage());
    check(($protected ?? []) === [true], 'missing protected cancellation');
    check($owner->completed() && !$owner->cleanupFailed(), 'incomplete handoff');
    check(available('writers') && available('catalog'), 'initializer retained locks');
} finally {
    unset($onCut);
    $owner->release();
}
checkPrefix('discard:state');
reopen(true);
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
    $GLOBALS['onUnlock'] = static function ($role) {
        check(!available('writers', LOCK_SH), 'barrier released before unlock');
        check(available('catalog', LOCK_SH) === ($role === 'writers'), 'wrong catalog release phase');
        cut("unlock:$role");
    };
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
checkPrefix($scenario);
$complete = in_array($scenario, ['discard:state', 'unlock:catalog', 'unlock:writers', 'returned'], true);
reopen($complete);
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
    $closeRole = $scenario === 'late' ? 'ledger' : 'state';
    $closeHits = $markerHits = 0;
    $afterDocumentClose = static function () use ($scenario, $directory) {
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
        check($closeHits === 1 && $markerHits === (int) ($scenario === 'late'), 'wrong authority hook phase');
        check(available('writers') && available('catalog'), 'cleanup stopped early');
    } finally {
        unset($afterDocumentClose, $onMarker);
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
    #[TestWith(['state'])]
    #[TestWith(['ledger'])]
    public function itRejectsShortReadsAndDocumentReplacementDuringClose(string $role): void
    {
        $this->probe(<<<'PHP'
attempt('initialize');
$shortRead = $scenario;
attempt('enterWriter', RootRefusal::Unavailable);
check(($shortHits ?? 0) === 1, 'missed short read');
unset($shortRead);
$closeRole = $scenario;
$original = inventory();
$afterDocumentClose = static function () use ($scenario) {
    substitute($scenario);
};
try {
    attempt('enterExclusive', RootRefusal::Unsafe);
    check(($closeHits ?? 0) === 1, 'missed replacement');
} finally {
    unset($afterDocumentClose);
}
check(inventory() !== $original, 'replacement disappeared');
attempt('enterExclusive');
PHP, $role);
    }

    #[Test]
    #[TestWith(['state', 'valid'])]
    #[TestWith(['state', 'invalid'])]
    #[TestWith(['ledger', 'valid'])]
    #[TestWith(['ledger', 'invalid'])]
    public function itPreservesInvalidContentOverDocumentCloseFailure(string $role, string $content): void
    {
        $this->probe(<<<'PHP'
attempt('initialize');
$path = "$directory/$scenario";
if ($event === 'invalid') {
    $bytes = file_get_contents($path);
    $bytes[0] = '!';
    check(file_put_contents($path, $bytes) === strlen($bytes), 'corruption failed');
}
$before = inventory();
$closeRole = $scenario;
$afterDocumentClose = static fn() => false;
attempt('enterWriter', $event === 'invalid' ? RootRefusal::Invalid : RootRefusal::Unavailable);
unset($afterDocumentClose);
check(($closeHits ?? 0) === 1, 'wrong document close count');
check($before === inventory(), 'changed documents after close failure');
check(available('writers') && available('catalog'), 'failed close retained locks');
PHP, $role, $content);
    }

    #[Test]
    public function itSeparatesPopulatedLedgerReadsFromInitialAdmission(): void
    {
        $this->probe(<<<'PHP'
attempt('initialize');
$path = "$directory/ledger";
$generation = file("$directory/state", FILE_IGNORE_NEW_LINES)[2];
$body = '["qmx-ledger-v2","' . $generation . '",7,7,0,7,0,0]' . "\n";
for ($i = 1; $i <= 7; ++$i) {
    $body .= '["P","' . str_repeat((string) $i, 64) . '",' . $i . ']' . "\n";
}
$image = $body . '["end","' . hash('sha256', $body) . '"]' . "\n";
$root = pending();
$root->enterExclusive(0);
try {
    check(strlen($image) > 512 && file_put_contents($path, $image) === strlen($image), 'fixture');
    $onLine = static function ($handle, $line) use (&$reads) {
        check(!available('catalog', LOCK_SH) && !available('writers', LOCK_SH), 'unlocked read');
        $reads[] = $line;
        return $line;
    };
    $f = fopen($path, 're');
    $lines = \Qualimetrix\Infrastructure\Cache\Snapshot\Root\LedgerInput::lines($f, strlen($image));
    $inventory = \Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\LedgerCodec::decode($lines, $generation);
    check(count($inventory->projects) === 7 && fclose($f), 'populated decode');
    check($reads === [...file($path), false], 'missing terminal probe');
    $reads = [];
    try {
        $root->assertActive();
        throw new RuntimeException('admitted populated ledger');
    } catch (RootFailure $failure) {
        check($failure->reason === RootRefusal::Invalid && $reads === [...file($path), false], 'early rejection');
    }
} finally {
    unset($onLine);
    $root->release();
}
check(file_get_contents($path) === $image, 'changed populated inventory');
PHP);
    }

    #[Test]
    public function itBoundsDocumentAdmissionAndIndividualPhysicalReads(): void
    {
        $this->probe(<<<'PHP'
attempt('initialize');
$path = "$directory/ledger";
foreach ([2048, 2049, 2050, 24 * 1024 * 1024, 24 * 1024 * 1024 + 1] as $size) {
    $f = fopen($path, 'wb');
    check(ftruncate($f, $size) && fclose($f), 'sparse fixture failed');
    $lengths = [];
    $closeRole = 'ledger';
    $closeHits = 0;
    $afterDocumentClose = static fn() => true;
    $onLine = static function ($handle, $line) use (&$lengths) {
        $lengths[] = [strlen($line), ftell($handle)];
        return $line;
    };
    attempt('enterWriter', RootRefusal::Invalid);
    $opened = $size <= 24 * 1024 * 1024;
    $limit = min($size, 2049);
    check($closeHits === (int) $opened, "wrong open boundary: $size");
    check($lengths === ($opened ? [[$limit, $limit]] : []), "wrong read boundary: $size");
    unset($onLine, $afterDocumentClose);
}
PHP);
    }

    #[Test]
    public function itRequiresPositiveEofEvenWhenTheInspectedLengthMatches(): void
    {
        $this->probe(<<<'PHP'
attempt('initialize');
$closeRole = 'ledger';
$afterDocumentClose = static fn() => true;
$denyLedgerEnd = true;
attempt('enterWriter', RootRefusal::Unavailable);
check(($endHits ?? 0) === 1 && ($closeHits ?? 0) === 1, 'missed terminal EOF or close');
unset($denyLedgerEnd, $afterDocumentClose);
attempt('enterWriter');
PHP);
    }

    #[Test]
    public function itPreservesTheNewLedgerAndLegacyMarkerWithoutReadingTheLedger(): void
    {
        $this->probe(<<<'PHP'
attempt('initialize');
$marker = "$directory/state";
$initial = checkPrefix('returned');
$fields = explode("\n", $initial['state'][3]);
$closeRole = 'ledger';
$afterDocumentClose = static fn() => true;
$onLedgerRead = static function () { throw new RuntimeException('read ledger under legacy marker'); };
foreach (['qmx-history-v1', 'qmx-history-v1+ledger1', 'qmx-history-v1+ledger2'] as $magic) {
    $body = $magic . "\n" . implode("\n", array_slice($fields, 1, 5)) . "\n";
    $bytes = $body . hash('sha256', $body) . "\n";
    check(file_put_contents($marker, $bytes) === strlen($bytes), 'wrong marker length');
    $before = $initial;
    $before['state'][3] = $bytes;
    foreach (['initialize', 'enterWriter', 'enterExclusive', 'enter', 'observeCatalog'] as $method) {
        attempt($method, RootRefusal::Invalid);
        check(!isset($closeHits) && inventory() === $before, "changed incompatible root: $magic $method");
    }
}
PHP);
    }

    #[Test]
    public function itPreservesTheSlotMarkerAndLegacyLedgerAfterReadingTheLedger(): void
    {
        $this->probe(<<<'PHP'
attempt('initialize');
$before = checkPrefix('returned');
$generation = explode("\n", $before['state'][3])[2];
$body = "qmx-ledger-v1\n$generation\n0\n";
$bytes = $body . hash('sha256', $body) . "\n";
check(file_put_contents("$directory/ledger", $bytes) === strlen($bytes), 'wrong ledger length');
$before['ledger'][3] = $bytes;
$onLedgerRead = static function () { ++$GLOBALS['reads']; };
foreach (['initialize', 'enterWriter', 'enterExclusive', 'enter', 'observeCatalog'] as $method) {
    $reads = 0;
    attempt($method, RootRefusal::Invalid);
    check($reads === 1 && inventory() === $before, "missed read or changed incompatible root: $method");
}
PHP);
    }

    #[Test]
    public function itRequiresPhysicalCompletionEvenAfterAnIntactTrailer(): void
    {
        $this->probe(<<<'PHP'
attempt('initialize');
$path = "$directory/ledger";
$valid = file_get_contents($path);
foreach (['hidden', 'false', 'empty', 'warning', 'eofWarning', 'fragment', 'excess'] as $fault) {
    file_put_contents($path, $valid . ($fault === 'hidden' ? 'X' : ''));
    $hits = 0;
    $onLine = static function ($handle, $line) use ($fault, &$hits) {
        ++$hits;
        if ($fault === 'hidden' && $line === 'X') {
            check(feof($handle), 'missing physical EOF');
            return false;
        }
        if ($fault === 'warning') {
            trigger_error('read fault', E_USER_WARNING);
        }
        return match ($fault) {
            'false' => false,
            'empty' => '',
            'fragment' => substr($line, 0, -1),
            'excess' => $line . str_repeat('x', 500),
            default => $line,
        };
    };
    $warnEnd = $fault === 'eofWarning';
    attempt('enterWriter', RootRefusal::Unavailable);
    check($hits === (in_array($fault, ['hidden', 'eofWarning'], true) ? 3 : 1), "wrong reads: $fault");
    unset($onLine, $warnEnd);
}
PHP);
    }

    #[Test]
    public function itChecksIdentityBeforeReportingMalformedRowsAndPreservesTheFirstFailure(): void
    {
        $this->probe(<<<'PHP'
attempt('initialize');
$path = "$directory/ledger";
$valid = file_get_contents($path);
$closeRole = 'ledger';
$afterDocumentClose = static fn() => false;
foreach ([1, 2] as $at) {
    foreach (['content', 'swap', 'mode', 'size', 'io'] as $fault) {
        $hits = $closeHits = 0;
        $onLine = static function ($handle, $line) use ($at, $fault, $path, &$hits) {
            if (++$hits !== $at) {
                return $line;
            }
            if ($fault === 'swap' || $fault === 'io') {
                substitute('ledger');
            } elseif ($fault === 'mode') {
                chmod($path, 0640);
            } elseif ($fault === 'size') {
                file_put_contents($path, 'X', FILE_APPEND);
            }
            if ($fault === 'io') {
                trigger_error('read fault', E_USER_WARNING);
            }
            $line[0] = '!';
            return $line;
        };
        attempt('enterWriter', match ($fault) {
            'content' => RootRefusal::Invalid,
            'io' => RootRefusal::Unavailable,
            default => RootRefusal::Unsafe,
        });
        check($hits === $at && $closeHits === 1, 'over-read or wrong close count');
        unset($onLine);
        chmod($path, 0600);
        file_put_contents($path, $valid);
    }
}
PHP);
    }

    #[Test]
    public function itRechecksLedgerBytesAfterPublishingTheMarker(): void
    {
        $this->probe(<<<'PHP'
$onCut = static function ($cut) use ($directory) {
    if ($cut === 'discard:state') {
        $path = "$directory/ledger";
        $before = inventory()['ledger'];
        $bytes = $before[3];
        $bytes[strpos($bytes, "\n") + 1] = '!';
        check(file_put_contents($path, $bytes) === strlen($before[3]), 'length changed');
        check(inventory()['ledger'][0] === $before[0], 'inode changed');
        $GLOBALS['changed'] = true;
    }
};
attempt('initialize', RootRefusal::Invalid);
check(isset($changed), 'missed mutation');
PHP);
    }

    #[Test]
    public function itReadsTheCurrentLedgerAfterCatalogAcquisition(): void
    {
        $this->probe(<<<'PHP'
attempt('initialize');
foreach (['initialize', 'enterWriter', 'enterExclusive', 'enter'] as $method) {
    $observations = [];
    $onLocked = static function ($role) use (&$observations) {
        $observations[] = $role;
        if ($role === 'catalog') {
            substitute('ledger');
        }
    };
    $onLedgerRead = static function ($handle) use (&$observations, $directory) {
        check(!available('catalog', LOCK_SH), 'ledger read without catalog');
        check(fstat($handle)['ino'] === fileinode("$directory/ledger"), 'read stale ledger');
        $observations[] = 'read';
    };
    attempt($method);
    unset($onLocked, $onLedgerRead);
    $expected = ['writers', 'catalog', 'read'];
    if ($method !== 'initialize') {
        $expected[] = 'read';
    }
    check($observations === $expected, json_encode($observations));
}
PHP);
    }

    #[Test]
    public function itNeverMistakesItsOwnDirectoryForARivalAfterRepeatedChurn(): void
    {
        $this->probe(<<<'PHP'
$onCut = static function ($event) use ($parent) {
    if ($event === 'mkdir') {
        $GLOBALS['afterScan'] = [
            1 => static fn() => mkdir("$parent/ast-v1"),
            3 => static fn() => rmdir("$parent/ast-v1"),
        ];
    }
};
attempt('initialize', RootRefusal::Unstable);
check($scanPass === 4 && $scanHits === [1, 3], 'wrong churn timing');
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
        $GLOBALS['afterScan'] = [1 => static fn() => rename("$parent/ast-v1", "$parent/.clearing-0123456789abcdef")];
    }
};
attempt('initialize');
check($scanHits === [1], 'missing concurrent AST detach');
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

    #[Test]
    #[TestWith(['catalog', 'clean'])]
    #[TestWith(['catalog', 'fault'])]
    #[TestWith(['writers', 'clean'])]
    #[TestWith(['writers', 'fault'])]
    public function itRefusesInheritedCatalogResultsDuringLockClose(string $role, string $fault): void
    {
        $this->probe(<<<'PHP'
attempt('initialize');
$owner = pending();
$original = getmypid();
$closed = [];
$onClose = static function ($role) use ($scenario, $event, $directory, &$closed, &$childOk) {
    $closed[] = $role;
    if ($role !== $scenario) {
        return;
    }
    check(available('catalog'), 'catalog still held');
    if ($role === 'writers') {
        $rival = fopen("$directory/writers", 're');
        check(flock($rival, LOCK_EX | LOCK_NB), 'could not take released barrier');
    } else {
        check(available('writers', LOCK_SH) && !available('writers'), 'missing shared barrier');
    }
    $pid = pcntl_fork();
    check($pid >= 0, 'fork failed');
    if ($pid === 0) {
        pcntl_alarm(5);
        if ($event === 'fault') {
            throw new RuntimeException('child close failure');
        }
        return;
    }
    check(pcntl_waitpid($pid, $status) === $pid, 'wait failed');
    $childOk = pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0;
    check(!available('writers'), 'child unlocked barrier');
    if (isset($rival)) {
        fclose($rival);
    }
};
try {
    $result = $owner->observeCatalog(0);
    check(getmypid() === $original, 'child returned an observation');
} catch (RootFailure $failure) {
    check(getmypid() !== $original && $failure->reason === RootRefusal::Unsafe, $failure->getMessage());
    check(!$owner->completed() && $owner->cleanupFailed() === ($event === 'fault'), 'wrong inherited outcome');
    check($closed === ['catalog', 'writers'], 'incomplete child close');
    exit(0);
}
check($childOk && $closed === ['catalog', 'writers'], 'child failed or wrong close order');
check($owner->completed() && !$owner->cleanupFailed() && $result->inventory->header->revision === 0, 'parent failed');
check(available('writers') && available('catalog'), 'parent retained locks');
PHP, $role, $fault);
    }

    #[Test]
    public function itStopsContendingCatalogObserversBeforeReadingTheLedger(): void
    {
        $this->probe(<<<'PHP'
attempt('initialize');
foreach (['writers', 'catalog'] as $name) {
    $lock = fopen("$directory/$name", 're');
    check(flock($lock, LOCK_EX | LOCK_NB), 'fixture lock');
    competitor(static function () use ($name) {
        $GLOBALS['onLedgerRead'] = static fn() => throw new RuntimeException('premature ledger read');
        $GLOBALS['onLocked'] = static function ($role) use (&$held) { $held[] = $role; };
        $observer = pending();
        try {
            $observer->observeCatalog(0);
            throw new RuntimeException('observed a busy catalog');
        } catch (RootFailure $failure) {
            check($failure->reason === RootRefusal::Busy && !$observer->completed(), $failure->getMessage());
        }
        check(($held ?? []) === ($name === 'catalog' ? ['writers'] : []), 'wrong acquisition order');
        check(available($name === 'catalog' ? 'writers' : 'catalog'), 'partial lock leaked');
    });
    check(!available($name, LOCK_SH), 'lost competing lock');
    fclose($lock);
}
PHP);
    }

    #[Test]
    #[TestWith(['cancel'])]
    #[TestWith(['release'])]
    #[TestWith(['cleanup'])]
    public function itWithholdsCatalogResultsOnCancellationOrFailedCleanup(string $action): void
    {
        $this->probe(<<<'PHP'
attempt('initialize');
$owner = pending();
$onLedgerRead = static function () use ($owner, $scenario, &$protected) {
    if ($scenario !== 'cleanup') {
        $owner->$scenario();
    }
    $protected = available('writers', LOCK_SH) && !available('writers') && !available('catalog', LOCK_SH);
};
if ($scenario !== 'release') {
    $silentUnlock = 'catalog';
}
try {
    $owner->observeCatalog(0);
    throw new RuntimeException('returned after cancellation or failed cleanup');
} catch (RootFailure $failure) {
    check($failure->reason === ($scenario === 'cleanup' ? RootRefusal::Unavailable : RootRefusal::Cancelled), $failure->getMessage());
    check($protected && !$owner->completed() && $owner->cleanupFailed() === isset($silentUnlock), 'wrong cancellation outcome');
    check(available('writers') && available('catalog'), 'incomplete release');
}
PHP, $action);
    }

    #[Test]
    public function itRefusesAnObserverInheritedBeforeItsFirstRead(): void
    {
        $this->probe(<<<'PHP'
attempt('initialize');
$observer = pending();
competitor(static function () use ($observer) {
    $GLOBALS['onLocked'] = static fn() => throw new RuntimeException('acquired an inherited operation');
    try {
        $observer->observeCatalog(0);
        throw new RuntimeException('accepted inherited observer');
    } catch (RootFailure $failure) {
        check($failure->reason === RootRefusal::Unsafe && !$observer->completed(), 'wrong inherited refusal');
    }
});
$observer->observeCatalog(0);
check($observer->completed(), 'parent observation failed');
PHP);
    }

    #[Test]
    public function itRejectsANewRootEntryAfterTheLastProjectHasBeenReached(): void
    {
        $this->probe(<<<'PHP'
attempt('initialize');
$generation = file("$directory/state", FILE_IGNORE_NEW_LINES)[2];
$key = str_repeat('a', 64);
$existing = "$directory/$key";
$extra = $directory . '/' . str_repeat('b', 64);
$payload = "$existing/.qmx-000000000001";
check(mkdir($existing, 0700) && chmod($existing, 0700), 'project fixture');
try {
    check(touch($payload) && chmod($payload, 0600), 'stage fixture');
    $inode = fileinode($payload);
    $body = '';
    foreach ([
        ['qmx-ledger-v2', $generation, 2, 1, 0, 1, 0, 1],
        ['P', $key, fileinode($existing)],
        ['R', 1, $key, 'automatic', 4, null, $inode, 'bound'],
    ] as $row) {
        $body .= json_encode($row) . "\n";
    }
    $image = $body . '["end","' . hash('sha256', $body) . '"]' . "\n";
    check(file_put_contents("$directory/ledger", $image) === strlen($image), 'ledger fixture');
    pending()->observeCatalog(0);
    $snapshot = static function () use ($directory) {
        clearstatcache(true);
        $entries = [];
        foreach (array_diff(scandir($directory), ['.', '..']) as $name) {
            $path = "$directory/$name";
            $entries[$name] = [fileinode($path), fileperms($path), is_dir($path) ? scandir($path) : file_get_contents($path)];
        }
        return $entries;
    };
    $onPayload = static function () use ($extra, $snapshot, &$afterInsertion) {
        if (!isset($afterInsertion)) {
            check(!available('catalog', LOCK_SH) && mkdir($extra, 0700), 'missed protected insertion');
            $afterInsertion = $snapshot();
        }
    };
    $owner = pending();
    try {
        $owner->observeCatalog(0);
        throw new RuntimeException('missed late root entry');
    } catch (RootFailure $failure) {
        check($failure->reason === RootRefusal::Unsafe && !$owner->completed(), $failure->getMessage());
    }
    check(isset($afterInsertion) && $snapshot() === $afterInsertion, 'changed root after insertion');
    check(fileinode($payload) === $inode && filesize($payload) === 0, 'changed stage');
    check(available('writers') && available('catalog') && !$owner->cleanupFailed(), 'failed release');
} finally {
    if (is_dir($extra)) {
        rmdir($extra);
    }
    unlink($payload);
    rmdir($existing);
}
PHP);
    }

    #[Test]
    public function itAllowsGrowthOfABoundStageAndBoundsRepeatedParentScans(): void
    {
        $this->probe(<<<'PHP'
attempt('initialize');
$generation = file("$directory/state", FILE_IGNORE_NEW_LINES)[2];
$rows = [['qmx-ledger-v2', $generation, 12, 12, 0, 12, 0, 1]];
$projects = [];
try {
    for ($i = 1; $i <= 12; ++$i) {
        $key = sprintf('%064x', $i);
        $path = "$directory/$key";
        check(mkdir($path, 0700) && chmod($path, 0700), 'mkdir');
        $projects[] = $path;
        $rows[] = ['P', $key, fileinode($path)];
    }
    $payload = "$path/.qmx-00000000000c";
    check(touch($payload) && chmod($payload, 0600), 'stage');
    $rows[] = ['R', 12, $key, 'automatic', 4, null, fileinode($payload), 'bound'];
    $body = '';
    foreach ($rows as $row) {
        $body .= json_encode($row) . "\n";
    }
    $image = $body . '["end","' . hash('sha256', $body) . '"]' . "\n";
    check(file_put_contents("$directory/ledger", $image) === strlen($image), 'ledger');
    $onPayload = static function () use ($payload, $directory) {
        if (isset($GLOBALS['grew'])) {
            return;
        }
        competitor(static function () use ($payload, $directory) {
            $w = fopen("$directory/writers", 're');
            check(flock($w, LOCK_SH | LOCK_NB) && !available('catalog', LOCK_SH), 'wrong locks');
            check(file_put_contents($payload, 'data', FILE_APPEND) === 4, 'append');
            fclose($w);
        });
        $GLOBALS['grew'] = true;
    };
    $catalogOpens = [];
    $result = pending()->observeCatalog(0);
    check(isset($grew) && $result->inventory->reservations[0]->maximum === 4, 'lost reservation');
    check($catalogOpens[$parent] <= 8 && $catalogOpens[$directory] <= 8, 'repeated root scans');
    foreach ($projects as $projectPath) {
        check($catalogOpens[$projectPath] === 4, 'wrong project scan count');
    }
} finally {
    if (isset($payload) && is_file($payload)) {
        unlink($payload);
    }
    foreach ($projects as $projectPath) {
        rmdir($projectPath);
    }
}
PHP);
    }

    #[Test]
    #[TestWith(['clean'])]
    #[TestWith(['swap'])]
    #[TestWith(['omit'])]
    #[TestWith(['unstable'])]
    #[TestWith(['uid'])]
    #[TestWith(['dev'])]
    public function itChecksCatalogNamesAndParentIdentityWithoutReadingPayloads(string $fault): void
    {
        $this->probe(<<<'PHP'
attempt('initialize');
$generation = file("$directory/state", FILE_IGNORE_NEW_LINES)[2];
$key = str_repeat('a', 64);
$leaf = str_repeat('b', 64);
$project = "$directory/$key";
$payload = "$project/$leaf";
check(mkdir($project, 0700) && chmod($project, 0700), 'project fixture');
try {
    check(file_put_contents($payload, 'abc') === 3 && chmod($payload, 0600), 'payload fixture');
    $inode = fileinode($payload);
    $body = '';
    foreach ([
        ['qmx-ledger-v2', $generation, 2, 1, 1, 1, 1, 0],
        ['P', $key, fileinode($project)],
        ['C', $key, 1, $inode, 'automatic', 3, 0, $key, $key, $key, $leaf, $key, $key, 1, 2, 1, null],
    ] as $row) {
        $body .= json_encode($row) . "\n";
    }
    $image = $body . '["end","' . hash('sha256', $body) . '"]' . "\n";
    check(file_put_contents("$directory/ledger", $image) === strlen($image), 'ledger fixture');
    $omit = match ($scenario) { 'omit' => 2, 'unstable' => 1, default => 0 };
    $hidden = 0;
    $onPayload = static function () use ($scenario, $project, $payload, $parent, $leaf, &$inspected) {
        check(!available('catalog', LOCK_SH) && !available('writers'), 'unprotected payload inspection');
        if ($scenario === 'swap' && !isset($inspected)) {
            check(rename($project, "$parent/old") && mkdir($project, 0700) && chmod($project, 0700), 'replace project');
            check(rename("$parent/old/$leaf", $payload), 'restore original payload');
        }
        $inspected = true;
    };
    $owner = pending();
    try {
        $result = $owner->observeCatalog(0);
        check($scenario === 'clean' && $owner->completed(), 'unexpected observation');
        check($result->inventory->records[0]->inode === $inode, 'wrong publication');
    } catch (RootFailure $failure) {
        check($scenario !== 'clean' && !$owner->completed(), $failure->getMessage());
        check($failure->reason === ($scenario === 'unstable' ? RootRefusal::Unstable : RootRefusal::Unsafe), $failure->getMessage());
    }
    check($hidden === $omit && ($omit || isset($inspected)), 'missed catalog hook');
    check(available('writers') && available('catalog') && !$owner->cleanupFailed(), 'failed release');
    clearstatcache(true);
    check(fileinode($payload) === $inode && file_get_contents($payload) === 'abc', 'payload changed');
} finally {
    unlink($payload);
    rmdir($project);
    if (is_dir("$parent/old")) {
        rmdir("$parent/old");
    }
}
PHP, $fault);
    }

    private function probe(string $body, string $scenario = '', string $event = ''): void
    {
        $script = <<<'PHP'
namespace Qualimetrix\Infrastructure\Cache\Snapshot\Catalog;

function lstat($path) {
    if (isset($GLOBALS['onPayload']) && $path === $GLOBALS['payload']) {
        $GLOBALS['onPayload']();
        $field = $GLOBALS['scenario'];
        if ($field === 'uid' || $field === 'dev') {
            $stat = \lstat($path);
            ++$stat[$field];
            return $stat;
        }
    }
    return \lstat($path);
}
function fopen(...$args) {
    throw new \RuntimeException('catalog opened a payload');
}
function file_get_contents(...$args) {
    throw new \RuntimeException('catalog read a payload');
}
function hash_file(...$args) {
    throw new \RuntimeException('catalog hashed a payload');
}

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Root;

function lstat($path) {
    if (isset($GLOBALS['onMarker']) && $path === $GLOBALS['directory'] . '/state') {
        $action = $GLOBALS['onMarker'];
        unset($GLOBALS['onMarker']);
        ++$GLOBALS['markerHits'];
        \Probe\check($action(), 'late mode change failed');
    }
    return \lstat($path);
}

function feof($handle) {
    if (isset($GLOBALS['denyLedgerEnd']) && \Probe\role($handle, ['ledger']) === 'ledger') {
        \Probe\check(\feof($handle) && ftell($handle) === fstat($handle)['size'], 'not at exact physical end');
        $GLOBALS['endHits'] = ($GLOBALS['endHits'] ?? 0) + 1;
        return false;
    }
    if (($GLOBALS['warnEnd'] ?? false) && \Probe\role($handle, ['ledger']) === 'ledger') {
        trigger_error('EOF fault', E_USER_WARNING);
    }
    return \feof($handle);
}
function fgets($handle, $limit) {
    \Probe\check(\Probe\role($handle, ['ledger']) === 'ledger', 'unexpected line source');
    if (ftell($handle) === 0 && isset($GLOBALS['onLedgerRead'])) {
        $GLOBALS['onLedgerRead']($handle);
    }
    $line = \fgets($handle, $limit);
    if (isset($GLOBALS['onLine'])) {
        return $GLOBALS['onLine']($handle, $line);
    }
    if (($GLOBALS['shortRead'] ?? null) === 'ledger' && is_string($line)) {
        $GLOBALS['shortHits'] = ($GLOBALS['shortHits'] ?? 0) + 1;
        return substr($line, 0, -1);
    }
    return $line;
}

function stream_get_contents($handle, $limit) {
    $role = \Probe\role($handle, ['state']);
    $bytes = \stream_get_contents($handle, $limit);
    if (isset($GLOBALS['shortRead']) && $role === $GLOBALS['shortRead']) {
        $GLOBALS['shortHits'] = ($GLOBALS['shortHits'] ?? 0) + 1;
        return substr($bytes, 0, -1);
    }
    return $bytes;
}

function fclose($handle) {
    $role = \Probe\role($handle, ['state', 'ledger']);
    $closed = \fclose($handle);
    if (isset($GLOBALS['afterDocumentClose']) && $role === $GLOBALS['closeRole']) {
        $GLOBALS['closeHits'] = ($GLOBALS['closeHits'] ?? 0) + 1;
        \Probe\check($closed && !\Probe\available('catalog', LOCK_SH), 'wrong document close phase');
        return $GLOBALS['afterDocumentClose']() !== false;
    }
    return $closed;
}

function opendir($path) {
    $handle = \opendir($path);
    if (isset($GLOBALS['catalogOpens'])) {
        $GLOBALS['catalogOpens'][$path] = ($GLOBALS['catalogOpens'][$path] ?? 0) + 1;
    }
    if ($handle && isset($GLOBALS['omit']) && $path === ($GLOBALS['project'] ?? null)) {
        $GLOBALS['projectScan'] = $handle;
    }
    if ($handle && $path === $GLOBALS['directory'] && isset($GLOBALS['swapAfter'])
        && ($GLOBALS['lastCut'] ?? null) === $GLOBALS['swapAfter']) {
        $GLOBALS['swapScan'] = $handle;
        unset($GLOBALS['swapAfter']);
    }
    if ($handle && $path === $GLOBALS['directory'] && isset($GLOBALS['hideStage'])
        && ($GLOBALS['lastCut'] ?? null) === $GLOBALS['hideStage']) {
        $GLOBALS['stageScan'] = $handle;
    }
    if ($handle && $path === $GLOBALS['parent'] && isset($GLOBALS['afterScan'])) {
        $GLOBALS['parentScan'] = $handle;
    }
    return $handle;
}

function readdir($handle) {
    $name = \readdir($handle);
    if (($GLOBALS['projectScan'] ?? null) === $handle && $name === $GLOBALS['leaf'] && $GLOBALS['hidden'] < $GLOBALS['omit']) {
        ++$GLOBALS['hidden'];
        return \readdir($handle);
    }
    if (($GLOBALS['stageScan'] ?? null) === $handle && $name === \Probe\STAGE) {
        ++$GLOBALS['hidden'];
        return '.qmx-0123456789ab';
    }
    return $name;
}

function closedir($handle) {
    if (($GLOBALS['swapScan'] ?? null) === $handle) {
        unset($GLOBALS['swapScan']);
        \closedir($handle);
        \Probe\substitute($GLOBALS['scenario']);
        $GLOBALS['listingSwaps'][] = $GLOBALS['lastCut'];
        return;
    }
    if (($GLOBALS['stageScan'] ?? null) === $handle) {
        unset($GLOBALS['stageScan']);
    }
    $parent = ($GLOBALS['parentScan'] ?? null) === $handle;
    \closedir($handle);
    if ($parent) {
        unset($GLOBALS['parentScan']);
        $pass = ++$GLOBALS['scanPass'];
        if (isset($GLOBALS['afterScan'][$pass])) {
            $GLOBALS['scanHits'][] = $pass;
            \Probe\check($GLOBALS['afterScan'][$pass](), 'parent scan mutation failed');
        }
    }
}

function mkdir(...$args) {
    if ($args[0] !== $GLOBALS['directory']) {
        return \mkdir(...$args);
    }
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
    $handle = \fopen($path, $mode);
    if (!$handle || dirname($path) !== $GLOBALS['directory']) {
        return $handle;
    }
    if (str_starts_with($mode, 'x')) {
        \Probe\check($path === \Probe\stagePath(), "unexpected stage: $path");
        $GLOBALS['writer'] = $handle;
        $GLOBALS['stageInode'] = fstat($handle)['ino'];
        $GLOBALS['stage'] = \Probe\nextControl();
        \Probe\cut('create:' . $GLOBALS['stage']);
    } elseif ($path === \Probe\stagePath()) {
        \Probe\check($mode === 're' && !isset($GLOBALS['reader']), 'unexpected stage reader');
        \Probe\check(fstat($handle)['ino'] === $GLOBALS['stageInode'], 'wrong reader inode');
        $GLOBALS['reader'] = $handle;
    }
    return $handle;
}
function fclose($handle) {
    global $stage, $writer, $reader, $lastCut;
    if (stream_get_meta_data($handle)['uri'] !== \Probe\stagePath()) {
        return \fclose($handle);
    }
    if ($handle === $writer) {
        \Probe\check($lastCut === "create:$stage" && is_resource($reader), 'wrong writer close phase');
        unset($GLOBALS['writer']);
        return \fclose($handle);
    }
    \Probe\check($handle === $reader && !is_resource($writer), 'unexpected reader close');
    unset($GLOBALS['reader']);
    $closed = \fclose($handle);
    if (($GLOBALS['failReader'] ?? null) === $stage) {
        \Probe\check($closed && $lastCut === "discard:$stage", 'reader closed before successful unlink');
        \Probe\checkPrefix($lastCut);
        $GLOBALS['readerHits'] = ($GLOBALS['readerHits'] ?? 0) + 1;
        return false;
    }
    return $closed;
}
function unlink($path) {
    if ($path !== \Probe\stagePath()) {
        return \unlink($path);
    }
    $stage = $GLOBALS['stage'];
    if ($GLOBALS['lastCut'] === "create:$stage") {
        // A pre-link refusal discards only the unpublished source.
        return \unlink($path);
    }
    \Probe\check($GLOBALS['lastCut'] === "link:$stage" && is_resource($GLOBALS['reader']), 'wrong discard phase');
    if (($GLOBALS['failDiscard'] ?? null) === $stage) {
        $GLOBALS['discardHits'] = ($GLOBALS['discardHits'] ?? 0) + 1;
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
    if (dirname($path) !== $GLOBALS['directory']) {
        return \link($source, $path);
    }
    \Probe\check($source === \Probe\stagePath() && $path === $GLOBALS['directory'] . '/' . $GLOBALS['stage'], 'wrong link');
    \Probe\check(!isset($GLOBALS['writer']) && is_resource($GLOBALS['reader']), 'link before seal');
    $ok = \link($source, $path);
    if ($ok) {
        \Probe\cut('link:' . basename($path));
    }
    return $ok;
}
function flock($handle, $operation, &$blocked = null) {
    global $onUnlock, $onLocked, $unsupported;
    $role = \Probe\role($handle, ['writers', 'catalog']);
    if ($role === null) {
        return \flock($handle, $operation, $blocked);
    }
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
    $role = \Probe\role($handle, ['writers', 'catalog']);
    $closed = \fclose($handle);
    if ($role !== null && isset($onClose)) {
        $onClose($role);
    }
    return $closed;
}

namespace Probe;

use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\PublicationLease;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootFailure;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootRefusal;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\SnapshotRoot;
use RuntimeException;

function check($ok, $message) {
    if (!$ok) {
        throw new RuntimeException($message);
    }
}
const STAGE = '.qmx-ffffffffffff';
const CONTROLS = ['writers', 'catalog', 'ledger', 'state'];

function role($handle, $names) {
    $uri = stream_get_meta_data($handle)['uri'] ?? '';
    foreach ($names as $name) {
        if ($uri === $GLOBALS['directory'] . '/' . $name) {
            return $name;
        }
    }
    return null;
}
function stagePath() {
    return $GLOBALS['directory'] . '/' . STAGE;
}
function nextControl() {
    $entries = inventory();
    foreach (CONTROLS as $name) {
        if (!isset($entries[$name])) {
            return $name;
        }
    }
    throw new RuntimeException('unexpected fifth stage');
}
function checkPrefix($event) {
    $entries = inventory();
    [$action, $name] = array_pad(explode(':', $event), 2, null);
    $controls = CONTROLS;
    $expected = ['.'];
    if ($event === 'mkdir') {
        $controls = [];
    } elseif (in_array($action, ['create', 'link', 'discard'], true)) {
        $index = array_search($name, CONTROLS, true);
        check($index !== false, "unknown control: $event");
        $controls = array_slice(CONTROLS, 0, $index + (int) ($action !== 'create'));
        if ($action !== 'discard') {
            $expected[] = STAGE;
        }
    }
    $expected = array_merge($expected, $controls);
    sort($expected);
    check(array_keys($entries) === $expected, "wrong prefix at $event: " . json_encode(array_keys($entries)));
    if ($action === 'create') {
        check($entries[STAGE][2] === 1 && $entries[STAGE][3] === '', 'stage not fresh');
    } elseif ($action === 'link') {
        check($entries[STAGE] === $entries[$name], 'link differs from stage');
    }
    foreach ($controls as $control) {
        $links = $action === 'link' && $control === $name ? 2 : 1;
        check($entries[$control][2] === $links && ($entries[$control][1] & 07777) === 0600, "wrong $control at $event");
        if ($control === 'writers' || $control === 'catalog') {
            check($entries[$control][3] === '', "nonempty $control");
        }
    }
    if (isset($entries['ledger'])) {
        $ledger = $entries['ledger'][3];
        $generation = explode('"', $ledger)[3] ?? '';
        check(preg_match('/\A[0-9a-f]{32}\z/', $generation) === 1, 'invalid generation');
        $body = '["qmx-ledger-v2","' . $generation . '",0,0,0,0,0,0]' . "\n";
        check($ledger === $body . '["end","' . hash('sha256', $body) . '"]' . "\n", 'wrong initial ledger');
        if (isset($entries['state'])) {
            $body = "qmx-history-v1+ledger2+slots8\nactive\n$generation\n";
            foreach (['.', 'writers', 'catalog'] as $binding) {
                $body .= $entries[$binding][0] . "\n";
            }
            check($entries['state'][3] === $body . hash('sha256', $body) . "\n", 'unbound state');
        }
    }
    return $entries;
}
function cut($event) {
    global $lastCut, $stageInode;
    $order = ['mkdir'];
    foreach (CONTROLS as $name) {
        array_push($order, "create:$name", "link:$name", "discard:$name");
    }
    array_push($order, 'unlock:catalog', 'unlock:writers', 'returned');
    $next = $lastCut === null ? 0 : array_search($lastCut, $order, true) + 1;
    check(($order[$next] ?? null) === $event, "unexpected $event after $lastCut");
    $lastCut = $event;
    $entries = checkPrefix($event);
    if (isset($GLOBALS['stage']) && !str_starts_with($event, 'unlock:') && $event !== 'returned') {
        $name = $GLOBALS['stage'];
        check(($entries[STAGE] ?? $entries[$name])[0] === $stageInode, "stage inode changed at $event");
        if ($name === 'ledger' || $name === 'state') {
            check(!available('writers', LOCK_SH) && !available('catalog', LOCK_SH), "unprotected $event");
        }
    }
    if (isset($GLOBALS['onCut'])) {
        $GLOBALS['onCut']($event);
    }
}
function substitute($name) {
    global $parent, $directory;
    $before = inventory();
    $path = "$directory/$name";
    check(copy($path, "$parent/new") && chmod("$parent/new", 0600), 'copy failed');
    check(rename("$parent/new", $path), 'substitution failed');
    $after = inventory();
    check($after[$name][0] !== $before[$name][0], 'inode unchanged');
    $before[$name][0] = $after[$name][0];
    check($before === $after, 'substitution changed more than inode');
}
function reopen($complete) {
    $before = inventory();
    foreach (['initialize', 'enterWriter', 'enterExclusive', 'enter'] as $method) {
        attempt($method, $complete ? null : RootRefusal::Incomplete);
        check(inventory() === $before, "changed interrupted inventory: $method");
    }
}
function pending() {
    return SnapshotRoot::pending(AbsolutePath::fromString($GLOBALS['parent']), AbsolutePath::fromString(getcwd()));
}
function attempt($method, $expected = null) {
    $root = $method === 'enter'
        ? PublicationLease::pending(AbsolutePath::fromString($GLOBALS['parent']), AbsolutePath::fromString(getcwd()))
        : pending();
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
        foreach ([
            'beforeMkdir', 'onCut', 'onLocked', 'onUnlock', 'onClose', 'silentUnlock', 'unsupported',
            'afterScan', 'parentScan', 'onMarker', 'afterDocumentClose', 'shortRead', 'onLedgerRead',
            'failDiscard', 'failReader', 'lastCut', 'stage', 'stageInode', 'writer', 'reader',
        ] as $key) {
            unset($GLOBALS[$key]);
        }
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
$scanPass = 0;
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
