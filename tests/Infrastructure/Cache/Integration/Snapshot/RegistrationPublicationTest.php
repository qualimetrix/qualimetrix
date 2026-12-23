<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Cache\Integration\Snapshot;

use FilesystemIterator;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\Capacity\Budget;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\Capacity\Limits;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\History\HistoryCategory;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\History\HistoryEntry;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\ProjectUsage;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\Proposal;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\Refusal;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\Usage\Record;
use Qualimetrix\Analysis\Snapshot\Retention\Admission\Admission;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Bounds\LedgerFields;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\Descriptor\ObservationStamp;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\Descriptor\PayloadIdentity;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\LedgerHeader;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\LedgerInventory;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\Publication;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\PublicationClaim;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\LedgerCodec;
use Qualimetrix\Infrastructure\Cache\Snapshot\Publication\PublicationAdmission;
use Qualimetrix\Infrastructure\Cache\Snapshot\Registration\RegistrationSession;
use Qualimetrix\Infrastructure\Cache\Snapshot\Registration\ReservedProject;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootFailure;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootRefusal;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\SnapshotRoot;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

#[CoversClass(RegistrationSession::class)]
#[CoversClass(ReservedProject::class)]
#[CoversClass(PublicationAdmission::class)]
final class RegistrationPublicationTest extends TestCase
{
    private const MIB = 1 << 20;
    private const PROJECT = '0e00000000000000000000000000000000000000000000000000000000000001';

    private AbsolutePath $parent;
    private AbsolutePath $working;
    private string $root;
    private string $generation;
    private ObservationStamp $stamp;

    protected function setUp(): void
    {
        if (!\function_exists('posix_geteuid')) {
            self::markTestSkipped('Requires native effective uid.');
        }
        $this->parent = AbsolutePath::fromString(realpath(sys_get_temp_dir()) . '/qmx-publish-' . bin2hex(random_bytes(12)));
        mkdir($this->parent->value(), 0700);
        $this->working = AbsolutePath::fromString((string) getcwd());
        $this->root = $this->parent->value() . '/qmx-history-v1';
        $this->generation = $this->reader()->initialize(0)->generation;
        $this->stamp = new ObservationStamp(str_repeat('b', 64), str_repeat('c', 64), str_repeat('d', 64), str_repeat('e', 64), 17, 29, 3);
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

    private function reader(): SnapshotRoot
    {
        return SnapshotRoot::pending($this->parent, $this->working);
    }

    private static function limits(int $limit = self::MIB + 1, int $directories = 2): Limits
    {
        $budget = new Budget(2, 2 * $limit, 1, $limit);

        return new Limits($budget, $budget, $directories, $directories - 1, $limit);
    }

    private function session(string $bytes, ?Limits $limits = null, ?AbsolutePath $parent = null): RegistrationSession
    {
        $admission = new PublicationAdmission(new Admission(), $limits ?? self::limits());

        return RegistrationSession::forPublication($parent ?? $this->parent, $this->working, $admission, $bytes, $this->stamp);
    }

    #[Test]
    #[TestWith(['automatic', null, self::MIB, self::MIB + 1, self::MIB + 1])]
    #[TestWith(['explicit', null, 65_537, 65_537, 80_000])]
    #[TestWith(['pin', '0e12', 37, 100, 37])]
    #[TestWith(['pin', '0', 1, 1, 1])]
    public function itConfirmsOnlyTheOriginalInodeAtTheExactEffectiveLimit(string $category, ?string $pin, int $length, int $maximum, int $limit): void
    {
        // Retired transactions and orders must not be reused, even with no remaining files.
        $history = new LedgerInventory(new LedgerHeader($this->generation, 90, 20, 11), [], [], []);
        file_put_contents($this->root . '/ledger', implode('', iterator_to_array(LedgerCodec::encode($history), false)));
        $claim = new PublicationClaim(self::PROJECT, $category, $pin);
        $bytes = substr(str_repeat("\0\xff\nx", intdiv($length + 3, 4)), 0, $length);
        $session = $this->session($bytes, self::limits($limit));
        self::assertSame(21, $session->begin($claim, $maximum, 0));
        self::assertNull($session->candidate());
        self::assertSame('pending', $session->publicationState());
        $project = $this->root . '/' . self::PROJECT;
        $inode = fileinode($project . '/.qmx-000000000015');
        self::assertIsInt($inode);
        $start = time();
        $record = $session->publish(0);
        self::assertGreaterThanOrEqual($start, $record->epoch);
        self::assertLessThanOrEqual(time(), $record->epoch);
        self::assertSame('committed', $session->publicationState());
        self::assertSame($record, $session->candidate());
        $digest = hash('sha256', $bytes);
        $token = hash('sha256', implode("\n", [
            'qmx-publication-v1', $this->generation, self::PROJECT, $category, $pin ?? '', '12', (string) $record->epoch,
            $this->stamp->scope, $this->stamp->compatibility, $this->stamp->roster, $this->stamp->configuration,
            '17', '29', '3', (string) $length, $digest,
        ]));
        self::assertSame($token, $record->payload->snapshot);
        self::assertSame($pin, $record->claim->pin);
        self::assertEquals(new Publication($claim, $this->stamp, new PayloadIdentity($length, $digest, $token), 12, $inode, $record->epoch), $record);
        $this->assertTerminal($session);
        $inventory = $this->reader()->observeCatalog(0)->inventory;
        self::assertEquals(new LedgerHeader($this->generation, 95, 21, 12), $inventory->header);
        self::assertEquals([$record], $inventory->records);
        self::assertSame($pin, $inventory->records[0]->claim->pin);
        self::assertSame([], $inventory->reservations);
        self::assertNull($inventory->work);
        self::assertSame(['.', '..', self::PROJECT, 'catalog', 'ledger', 'state', 'writers'], scandir($this->root));
        self::assertSame(['.', '..', $token], scandir($project));
        $path = $project . '/' . $token;
        $stat = lstat($path);
        self::assertIsArray($stat);
        self::assertSame([$inode, 1, 0100600, posix_geteuid()], [$stat['ino'], $stat['nlink'], $stat['mode'], $stat['uid']]);
        self::assertSame($bytes, file_get_contents($path));
    }

    #[Test]
    #[TestWith([0, 10, 10])]
    #[TestWith([11, 10, 20])]
    #[TestWith([11, 20, 10])]
    #[TestWith([self::MIB + 1, self::MIB + 1, self::MIB + 1])]
    public function itRefusesInvalidLengthsBeforeReservation(int $length, int $maximum, int $limit): void
    {
        $session = $this->session(str_repeat('x', $length), self::limits($limit));
        $this->assertLimitBeforeReservation($session, new PublicationClaim(self::PROJECT, 'automatic', null), $maximum);
    }

    #[Test]
    #[TestWith([-1.0])]
    #[TestWith([\INF])]
    #[TestWith([\NAN])]
    public function itAllowsExplicitAbortAfterAnInvalidPublicationTimeout(float $timeout): void
    {
        $claim = new PublicationClaim(self::PROJECT, 'automatic', null);
        $session = $this->session('first');
        self::assertSame(1, $session->begin($claim, 10, 0));
        $before = $this->image();
        try {
            $session->publish($timeout);
            self::fail('Accepted invalid publication timeout');
        } catch (InvalidArgumentException) {
            self::assertSame($before, $this->image());
        }
        self::assertNull($session->candidate());
        self::assertSame('pending', $session->publicationState());
        $session->abort();
        $this->assertTerminal($session);
        $aborted = $this->reader()->observeCatalog(0)->inventory;
        self::assertEquals(new LedgerHeader($this->generation, 4, 1, 0), $aborted->header);
        self::assertSame([], $aborted->reservations);
        self::assertSame(['.', '..'], scandir($this->root . '/' . self::PROJECT));

        $next = $this->session('second');
        self::assertSame(2, $next->begin($claim, 10, 0));
        $record = $next->publish(0);
        $published = $this->reader()->observeCatalog(0)->inventory;
        self::assertEquals(new LedgerHeader($this->generation, 8, 2, 1), $published->header);
        self::assertEquals([$record], $published->records);
        self::assertSame('second', file_get_contents($this->root . '/' . self::PROJECT . '/' . $record->payload->snapshot));
    }

    #[Test]
    public function itRefusesAProtectedProjectBeforeCreatingItsDirectory(): void
    {
        $limits = self::limits(directories: 1);
        $proposal = new Proposal(self::PROJECT, new Record(new HistoryEntry(1, $this->stamp->scope, HistoryCategory::Explicit, 42), 4));
        self::assertSame(Refusal::ProtectedDirectories, (new Admission())->admit([], $proposal, $limits)->refusal);
        $this->assertLimitBeforeReservation($this->session('data', $limits), new PublicationClaim(self::PROJECT, 'explicit', null), 10);
    }

    #[Test]
    public function itPreservesBothEmptyProjectsWhenLowerLimitsRequireRemoval(): void
    {
        $peer = str_repeat('f', 64);
        foreach ([$peer, self::PROJECT] as $project) {
            $first = $this->session('x');
            $first->begin(new PublicationClaim($project, 'automatic', null), 1, 0);
            $first->abort();
        }
        $limits = self::limits(directories: 1);
        $proposal = new Proposal(self::PROJECT, new Record(new HistoryEntry(1, $this->stamp->scope, HistoryCategory::Automatic, 42), 4));
        $decision = (new Admission())->admit([new ProjectUsage(self::PROJECT), new ProjectUsage($peer)], $proposal, $limits);
        self::assertNull($decision->refusal);
        self::assertSame([$peer], $decision->directories);
        self::assertSame([], $decision->removals);
        $claim = new PublicationClaim(self::PROJECT, 'automatic', null);
        $this->assertLimitBeforeReservation($this->session('data', $limits), $claim, 10);
        $next = $this->session('data');
        self::assertSame(3, $next->begin($claim, 10, 0));
        self::assertSame(1, $next->publish(0)->order);
        $inventory = $this->reader()->observeCatalog(0)->inventory;
        self::assertEquals(new LedgerHeader($this->generation, 12, 3, 1), $inventory->header);
        self::assertSame(['.', '..'], scandir($this->root . '/' . $peer));
    }

    #[Test]
    public function itConsumesTheLastTransactionWhenEveryPriorTransactionHasAnOrder(): void
    {
        $last = LedgerFields::MAX_TRANSACTION;
        $history = new LedgerInventory(new LedgerHeader($this->generation, 5 * ($last - 1), $last - 1, $last - 1), [], [], []);
        file_put_contents($this->root . '/ledger', implode('', iterator_to_array(LedgerCodec::encode($history), false)));
        $claim = new PublicationClaim(self::PROJECT, 'automatic', null);
        $session = $this->session('x');
        self::assertSame($last, $session->begin($claim, 1, 0));
        $record = $session->publish(0);
        self::assertSame($last, $record->order);
        $inventory = $this->reader()->observeCatalog(0)->inventory;
        self::assertEquals(new LedgerHeader($this->generation, 5 * $last, $last, $last), $inventory->header);
        self::assertEquals([$record], $inventory->records);
        self::assertSame([], $inventory->reservations);
        self::assertNull($inventory->work);
        $this->assertLimitBeforeReservation($this->session('y'), $claim, 1);
    }

    private function assertLimitBeforeReservation(RegistrationSession $session, PublicationClaim $claim, int $maximum): void
    {
        $before = $this->image();
        $inventory = $this->reader()->observeCatalog(0)->inventory;
        try {
            $session->begin($claim, $maximum, 0);
            self::fail('Reserved despite a predictable refusal');
        } catch (RootFailure $failure) {
            self::assertSame(RootRefusal::Limit, $failure->reason);
        }
        self::assertSame($before, $this->image());
        self::assertNull($session->candidate());
        self::assertSame('pending', $session->publicationState());
        $this->assertTerminal($session);
        self::assertEquals($inventory, $this->reader()->observeCatalog(0)->inventory);
        self::assertSame($before, $this->image());
    }

    /** @return array<string, array{int, string|null}> */
    private function image(): array
    {
        clearstatcache(true);
        $entries = new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS);
        $image = [];
        foreach (new RecursiveIteratorIterator($entries, RecursiveIteratorIterator::SELF_FIRST) as $path => $entry) {
            $bytes = $entry->isDir() ? null : file_get_contents($path);
            self::assertNotFalse($bytes);
            $image[$path] = [$entry->getInode(), $bytes];
        }
        ksort($image);

        return $image;
    }

    #[Test]
    public function itCannotPublishThroughTheOriginalRegistrationEntryPoint(): void
    {
        $session = RegistrationSession::pending($this->parent, $this->working);
        $session->begin(new PublicationClaim(self::PROJECT, 'automatic', null), 10, 0);
        $this->assertPublishClosed($session);
        self::assertNull($session->candidate());
        self::assertSame('pending', $session->publicationState());
        $session->release();
        $inventory = $this->reader()->observeCatalog(0)->inventory;
        self::assertSame([], $inventory->records);
        self::assertNull($inventory->work);
        self::assertCount(1, $inventory->reservations);
        $row = $inventory->reservations[0];
        self::assertSame('bound', $row->phase);
        self::assertSame(10, $row->maximum);
        $directory = $this->root . '/' . self::PROJECT;
        self::assertSame(['.', '..', $row->leaf], scandir($directory));
        self::assertSame('', file_get_contents($directory . '/' . $row->leaf));
        $before = $this->image();
        try {
            $this->session('x')->begin($row->claim, 1, 0);
            self::fail('Registered over an abandoned reservation');
        } catch (RootFailure $failure) {
            self::assertSame(RootRefusal::Incomplete, $failure->reason);
        }
        self::assertSame($before, $this->image());
    }

    private function assertTerminal(RegistrationSession $session): void
    {
        $state = $session->publicationState();
        $candidate = $session->candidate();
        $this->assertPublishClosed($session);
        try {
            $session->abort();
            self::fail('Aborted after publication attempt');
        } catch (LogicException) {
            self::assertFalse($session->cleanupFailed());
        }
        try {
            $session->begin(new PublicationClaim(self::PROJECT, 'automatic', null), 1, 0);
            self::fail('Reused a terminal session');
        } catch (LogicException $failure) {
            self::assertNotInstanceOf(InvalidArgumentException::class, $failure);
        }
        $session->release();
        self::assertSame($state, $session->publicationState());
        self::assertSame($candidate, $session->candidate());
    }

    private function assertPublishClosed(RegistrationSession $session): void
    {
        try {
            $session->publish(0);
            self::fail('Published without authority');
        } catch (LogicException $failure) {
            self::assertNotInstanceOf(InvalidArgumentException::class, $failure);
        }
    }

    #[Test]
    public function itIncludesTheSeparatorAndFullTokenInThePreflight(): void
    {
        $path = '/' . str_repeat('a', \PHP_MAXPATHLEN - 67);
        ReservedProject::checkLength($path);
        try {
            ReservedProject::checkLength($path . 'a');
            self::fail('Accepted a candidate path of PHP_MAXPATHLEN bytes');
        } catch (RootFailure $failure) {
            self::assertSame(RootRefusal::Limit, $failure->reason);
        }
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function itRejectsAnOverlongCandidateBeforeReservingEvenWhenTheStageFits(bool $publication): void
    {
        $path = $this->parent->value();
        $remaining = \PHP_MAXPATHLEN - \strlen($path . '/qmx-history-v1/' . self::PROJECT) - 65;
        while ($remaining > 0) {
            $width = $remaining > 200 ? 100 : $remaining;
            $path .= '/' . str_repeat('p', $width - 1);
            mkdir($path, 0700);
            $remaining -= $width;
        }
        $parent = AbsolutePath::fromString($path);
        SnapshotRoot::pending($parent, $this->working)->initialize(0);
        $root = $path . '/qmx-history-v1';
        self::assertSame(\PHP_MAXPATHLEN, \strlen($root . '/' . self::PROJECT) + 65);
        $before = file_get_contents($root . '/ledger');
        $session = $publication ? $this->session('x', parent: $parent)
            : RegistrationSession::pending($parent, $this->working);
        try {
            $session->begin(new PublicationClaim(self::PROJECT, 'automatic', null), 1, 0);
            self::fail('Reserved without space for the committed name');
        } catch (RootFailure $failure) {
            self::assertSame(RootRefusal::Limit, $failure->reason);
        }
        self::assertSame($before, file_get_contents($root . '/ledger'));
        self::assertSame(['.', '..', 'catalog', 'ledger', 'state', 'writers'], scandir($root));
    }
}
