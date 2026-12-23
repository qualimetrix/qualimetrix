<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Cache\Integration\Snapshot;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\Capacity\Budget;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\Capacity\Limits;
use Qualimetrix\Analysis\Snapshot\Retention\Admission\Admission;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\Descriptor\ObservationStamp;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\Descriptor\PayloadIdentity;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\LedgerHeader;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\LedgerInventory;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\Publication;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\PublicationClaim;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\ReservationProgress;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\LedgerCodec;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Maintenance\PublicationProgress;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Maintenance\PublicationWork;
use Qualimetrix\Infrastructure\Cache\Snapshot\Publication\LinkInspection;
use Qualimetrix\Infrastructure\Cache\Snapshot\Publication\PublicationAdmission;
use Qualimetrix\Infrastructure\Cache\Snapshot\Registration\RegistrationSession;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootFailure;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootRefusal;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\SnapshotRoot;
use Qualimetrix\Subprocess\ChildProcess;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

require_once \dirname(__DIR__, 5) . '/scripts/subprocess/ChildProcess.php';

#[CoversClass(RegistrationSession::class)]
final class PublicationInterruptionTest extends TestCase
{
    private const string SLOT = '.qmx-000000000000';
    private const string BYTES = 'opaque payload';

    private AbsolutePath $parent;
    private AbsolutePath $working;
    private string $generation;

    protected function setUp(): void
    {
        if (!\function_exists('pcntl_fork') || !\function_exists('pcntl_alarm') || !\function_exists('posix_kill') || !\function_exists('posix_geteuid')) {
            self::markTestSkipped('Requires POSIX processes.');
        }
        $this->parent = AbsolutePath::fromString(realpath(sys_get_temp_dir()) . '/qmx-publication-' . bin2hex(random_bytes(12)));
        mkdir($this->parent->value(), 0700);
        $this->working = AbsolutePath::fromString((string) getcwd());
        $this->generation = SnapshotRoot::pending($this->parent, $this->working)->initialize(0)->generation;
    }

    protected function tearDown(): void
    {
        if (isset($this->parent)) {
            $entries = new RecursiveDirectoryIterator($this->parent->value(), FilesystemIterator::SKIP_DOTS);
            foreach (new RecursiveIteratorIterator($entries, RecursiveIteratorIterator::CHILD_FIRST) as $path => $_) {
                if (is_dir($path) && !is_link($path)) {
                    rmdir($path);
                } else {
                    unlink($path);
                }
            }
            rmdir($this->parent->value());
        }
    }

    /** @return iterable<string, array{string, bool, bool}> */
    public static function cuts(): iterable
    {
        foreach (['partial', 'sealed', 'intent scratch', 'intent', 'before link', 'linked', 'before unlink', 'removed', 'confirmation scratch', 'confirmed'] as $event) {
            yield "SIGKILL: $event" => [$event, false, false];
            yield "OOM: $event" => [$event, true, false];
            yield "SIGKILL with history: $event" => [$event, false, true];
            yield "OOM with history: $event" => [$event, true, true];
        }
    }

    #[Test]
    #[DataProvider('cuts')]
    public function itPreservesTheExactPublicationAndOnlyAllowsProvenObservations(string $event, bool $oom, bool $history): void
    {
        $claim = new PublicationClaim(str_repeat('a', 64), 'automatic', null);
        $initial = $history ? $this->populate($claim->project) : new LedgerInventory(new LedgerHeader($this->generation, 0, 0, 0), [], [], []);
        $expected = $this->image();
        self::assertSame(self::bytes($initial), $expected['ledger'][1]);
        $priorRows = self::records($expected['ledger'][1]);
        self::assertCount($history ? 2 : 0, $priorRows);
        $transaction = $initial->header->transactions + 1;
        $order = $initial->header->orders + 1;
        $stage = $claim->project . \sprintf('/.qmx-%012x', $transaction);
        $facts = $this->interrupt($event, $oom, $claim->project, $stage);
        $reserved = ReservationProgress::reserve($initial, $claim, 100);
        if ($history) {
            self::assertSame($expected[$claim->project][0], $facts['directory']);
        } else {
            $reserved = ReservationProgress::bindDirectory($reserved, $transaction, $facts['directory']);
            $expected[$claim->project] = [$facts['directory'], null, null];
        }
        $bound = ReservationProgress::bindStage($reserved, $transaction, $facts['stage']);
        $expected['ledger'] = [$facts['bound'], self::bytes($bound), 1];
        $expected[$stage] = [$facts['stage'], $event === 'partial' ? self::BYTES[0] : self::BYTES, 1];
        $ordinary = $bound;
        $inspection = null;
        $linkedStage = \in_array($event, ['linked', 'before unlink'], true);

        if (!\in_array($event, ['partial', 'sealed'], true)) {
            $stamp = new ObservationStamp(str_repeat('b', 64), str_repeat('c', 64), str_repeat('d', 64), str_repeat('e', 64), 1, 2, 1);
            $payload = new PayloadIdentity(\strlen(self::BYTES), hash('sha256', self::BYTES), $facts['snapshot']);
            $candidate = new Publication($claim, $stamp, $payload, $order, $facts['stage'], $facts['epoch']);
            $intent = PublicationProgress::prepare($bound, $transaction, $candidate, new PublicationWork('before', $claim->project, $order, [], []));
            $ordinary = null;
            if ($event === 'intent scratch') {
                $expected[self::SLOT] = [$facts['intent'], self::bytes($intent), 1];
            } else {
                $expected['ledger'] = [$facts['intent'], self::bytes($intent), 1];
            }
            $committed = $claim->project . '/' . $payload->snapshot;
            if ($linkedStage) {
                $expected[$committed] = $expected[$stage] = [$facts['stage'], self::BYTES, 2];
                $inspection = $intent;
            } elseif (\in_array($event, ['removed', 'confirmation scratch', 'confirmed'], true)) {
                unset($expected[$stage]);
                $expected[$committed] = [$facts['stage'], self::BYTES, 1];
                if ($event === 'removed') {
                    $inspection = $intent;
                } else {
                    $confirmed = PublicationProgress::confirmPublication($intent);
                    $expected[$event === 'confirmed' ? 'ledger' : self::SLOT] = [$facts['confirmation'], self::bytes($confirmed), 1];
                    if ($event === 'confirmed') {
                        $ordinary = $confirmed;
                    }
                }
            }
        }
        ksort($expected);
        $after = $this->image();
        self::assertSame($expected, $after);
        foreach (['ledger', self::SLOT] as $name) {
            if (isset($after[$name])) {
                self::assertSame($priorRows, \array_slice(self::records($after[$name][1]), 0, \count($priorRows)));
            }
        }
        $this->observe($ordinary);
        self::assertSame($expected, $this->image());
        $this->inspect($inspection, $linkedStage, $transaction);
        self::assertSame($expected, $this->image());
        $this->reject(RegistrationSession::pending($this->parent, $this->working), $claim);
        self::assertSame($expected, $this->image());
        if ($event !== 'confirmed') {
            $this->reject($this->publisher(self::BYTES), $claim);
            self::assertSame($expected, $this->image());
        }
    }

    private function publisher(string $bytes): RegistrationSession
    {
        $budget = new Budget(8, 1024, 4, 512);
        $admission = new PublicationAdmission(new Admission(), new Limits($budget, $budget, 4, 2, 100));
        $stamp = new ObservationStamp(str_repeat('b', 64), str_repeat('c', 64), str_repeat('d', 64), str_repeat('e', 64), 1, 2, 1);

        return RegistrationSession::forPublication($this->parent, $this->working, $admission, $bytes, $stamp);
    }

    private function populate(string $project): LedgerInventory
    {
        $records = [];
        $claims = [new PublicationClaim($project, 'explicit', null), new PublicationClaim(str_repeat('f', 64), 'pin', 'stable')];
        foreach ($claims as $index => $claim) {
            $bytes = "prior payload $index";
            $session = $this->publisher($bytes);
            self::assertSame($index + 1, $session->begin($claim, 100, 0));
            $record = $session->publish(0);
            self::assertEquals($claim, $record->claim);
            self::assertSame($index + 1, $record->order);
            self::assertSame([$record->inode, $bytes, 1], $this->image()[$claim->project . '/' . $record->payload->snapshot]);
            $records[] = $record;
        }
        $initial = SnapshotRoot::pending($this->parent, $this->working)->observeCatalog(0)->inventory;
        self::assertEquals(new LedgerHeader($this->generation, 10, 2, 2), $initial->header);
        self::assertEquals($records, $initial->records);

        return $initial;
    }

    /** @return list<string> */
    private static function records(?string $bytes): array
    {
        self::assertIsString($bytes);

        return array_values(array_filter(explode("\n", $bytes), static fn(string $line): bool => str_starts_with($line, '["C",')));
    }

    private function reject(RegistrationSession $next, PublicationClaim $claim): void
    {
        try {
            $next->begin($claim, 100, 0);
            self::fail('A fresh registration bypassed interrupted publication.');
        } catch (RootFailure $failure) {
            self::assertNotSame(RootRefusal::Busy, $failure->reason);
        } finally {
            $next->release();
        }
    }

    private function observe(?LedgerInventory $expected): void
    {
        try {
            $result = SnapshotRoot::pending($this->parent, $this->working)->observeCatalog(0);
            self::assertEquals($expected, $result->inventory);
        } catch (RootFailure $failure) {
            self::assertNull($expected, $failure->reason->name);
            self::assertNotSame(RootRefusal::Busy, $failure->reason);
        }
    }

    private function inspect(?LedgerInventory $expected, bool $linkedStage, int $transaction): void
    {
        try {
            $result = LinkInspection::pending($this->parent, $this->working)->inspect($this->generation, $transaction, \strlen(self::BYTES), 0);
            self::assertEquals($expected, $result->inventory);
            self::assertSame($linkedStage, $result->linkedStage);
        } catch (RootFailure $failure) {
            self::assertNull($expected, $failure->reason->name);
            self::assertNotSame(RootRefusal::Busy, $failure->reason);
        }
    }

    private static function bytes(LedgerInventory $inventory): string
    {
        return implode('', iterator_to_array(LedgerCodec::encode($inventory), false));
    }

    /** @return array<string, array{int, string|null, int|null}> */
    private function image(): array
    {
        clearstatcache(true);
        $root = $this->parent->value() . '/qmx-history-v1';
        $entries = new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS);
        $rootStat = lstat($root);
        self::assertIsArray($rootStat);
        self::assertSame(040700, $rootStat['mode']);
        self::assertSame(posix_geteuid(), $rootStat['uid']);
        $image = ['.' => [$rootStat['ino'], null, null]];
        foreach (new RecursiveIteratorIterator($entries, RecursiveIteratorIterator::SELF_FIRST) as $path => $_) {
            $stat = lstat($path);
            self::assertIsArray($stat);
            $directory = is_dir($path);
            self::assertSame($directory ? 040700 : 0100600, $stat['mode']);
            self::assertSame(posix_geteuid(), $stat['uid']);
            self::assertSame($rootStat['dev'], $stat['dev']);
            $bytes = null;
            if (!$directory) {
                $bytes = file_get_contents($path);
                self::assertIsString($bytes);
                self::assertSame(\strlen($bytes), $stat['size']);
            }
            $image[substr($path, \strlen($root) + 1)] = [$stat['ino'], $bytes, $directory ? null : $stat['nlink']];
        }
        ksort($image);

        return $image;
    }

    /** @return array<string, mixed> */
    private function interrupt(string $event, bool $oom, string $project, string $relativeStage): array
    {
        $script = <<<'PHP'
namespace Qualimetrix\Core\FileTarget {
    function fopen($path, $mode) {
        $handle = \fopen($path, $mode);
        if ($handle && str_starts_with($mode, 'x')) {
            if ($path === $GLOBALS['stage']) {
                $GLOBALS['writer'] = $handle;
                $GLOBALS['facts']['stage'] = fstat($handle)['ino'];
            } elseif ($path === $GLOBALS['slot'] && isset($GLOBALS['phase'])) {
                $GLOBALS['facts'][$GLOBALS['phase']] = fstat($handle)['ino'];
            }
        }
        return $handle;
    }
    function fclose($handle) {
        $writer = $handle === ($GLOBALS['writer'] ?? null);
        $closed = \fclose($handle);
        if ($writer && $closed) {
            \cut('sealed');
        }
        return $closed;
    }
    function unlink($path) {
        if ($path === $GLOBALS['stage']) {
            \cut('before unlink');
        }
        $removed = \unlink($path);
        if ($removed && $path === $GLOBALS['stage']) {
            \cut('removed');
        }
        return $removed;
    }
}
namespace Qualimetrix\Core\FileTarget\Publication {
    function fwrite($handle, $bytes) {
        if ($handle === ($GLOBALS['writer'] ?? null) && $GLOBALS['event'] === 'partial') {
            if (\fwrite($handle, $bytes, 1) === 1) {
                \cut('partial');
            }
            exit(30);
        }
        return \fwrite($handle, $bytes);
    }
    function rename($source, $destination) {
        if ($source !== $GLOBALS['slot'] || $destination !== $GLOBALS['root'] . '/ledger') {
            exit(31);
        }
        if (!isset($GLOBALS['phase'])) {
            return \rename($source, $destination);
        }
        \cut($GLOBALS['phase'] . ' scratch');
        $renamed = \rename($source, $destination);
        if ($renamed) {
            \cut($GLOBALS['phase'] === 'intent' ? 'intent' : 'confirmed');
            $GLOBALS['phase'] = 'confirmation';
        }
        return $renamed;
    }
    function link($source, $destination) {
        if ($source !== $GLOBALS['stage']) {
            exit(32);
        }
        \cut('before link');
        $linked = \link($source, $destination);
        if ($linked) {
            \cut('linked');
        }
        return $linked;
    }
}
namespace {
    use Qualimetrix\Analysis\Snapshot\Contract\Retention\Capacity\Budget;
    use Qualimetrix\Analysis\Snapshot\Contract\Retention\Capacity\Limits;
    use Qualimetrix\Analysis\Snapshot\Retention\Admission\Admission;
    use Qualimetrix\Core\Path\AbsolutePath;
    use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\Descriptor\ObservationStamp;
    use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\PublicationClaim;
    use Qualimetrix\Infrastructure\Cache\Snapshot\Publication\PublicationAdmission;
    use Qualimetrix\Infrastructure\Cache\Snapshot\Registration\RegistrationSession;

    function cut($event) {
        if ($GLOBALS['event'] !== $event) {
            return;
        }
        $candidate = $GLOBALS['session']->candidate();
        $facts = $GLOBALS['facts'];
        $facts['snapshot'] = $candidate?->payload->snapshot;
        $facts['epoch'] = $candidate?->epoch;
        fwrite(STDOUT, json_encode($facts, JSON_THROW_ON_ERROR));
        if ($GLOBALS['oom']) {
            $tooLarge = str_repeat('x', 64 * 1024 * 1024);
            exit(33);
        }
        posix_kill(posix_getpid(), SIGKILL);
        exit(34);
    }
    [, $autoload, $parent, $project, $event, $oom, $bytes, $relativeStage] = $argv;
    require $autoload;
    $root = "$parent/qmx-history-v1";
    $slot = "$root/.qmx-000000000000";
    $stage = "$root/$relativeStage";
    $facts = [];
    pcntl_alarm(10);
    if (!$oom) {
        $pid = pcntl_fork();
        if ($pid < 0) {
            exit(35);
        }
        if ($pid > 0) {
            exit(pcntl_waitpid($pid, $status) === $pid && pcntl_wifsignaled($status) && pcntl_wtermsig($status) === SIGKILL ? 0 : 36);
        }
        pcntl_alarm(5);
    }
    $budget = new Budget(8, 1024, 4, 512);
    $admission = new PublicationAdmission(new Admission(), new Limits($budget, $budget, 4, 2, 100));
    $stamp = new ObservationStamp(str_repeat('b', 64), str_repeat('c', 64), str_repeat('d', 64), str_repeat('e', 64), 1, 2, 1);
    $session = RegistrationSession::forPublication(AbsolutePath::fromString($parent), AbsolutePath::fromString(getcwd()), $admission, $bytes, $stamp);
    $session->begin(new PublicationClaim($project, 'automatic', null), 100, 0);
    clearstatcache(true);
    $facts['directory'] = fileinode("$root/$project");
    $facts['bound'] = fileinode("$root/ledger");
    $phase = 'intent';
    $session->publish(0);
    exit(37);
}
PHP;
        $run = ChildProcess::run([
            \PHP_BINARY, '-d', 'memory_limit=64M', '-d', 'display_errors=stderr', '-r', $script,
            \dirname(__DIR__, 5) . '/vendor/autoload.php', $this->parent->value(), $project, $event, (string) (int) $oom, self::BYTES, $relativeStage,
        ]);
        if ($oom) {
            self::assertNotSame(0, $run['exitCode']);
            self::assertStringContainsString('Allowed memory size', $run['stderr']);
        } else {
            self::assertSame(0, $run['exitCode'], $run['stderr']);
        }
        $facts = json_decode($run['stdout'], true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($facts);

        return $facts;
    }
}
