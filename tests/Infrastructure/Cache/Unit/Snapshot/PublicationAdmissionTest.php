<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Cache\Unit\Snapshot;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\AdmissionInterface;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\Capacity\Budget;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\Capacity\Limits;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\Decision;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\History\HistoryCategory;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\ProjectUsage;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\Proposal;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\Refusal;
use Qualimetrix\Analysis\Snapshot\Retention\Admission\Admission;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\InvalidLedger;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\Descriptor\ObservationStamp;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\Descriptor\PayloadIdentity;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\LedgerHeader;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\LedgerInventory;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\ProjectDirectory;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\Publication;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\PublicationClaim;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\Registration;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\ReservationProgress;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\LedgerCodec;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Maintenance\PublicationProgress;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Maintenance\PublicationWork;
use Qualimetrix\Infrastructure\Cache\Snapshot\Publication\PublicationAdmission;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootFailure;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootRefusal;

#[CoversClass(PublicationAdmission::class)]
final class PublicationAdmissionTest extends TestCase
{
    private const GENERATION = '0123456789abcdef0123456789abcdef';
    private const A = '0e00000000000000000000000000000000000000000000000000000000000001';
    private const B = '0e00000000000000000000000000000000000000000000000000000000000002';
    private const C = '0e00000000000000000000000000000000000000000000000000000000000003';
    private const D = '0e00000000000000000000000000000000000000000000000000000000000004';
    private const OWN = 10_002;

    #[Test]
    public function itProjectsSparseOrdersAndDistinctChargesForEveryDirectory(): void
    {
        $inventory = new LedgerInventory(
            new LedgerHeader(self::GENERATION, 30_000, self::OWN + 1, 12),
            [new ProjectDirectory(self::A, 1), new ProjectDirectory(self::B, 2), new ProjectDirectory(self::C, 3)],
            [self::record(7, self::B, bytes: 3, category: 'pin', scope: self::D, epoch: 51)],
            [
                new Registration(new PublicationClaim(self::B, 'automatic', null), self::OWN - 1, 9, -1),
                self::pending(category: 'explicit'),
                self::pending(self::A, self::OWN + 1, 'pin'),
            ],
        );
        $candidate = self::record(13, inode: -self::OWN, category: 'explicit', scope: self::C, epoch: 11);
        $policy = $this->createMock(AdmissionInterface::class);
        $policy->expects(self::once())->method('admit')->willReturnCallback(
            /** @param list<ProjectUsage> $projects */
            static function (array $projects, Proposal $proposal): Decision {
                self::assertSame([self::A, self::B, self::C], array_column($projects, 'key'));
                [$a, $b, $c] = $projects;
                self::assertSame([], [...$a->records, ...$c->records, ...$c->reservations]);
                self::assertSame([HistoryCategory::Pin], array_column($a->reservations, 'category'));
                self::assertSame([2], array_column($a->reservations, 'bytes'));
                self::assertSame([HistoryCategory::Automatic], array_column($b->reservations, 'category'));
                self::assertSame([9], array_column($b->reservations, 'bytes'));
                self::assertSame([3], array_column($b->records, 'bytes'));
                $entry = $b->records[0]->entry;
                self::assertSame([7, self::D, HistoryCategory::Pin, 51], [$entry->order, $entry->scope, $entry->category, $entry->publishedAt]);
                self::assertSame([self::A, 1], [$proposal->project, $proposal->record->bytes]);
                $entry = $proposal->record->entry;
                self::assertSame([13, self::C, HistoryCategory::Explicit, 11], [$entry->order, $entry->scope, $entry->category, $entry->publishedAt]);

                return Decision::refused(Refusal::RootPressure);
            },
        );
        self::assertSame(Refusal::RootPressure, self::bridge(policy: $policy)->prepare($inventory, self::OWN, $candidate));
    }

    #[Test]
    public function itTrimsAcrossBuildsBeforeChargingTheRemainingByteDeficit(): void
    {
        $records = [self::record(1, scope: self::B)];
        foreach (range(2, 6) as $order) {
            $records[] = self::record($order);
        }
        $inventory = self::inventory([self::A], $records, [self::pending()]);
        $candidate = self::record(7, inode: -self::OWN, bytes: 2);
        $budget = new Budget(6, 6, 0, 0);
        $bridge = new PublicationAdmission(new Admission(), new Limits($budget, $budget, 1, 0, 2));
        self::assertPrepared($bridge, $inventory, $candidate, [[self::A, 2], [self::A, 1]], []);

        self::assertSame(Refusal::Unreconciled, self::bridge(5, 5, 1)->prepare($inventory, self::OWN, $candidate));
    }

    #[Test]
    public function itUsesQueueHeadEpochsDespiteRollbackAndKeepsProtectedRecords(): void
    {
        $inventory = self::inventory([self::A, self::B, self::C], [
            self::record(1, self::B, epoch: 90),
            self::record(2, self::C, category: 'pin'),
            self::record(3, self::B, epoch: 1),
            self::record(4, self::C, category: 'explicit'),
            self::record(5, self::C, epoch: 40),
        ], [self::pending()]);
        self::assertPrepared(self::bridge(5, 5, 3), $inventory, self::record(6, inode: -self::OWN), [[self::C, 5]], []);
    }

    #[Test]
    public function itChargesBothPeersAtMaximumAndOnlyTheSealedLengthForTheMiddleWriter(): void
    {
        $inventory = self::inventory([self::A, self::B], [self::record(1)], [
            self::pending(self::A, self::OWN - 1, 'explicit'),
            self::pending(category: 'pin'),
            self::pending(self::A, self::OWN + 1),
        ]);
        $candidate = self::record(2, inode: -self::OWN, category: 'pin');
        $budget = new Budget(4, 5, 2, 3);
        $bridge = new PublicationAdmission(new Admission(), new Limits($budget, $budget, 2, 1, 2));
        self::assertPrepared($bridge, $inventory, $candidate, [[self::A, 1]], []);
        self::assertSame(Refusal::ProtectedProject, self::bridge(2, 4, 2)->prepare($inventory, self::OWN, $candidate));
    }

    #[Test]
    public function itReturnsOnlyTheRefusalWhenAHeldDirectoryBlocksReclamationAfterProjectEviction(): void
    {
        $inventory = self::inventory([self::A, self::B], [self::record(1)], [self::pending(), self::pending(self::B, self::OWN + 1)]);
        $original = self::lines($inventory);
        $result = self::bridge(1, 2, 1)->prepare($inventory, self::OWN, self::record(2, inode: -self::OWN));
        self::assertSame(Refusal::DirectoryPressure, $result);
        self::assertSame($original, self::lines($inventory));
    }

    #[Test]
    #[TestWith([false, false, 2])]
    #[TestWith([true, false, 3])]
    #[TestWith([false, true, 4])]
    #[TestWith([true, true, 4])]
    public function itBudgetsEveryPhaseAndOneAbortPerOtherWriter(bool $files, bool $directories, int $cost): void
    {
        $keys = $directories ? [self::A, self::B, self::C, self::D] : [self::A, self::B];
        $records = $files ? [self::record(1, self::B)] : [];
        if ($directories && $files) {
            $records[] = self::record(2, self::C);
        }
        $pending = [self::pending(self::B, self::OWN - 1), self::pending(), self::pending(self::B, self::OWN + 1)];
        $candidate = self::record(\count($records) + 1, inode: -self::OWN);
        $bridge = self::bridge(2, 3, 2);
        $revision = \PHP_INT_MAX - $cost - 2;
        $inventory = self::inventory($keys, $records, $pending, $revision);
        $victims = $files ? [[self::B, 1]] : [];
        if ($directories && $files) {
            array_unshift($victims, [self::C, 2]);
        }
        $emptyFirst = $files ? [self::D, self::C] : [self::C, self::D];
        $before = self::assertPrepared($bridge, $inventory, $candidate, $victims, $directories ? $emptyFirst : []);
        $done = PublicationProgress::confirmPublication($before);
        if ($files || $directories) {
            $done = PublicationProgress::confirmFiles($done);
        }
        if ($directories) {
            $done = PublicationProgress::confirmDirectories($done);
        }
        foreach ($done->reservations as $peer) {
            $done = ReservationProgress::confirmAbort($done, $peer->transaction);
        }
        self::assertSame(\PHP_INT_MAX, $done->header->revision);
        self::assertFailure(RootRefusal::Limit, $bridge, self::inventory($keys, $records, $pending, $revision + 1), $candidate);
    }

    #[Test]
    public function itRechecksCapacityAfterAPeerFinishes(): void
    {
        $peer = self::OWN - 1;
        $inventory = self::inventory([self::A, self::B], [self::record(1), self::record(2, self::B)], [
            self::pending(self::B, $peer), self::pending(),
        ], \PHP_INT_MAX - 5);
        $bridge = self::bridge(1, 3, 2);
        self::assertPrepared($bridge, $inventory, self::record(3, inode: -self::OWN), [[self::A, 1]], []);
        $before = $bridge->prepare($inventory, $peer, self::record(3, self::B, -$peer));
        self::assertInstanceOf(LedgerInventory::class, $before);
        $after = PublicationProgress::confirmFiles(PublicationProgress::confirmPublication($before));
        self::assertFailure(RootRefusal::Limit, $bridge, $after, self::record(4, inode: -self::OWN));
    }

    #[Test]
    public function itNeedsAFreeCommittedRowEvenWhenTheDecisionWouldRetireAFile(): void
    {
        $records = [];
        foreach (range(1, 9_999) as $order) {
            $records[] = self::record($order, scope: hash('sha256', (string) $order));
        }
        $bridge = self::bridge(10_000, 10_000, 1);
        $inventory = self::inventory([self::A], $records, [self::pending()]);
        $before = $bridge->prepare($inventory, self::OWN, self::record(10_000, inode: -self::OWN));
        self::assertInstanceOf(LedgerInventory::class, $before);
        self::assertCount(10_000, PublicationProgress::confirmPublication($before)->records);
        $records[] = self::record(10_000);
        self::assertFailure(RootRefusal::Limit, $bridge, self::inventory([self::A], $records, [self::pending()]), self::record(10_001, inode: -self::OWN));
    }

    #[Test]
    #[TestWith([true, true])]
    #[TestWith([false, true])]
    #[TestWith([false, false])]
    public function itBlocksUnboundStagesAndDirectories(bool $own, bool $boundDirectory): void
    {
        $pending = new Registration(new PublicationClaim($own ? self::A : self::B, 'automatic', null), $own ? self::OWN : self::OWN + 1, 2, null);
        $inventory = new LedgerInventory(
            new LedgerHeader(self::GENERATION, 30_000, self::OWN + 1, 0),
            [new ProjectDirectory(self::A, 1), new ProjectDirectory(self::B, $boundDirectory ? 2 : null)],
            [],
            $own ? [$pending] : [self::pending(), $pending],
        );
        self::assertFailure(RootRefusal::Incomplete, self::bridge(), $inventory, self::record(1, inode: -self::OWN));
    }

    #[Test]
    public function itBlocksAnAttemptAndEveryUnfinishedCleanupPhase(): void
    {
        $peer = self::OWN - 1;
        $inventory = self::inventory([self::A, self::B, self::C], [self::record(1, self::C)], [self::pending(self::B, $peer), self::pending()]);
        $work = new PublicationWork('before', self::B, 2, [[self::C, 1]], [self::C]);
        $before = PublicationProgress::prepare($inventory, $peer, self::record(2, self::B, -$peer), $work);
        $files = PublicationProgress::confirmPublication($before);
        foreach ([$before, $files, PublicationProgress::confirmFiles($files)] as $image) {
            self::assertFailure(RootRefusal::Incomplete, self::bridge(), $image, self::record(3, inode: -self::OWN));
        }
    }

    /** @return iterable<string, array{Publication, int}> */
    public static function mismatches(): iterable
    {
        $inode = -self::OWN;
        yield 'missing transaction' => [self::record(2, inode: $inode), self::OWN - 1];
        yield 'different numeric project' => [self::record(2, self::B, $inode), self::OWN];
        yield 'category' => [self::record(2, inode: $inode, category: 'explicit'), self::OWN];
        yield 'different numeric pin' => [self::record(2, inode: $inode, category: 'pin', pin: '0e2'), self::OWN];
        yield 'inode' => [self::record(2, inode: $inode - 1), self::OWN];
        yield 'over reservation' => [self::record(2, inode: $inode, bytes: 3), self::OWN];
        yield 'stale order' => [self::record(1, inode: $inode, snapshot: self::B), self::OWN];
        yield 'skipped order' => [self::record(3, inode: $inode), self::OWN];
        yield 'snapshot of retiring foreign record' => [self::record(2, inode: $inode, snapshot: self::A), self::OWN];
    }

    #[Test]
    #[DataProvider('mismatches')]
    public function itRequiresExactIdentityBeforeAdmission(Publication $candidate, int $transaction): void
    {
        $pending = self::pending(category: $candidate->claim->category === 'pin' ? 'pin' : 'automatic');
        $inventory = self::inventory([self::A, self::B], [self::record(1, self::B)], [$pending]);
        $policy = $this->createMock(AdmissionInterface::class);
        $policy->expects(self::never())->method('admit');
        $this->expectException(InvalidLedger::class);
        self::bridge(1, 1, 1, $policy)->prepare($inventory, $transaction, $candidate);
    }

    /** @return iterable<string, array{Decision}> */
    public static function unsafeDecisions(): iterable
    {
        yield 'pin' => [Decision::accepted([[self::B, 1]], [])];
        yield 'explicit' => [Decision::accepted([[self::B, 2]], [])];
        yield 'wrong project' => [Decision::accepted([[self::B, 3]], [])];
        yield 'duplicate file' => [Decision::accepted([[self::C, 3], [self::C, 3]], [])];
        yield 'candidate' => [Decision::accepted([[self::A, 4]], [])];
        yield 'publisher' => [Decision::accepted([], [self::A])];
        yield 'held' => [Decision::accepted([], [self::D])];
        yield 'nonempty' => [Decision::accepted([], [self::C])];
        yield 'duplicate directory' => [Decision::accepted([[self::C, 3]], [self::C, self::C])];
    }

    #[Test]
    #[DataProvider('unsafeDecisions')]
    public function itRejectsUnsafeDecisionsWithoutRepairingThem(Decision $decision): void
    {
        $inventory = self::inventory([self::A, self::B, self::C, self::D], [
            self::record(1, self::B, category: 'pin'),
            self::record(2, self::B, category: 'explicit'),
            self::record(3, self::C),
        ], [self::pending(), self::pending(self::D, self::OWN + 1)]);
        $policy = $this->createMock(AdmissionInterface::class);
        $policy->expects(self::once())->method('admit')->willReturn($decision);
        $bridge = self::bridge(policy: $policy);
        $this->expectException(InvalidLedger::class);
        $bridge->prepare($inventory, self::OWN, self::record(4, inode: -self::OWN));
    }

    private static function bridge(int $project = 5, int $root = 6, int $directories = 4, ?AdmissionInterface $policy = null): PublicationAdmission
    {
        $budget = static fn(int $n): Budget => new Budget($n, 2 * $n, $n - 1, 2 * ($n - 1));

        return new PublicationAdmission($policy ?? new Admission(), new Limits($budget($project), $budget($root), $directories, $directories - 1, 2));
    }

    private static function pending(string $key = self::A, int $transaction = self::OWN, string $category = 'automatic'): Registration
    {
        return new Registration(new PublicationClaim($key, $category, $category === 'pin' ? '0e1' : null), $transaction, 2, -$transaction);
    }

    private static function record(
        int $order,
        string $key = self::A,
        ?int $inode = null,
        int $bytes = 1,
        string $category = 'automatic',
        string $scope = self::A,
        int $epoch = 0,
        ?string $snapshot = null,
        string $pin = '0e1',
    ): Publication {
        $id = '0e' . str_pad((string) $order, 62, '0', \STR_PAD_LEFT);

        return new Publication(
            new PublicationClaim($key, $category, $category === 'pin' ? $pin : null),
            new ObservationStamp($scope, $id, self::C, self::D, 0, 1, 1),
            new PayloadIdentity($bytes, self::A, $snapshot ?? $id),
            $order,
            $inode ?? 100 + $order,
            $epoch,
        );
    }

    /**
     * @param list<string> $keys
     * @param list<Publication> $records
     * @param list<Registration> $pending
     */
    private static function inventory(array $keys, array $records, array $pending, int $revision = 30_000): LedgerInventory
    {
        $projects = [];
        foreach ($keys as $index => $key) {
            $projects[] = new ProjectDirectory($key, $index + 1);
        }

        return new LedgerInventory(new LedgerHeader(self::GENERATION, $revision, self::OWN + 1, \count($records)), $projects, $records, $pending);
    }

    /** @return list<string> */
    private static function lines(LedgerInventory $inventory): array
    {
        return iterator_to_array(LedgerCodec::encode($inventory), false);
    }

    /**
     * @param list<array{string, int}> $files
     * @param list<string> $directories
     */
    private static function assertPrepared(
        PublicationAdmission $bridge,
        LedgerInventory $inventory,
        Publication $candidate,
        array $files,
        array $directories,
    ): LedgerInventory {
        $original = self::lines($inventory);
        $expected = PublicationProgress::prepare($inventory, self::OWN, $candidate, new PublicationWork('before', self::A, $candidate->order, $files, $directories));
        $result = $bridge->prepare($inventory, self::OWN, $candidate);
        self::assertInstanceOf(LedgerInventory::class, $result);
        self::assertSame($original, self::lines($inventory));
        $lines = self::lines($result);
        self::assertSame(self::lines($expected), $lines);
        $decoded = LedgerCodec::decode($lines, self::GENERATION);
        self::assertNotNull($decoded->work);
        self::assertSame($files, $decoded->work->files);
        self::assertSame($directories, $decoded->work->directories);
        self::assertSame($lines, self::lines($decoded));

        return $decoded;
    }

    private static function assertFailure(RootRefusal $reason, PublicationAdmission $bridge, LedgerInventory $inventory, Publication $candidate): void
    {
        try {
            $bridge->prepare($inventory, self::OWN, $candidate);
            self::fail('Expected a physical refusal.');
        } catch (RootFailure $failure) {
            self::assertSame($reason, $failure->reason);
        }
    }
}
