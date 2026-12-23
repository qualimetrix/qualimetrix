<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Cache\Unit\Snapshot;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Bounds\LedgerFields;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Bounds\LedgerLimits;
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

#[CoversClass(ReservationProgress::class)]
#[CoversClass(LedgerHeader::class)]
final class ReservationProgressTest extends TestCase
{
    private const G = '0123456789abcdef0123456789abcdef';
    // Both keys represent zero under PHP's loose numeric comparison.
    private const A = '0e11111111111111111111111111111111111111111111111111111111111111';
    private const B = '0e22222222222222222222222222222222222222222222222222222222222222';
    private const C = 'cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc';

    #[Test]
    public function itPublishesFromZeroAndCanRetireAtEachEarlierCut(): void
    {
        $empty = new LedgerInventory(new LedgerHeader(self::G, 0, 0, 0), [], [], []);
        $claim = new PublicationClaim(self::A, 'pin', str_repeat('x', 128));
        $maximum = PayloadIdentity::MAX_BYTES;
        $pending = new Registration($claim, 1, $maximum, null);
        $projects = [new ProjectDirectory(self::A, -1)];
        $candidate = self::record($claim, 1, -2);
        $work = new PublicationWork('before', self::A, 1, [], []);
        $reserved = self::wire(ReservationProgress::reserve($empty, $claim, $maximum));
        self::assertEquals($reserved, ReservationProgress::tryReserve($empty, $claim, $maximum));
        $directory = self::wire(ReservationProgress::bindDirectory($reserved, 1, -1));
        $bound = self::wire(ReservationProgress::bindStage($directory, 1, -2));
        $before = self::wire(PublicationProgress::prepare($bound, 1, $candidate, $work));
        $done = self::wire(PublicationProgress::confirmPublication($before));

        self::assertSame(LedgerCodec::initial(self::G), implode('', iterator_to_array(LedgerCodec::encode($empty), false)));
        self::assertEquals(new LedgerInventory(new LedgerHeader(self::G, 1, 1, 0), [new ProjectDirectory(self::A, null)], [], [$pending]), $reserved);
        self::assertEquals(new LedgerInventory(new LedgerHeader(self::G, 2, 1, 0), $projects, [], [$pending]), $directory);
        self::assertEquals(new LedgerInventory(new LedgerHeader(self::G, 3, 1, 0), $projects, [], [new Registration($claim, 1, $maximum, -2)]), $bound);
        self::assertEquals(new LedgerInventory(new LedgerHeader(self::G, 4, 1, 1), $projects, [], [new Registration($claim, 1, $maximum, -2, $candidate)], $work), $before);
        self::assertEquals(new LedgerInventory(new LedgerHeader(self::G, 5, 1, 1), $projects, [$candidate], []), $done);
        self::refuses(static fn() => ReservationProgress::confirmAbort($done, 1));
        self::refuses(static fn() => PublicationProgress::prepare($directory, 1, $candidate, $work));
        foreach ([$reserved, $directory, $bound, $before] as $index => $image) {
            $aborted = self::wire(ReservationProgress::confirmAbort($image, 1));
            $header = new LedgerHeader(self::G, $index + 2, 1, $image === $before ? 1 : 0);
            self::assertEquals(new LedgerInventory($header, $index === 0 ? [] : $projects, [], []), $aborted);
            self::refuses(static fn() => ReservationProgress::confirmAbort($aborted, 1));
            $retry = self::wire(ReservationProgress::reserve($aborted, $claim, 1));
            self::assertSame('.qmx-000000000002', $retry->reservations[0]->leaf);
            self::assertSame($index === 0 ? null : -1, $retry->projects[0]->inode);
            self::assertSame($header->orders, $retry->header->orders);
        }
    }

    #[Test]
    public function itKeepsByteDistinctProjectsPinsChargesAndEmptyDirectories(): void
    {
        $pin = new PublicationClaim(self::B, 'pin', 'same');
        $held = new Registration(new PublicationClaim(self::B, 'pin', 'held'), 3, 8, 4);
        $projects = [new ProjectDirectory(self::B, 1), new ProjectDirectory(self::C, 2)];
        $records = [self::record($pin, 1, 3)];
        $input = new LedgerInventory(new LedgerHeader(self::G, 10, 5, 2), $projects, $records, [$held]);
        foreach ([$pin, $held->claim] as $conflict) {
            self::refuses(static fn() => ReservationProgress::reserve($input, $conflict, 1));
            self::refuses(static fn() => ReservationProgress::tryReserve($input, $conflict, 1));
        }
        $claim = new PublicationClaim(self::A, 'pin', 'same');
        $reserved = self::wire(ReservationProgress::reserve($input, $claim, 9));
        self::assertSame([self::A, self::B, self::C], array_column($reserved->projects, 'key'));
        $directory = self::wire(ReservationProgress::bindDirectory($reserved, 6, 5));
        $bound = self::wire(ReservationProgress::bindStage($directory, 6, 6));
        $all = [new ProjectDirectory(self::A, 5), ...$projects];
        $second = new Registration($claim, 6, 9, 6);
        self::assertEquals(new LedgerInventory(new LedgerHeader(self::G, 13, 6, 2), $all, $records, [$held, $second]), $bound);
        $explicit = new PublicationClaim(self::A, 'explicit', null);
        $third = ReservationProgress::bindStage(ReservationProgress::reserve($bound, $explicit, 9), 7, 7);
        $fourth = self::wire(ReservationProgress::reserve($third, $explicit, 9));
        $remaining = [$held, $second, new Registration($explicit, 8, 9, null)];
        self::assertEquals(
            new LedgerInventory(new LedgerHeader(self::G, 17, 8, 2), $all, $records, $remaining),
            self::wire(ReservationProgress::confirmAbort($fourth, 7)),
        );
        self::assertEquals(new LedgerInventory(new LedgerHeader(self::G, 10, 5, 2), $projects, $records, [$held]), $input);
    }

    #[Test]
    public function itBindsOrRetiresTheSecondProjectWithoutChangingTheFirstReservation(): void
    {
        $first = new ProjectDirectory(self::A, 10);
        $foreign = new Registration(new PublicationClaim(self::A, 'automatic', null), 1, 8, 11);
        $input = new LedgerInventory(new LedgerHeader(self::G, 3, 1, 0), [$first], [], [$foreign]);
        $claim = new PublicationClaim(self::B, 'automatic', null);
        $pending = self::wire(ReservationProgress::reserve($input, $claim, 8));
        self::assertSame([self::A, self::B], array_column($pending->projects, 'key'));

        $bound = self::wire(ReservationProgress::bindDirectory($pending, 2, 12));
        self::assertEquals([$first, new ProjectDirectory(self::B, 12)], $bound->projects);
        self::assertEquals([$foreign, new Registration($claim, 2, 8, null)], $bound->reservations);

        $retired = self::wire(ReservationProgress::confirmAbort($pending, 2));
        self::assertEquals([$first], $retired->projects);
        self::assertEquals([$foreign], $retired->reservations);
    }

    #[Test]
    public function itRequiresTheExactPendingTransactionAndAnUnusedNonzeroInode(): void
    {
        $claim = new PublicationClaim(self::B, 'automatic', null);
        $input = new LedgerInventory(
            new LedgerHeader(self::G, 5, 3, 1),
            [new ProjectDirectory(self::B, 1)],
            [self::record($claim, 1, -2)],
            [new Registration($claim, 2, 8, 3)],
        );
        $pending = ReservationProgress::reserve($input, new PublicationClaim(self::A, 'automatic', null), 1);
        $directory = ReservationProgress::bindDirectory($pending, 4, 4);
        $bound = ReservationProgress::bindStage($directory, 4, 5);
        foreach ([0, 1, -2, 3] as $inode) {
            self::refuses(static fn() => ReservationProgress::bindDirectory($pending, 4, $inode));
            self::refuses(static fn() => ReservationProgress::bindStage($directory, 4, $inode));
        }
        foreach ([0, 2, 3, 5] as $wrong) {
            self::refuses(static fn() => ReservationProgress::bindDirectory($pending, $wrong, 6));
            self::refuses(static fn() => ReservationProgress::bindStage($directory, $wrong, 6));
        }
        foreach ([0, 3, 5] as $unknown) {
            self::refuses(static fn() => ReservationProgress::confirmAbort($pending, $unknown));
        }
        self::refuses(static fn() => ReservationProgress::bindStage($pending, 4, 5));
        self::refuses(static fn() => ReservationProgress::bindStage($directory, 4, 4));
        foreach ([4, 6] as $inode) {
            self::refuses(static fn() => ReservationProgress::bindDirectory($directory, 4, $inode));
        }
        foreach ([5, 6] as $inode) {
            self::refuses(static fn() => ReservationProgress::bindStage($bound, 4, $inode));
        }
    }

    #[Test]
    #[TestWith([null])]
    #[TestWith([3])]
    public function itRestrictsNormalProgressButAllowsPreparationAndCleanupWithAnUnboundPeer(?int $peerInode): void
    {
        $claim = new PublicationClaim(self::A, 'automatic', null);
        $peer = new Registration(new PublicationClaim(self::B, 'explicit', null), 2, 8, null);
        $projects = [new ProjectDirectory(self::A, 1), new ProjectDirectory(self::B, $peerInode)];
        $header = new LedgerHeader(self::G, 7, 3, 0);
        $publisher = new Registration($claim, 1, 1, 2);
        $input = self::wire(new LedgerInventory($header, $projects, [], [$publisher, $peer]));
        self::refuses(static fn() => ReservationProgress::reserve($input, $claim, 1));
        self::refuses(static fn() => ReservationProgress::tryReserve($input, $claim, 1));
        $stage = new LedgerInventory($header, $projects, [], [new Registration($claim, 1, 1, null), $peer]);
        self::refuses(static fn() => ReservationProgress::bindStage($stage, 1, 2));
        $pending = new LedgerInventory($header, [new ProjectDirectory(self::A, null), $projects[1]], [], $stage->reservations);
        self::refuses(static fn() => ReservationProgress::bindDirectory($pending, 1, 1));

        $before = self::wire(PublicationProgress::prepare($input, 1, self::record($claim, 1, 2), new PublicationWork('before', self::A, 1, [], [])));
        foreach ([$input, $stage, $pending, $before] as $image) {
            $expected = $image === $before ? new LedgerHeader(self::G, 9, 3, 1) : new LedgerHeader(self::G, 8, 3, 0);
            self::assertEquals(
                new LedgerInventory($expected, $image === $pending ? [$projects[1]] : $projects, [], [$peer]),
                self::wire(ReservationProgress::confirmAbort($image, 1)),
            );
        }
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function itDiscardsOnlyTheExactUnappliedDecisionAndBlocksProgressDuringWork(bool $victims): void
    {
        $claim = new PublicationClaim(self::A, 'automatic', null);
        $projects = [new ProjectDirectory(self::A, 1), new ProjectDirectory(self::B, 2)];
        $records = [self::record(new PublicationClaim(self::B, 'automatic', null), 1, 3)];
        $publisher = new Registration($claim, 2, 8, 4);
        $decision = new PublicationWork('before', self::A, 2, $victims ? [[self::B, 1]] : [], $victims ? [self::B] : []);
        foreach ([
            new Registration($claim, 3, 8, 5),
            new Registration($claim, 3, 8, null),
            new Registration(new PublicationClaim(self::C, 'automatic', null), 3, 1, null),
        ] as $peer) {
            $directories = $peer->claim->project === self::C ? [...$projects, new ProjectDirectory(self::C, null)] : $projects;
            $input = new LedgerInventory(new LedgerHeader(self::G, 8, 3, 1), $directories, $records, [$publisher, $peer]);
            $before = self::wire(PublicationProgress::prepare($input, 2, self::record($claim, 2, 4), $decision));
            self::assertEquals(
                new LedgerInventory(new LedgerHeader(self::G, 10, 3, 2), $directories, $records, [$peer]),
                self::wire(ReservationProgress::confirmAbort($before, 2)),
            );
            $published = PublicationProgress::confirmPublication($before);
            $busy = [$before];
            if ($victims) {
                $busy[] = self::wire($published);
                $busy[] = self::wire(PublicationProgress::confirmFiles($published));
            }
            foreach ($busy as $image) {
                self::refuses(static fn() => ReservationProgress::reserve($image, $claim, 1));
                self::refuses(static fn() => ReservationProgress::tryReserve($image, $claim, 1));
                self::refuses(static fn() => ReservationProgress::bindDirectory($image, 3, 6));
                self::refuses(static fn() => ReservationProgress::bindStage($image, 3, 6));
                self::refuses(static fn() => ReservationProgress::confirmAbort($image, 3));
                if ($image !== $before) {
                    self::refuses(static fn() => ReservationProgress::confirmAbort($image, 2));
                }
            }
        }
    }

    #[Test]
    #[TestWith([false, 0])]
    #[TestWith([true, 0])]
    #[TestWith([false, 2])]
    #[TestWith([true, 2])]
    public function itBudgetsEachBindingAllAbortsAndOneFullPublication(bool $existing, int $foreign): void
    {
        $claim = new PublicationClaim(self::A, 'automatic', null);
        $projects = [new ProjectDirectory(self::B, 1), new ProjectDirectory(self::C, 4)];
        $peers = [];
        for ($i = 1; $i <= $foreign; ++$i) {
            $peers[] = new Registration(new PublicationClaim(self::B, 'automatic', null), $i, 1, -$i);
        }
        if ($existing) {
            $projects[] = new ProjectDirectory(self::A, 2);
        }
        $revision = \PHP_INT_MAX - $foreign - ($existing ? 6 : 7);
        $input = new LedgerInventory(new LedgerHeader(self::G, $revision, 5, 1), $projects, [], $peers);
        self::refuses(static fn() => ReservationProgress::reserve(self::oneLater($input), $claim, 1));
        self::assertNull(ReservationProgress::tryReserve(self::oneLater($input), $claim, 1));
        $image = self::wire(ReservationProgress::reserve($input, $claim, 1));
        self::assertEquals($image, ReservationProgress::tryReserve($input, $claim, 1));
        if (!$existing) {
            self::refuses(static fn() => ReservationProgress::bindDirectory(self::oneLater($image), 6, 2));
            $image = self::wire(ReservationProgress::bindDirectory($image, 6, 2));
        }
        self::refuses(static fn() => ReservationProgress::bindStage(self::oneLater($image), 6, 3));
        $bound = self::wire(ReservationProgress::bindStage($image, 6, 3));
        self::assertSame(\PHP_INT_MAX - $foreign - 4, $bound->header->revision);
        $work = new PublicationWork('before', self::A, 2, [], [self::C]);
        $before = PublicationProgress::prepare($bound, 6, self::record($claim, 2, 3), $work);
        $files = PublicationProgress::confirmPublication($before);
        $done = PublicationProgress::confirmDirectories(PublicationProgress::confirmFiles($files));
        foreach ($peers as $peer) {
            $done = ReservationProgress::confirmAbort($done, $peer->transaction);
        }
        self::assertSame(\PHP_INT_MAX, self::wire($done)->header->revision);
    }

    #[Test]
    public function itSpendsOnlyOneRemainingRevisionOnCleanup(): void
    {
        $claim = new PublicationClaim(self::A, 'automatic', null);
        $projects = [new ProjectDirectory(self::A, 1)];
        $peer = new Registration($claim, 2, 1, null);
        $input = self::wire(new LedgerInventory(
            new LedgerHeader(self::G, \PHP_INT_MAX - 1, 2, 0),
            $projects,
            [],
            [new Registration($claim, 1, 1, 2), $peer],
        ));
        $last = self::wire(ReservationProgress::confirmAbort($input, 1));
        self::assertEquals(new LedgerInventory(new LedgerHeader(self::G, \PHP_INT_MAX, 2, 0), $projects, [], [$peer]), $last);
        self::refuses(static fn() => ReservationProgress::confirmAbort($last, 2));
        self::refuses(static fn() => ReservationProgress::bindStage($last, 2, 3));
        $empty = new LedgerInventory($last->header, [], [], []);
        self::refuses(static fn() => ReservationProgress::reserve($empty, $claim, 1));
        self::assertNull(ReservationProgress::tryReserve($empty, $claim, 1));
        self::refuses(static fn() => ReservationProgress::tryReserve($last, $claim, 1));
        $earlier = new LedgerInventory(new LedgerHeader(self::G, \PHP_INT_MAX - 2, 2, 0), $projects, [], $input->reservations);
        $before = self::wire(PublicationProgress::prepare($earlier, 1, self::record($claim, 1, 2), new PublicationWork('before', self::A, 1, [], [])));
        self::assertEquals(
            new LedgerInventory(new LedgerHeader(self::G, \PHP_INT_MAX, 2, 1), $projects, [], [$peer]),
            self::wire(ReservationProgress::confirmAbort($before, 1)),
        );
    }

    #[Test]
    public function itCannotAllocateAnOrderAheadOfTheTransactionFloor(): void
    {
        $header = new LedgerHeader(self::G, 4, 2, 2);
        self::refuses($header->nextOrder(...));
        self::assertEquals(new LedgerHeader(self::G, 6, 3, 3), $header->nextTransaction()->nextOrder());
        $exhausted = new LedgerHeader(self::G, \PHP_INT_MAX, 2, 1);
        self::refuses($exhausted->nextOrder(...));
        self::refuses($exhausted->nextTransaction(...));
        self::refuses($exhausted->advance(...));
    }

    #[Test]
    public function itBoundsTheChargeAndNeverAllocatesTheBootstrapLeaf(): void
    {
        $claim = new PublicationClaim(self::A, 'automatic', null);
        $max = LedgerFields::MAX_TRANSACTION;
        $input = new LedgerInventory(new LedgerHeader(self::G, $max, $max - 1, 0), [], [], []);
        foreach ([-1, 0, PayloadIdentity::MAX_BYTES + 1] as $invalid) {
            self::refuses(static fn() => ReservationProgress::reserve($input, $claim, $invalid));
            self::refuses(static fn() => ReservationProgress::tryReserve($input, $claim, $invalid));
        }
        $last = self::wire(ReservationProgress::reserve($input, $claim, 1));
        self::assertEquals($last, ReservationProgress::tryReserve($input, $claim, 1));
        self::assertSame('.qmx-fffffffffffe', $last->reservations[0]->leaf);
        $bound = ReservationProgress::bindStage(ReservationProgress::bindDirectory($last, $max, 1), $max, 2);
        $retired = self::wire(ReservationProgress::confirmAbort($bound, $max));
        self::refuses(static fn() => ReservationProgress::reserve($retired, $claim, 1));
        self::assertNull(ReservationProgress::tryReserve($retired, $claim, 1));
        self::refuses(static fn() => ReservationProgress::tryReserve($retired, $claim, 0));
    }

    #[Test]
    public function itRequiresSpaceForExactlyTheNewRowsAndOneFutureRecord(): void
    {
        $claim = new PublicationClaim(self::A, 'automatic', null);
        $header = new LedgerHeader(self::G, 30_000, 15_000, 10_000);
        $projects = [new ProjectDirectory(self::A, 1)];
        for ($i = 2; $i <= LedgerLimits::PROJECTS; ++$i) {
            $projects[] = new ProjectDirectory(hash('sha256', (string) $i), $i);
        }
        $full = new LedgerInventory($header, $projects, [], []);
        $other = new PublicationClaim(self::B, 'automatic', null);
        self::refuses(static fn() => ReservationProgress::reserve($full, $other, 1));
        self::assertNull(ReservationProgress::tryReserve($full, $other, 1));
        self::assertNotNull(ReservationProgress::tryReserve($full, $claim, 1));
        self::assertCount(LedgerLimits::PROJECTS, ReservationProgress::reserve($full, $claim, 1)->projects);
        array_pop($projects);
        self::assertCount(LedgerLimits::PROJECTS, ReservationProgress::reserve(new LedgerInventory($header, $projects, [], []), $other, 1)->projects);

        $pending = [];
        for ($i = 1; $i < LedgerLimits::RESERVATIONS; ++$i) {
            $pending[] = new Registration($claim, $i, 1, -$i);
        }
        $input = new LedgerInventory($header, [$projects[0]], [], $pending);
        $last = self::wire(ReservationProgress::bindStage(ReservationProgress::reserve($input, $claim, 1), 15_001, -32));
        self::assertCount(LedgerLimits::RESERVATIONS, $last->reservations);
        self::refuses(static fn() => ReservationProgress::reserve($last, $claim, 1));
        self::assertNull(ReservationProgress::tryReserve($last, $claim, 1));

        $records = [];
        for ($order = 1; $order < LedgerLimits::RECORDS; ++$order) {
            $records[] = self::record($claim, $order, -$order);
        }
        $available = new LedgerInventory($header, [$projects[0]], $records, []);
        self::assertCount(1, ReservationProgress::reserve($available, $claim, 1)->reservations);
        $records[] = self::record($claim, LedgerLimits::RECORDS, -LedgerLimits::RECORDS);
        $full = new LedgerInventory($header, [$projects[0]], $records, []);
        self::refuses(static fn() => ReservationProgress::reserve($full, $claim, 1));
        self::assertNull(ReservationProgress::tryReserve($full, $claim, 1));
    }

    private static function record(PublicationClaim $claim, int $order, int $inode): Publication
    {
        return new Publication(
            $claim,
            new ObservationStamp(self::A, self::B, self::A, self::B, 1, 2, 1),
            new PayloadIdentity(1, self::A, hash('sha256', (string) $order)),
            $order,
            $inode,
            0,
        );
    }

    private static function oneLater(LedgerInventory $image): LedgerInventory
    {
        $header = $image->header;

        return new LedgerInventory(
            new LedgerHeader(self::G, $header->revision + 1, $header->transactions, $header->orders),
            $image->projects,
            $image->records,
            $image->reservations,
        );
    }

    private static function wire(LedgerInventory $image): LedgerInventory
    {
        $lines = iterator_to_array(LedgerCodec::encode($image), false);
        $decoded = LedgerCodec::decode($lines, self::G);
        self::assertEquals($image, $decoded);
        self::assertSame($lines, iterator_to_array(LedgerCodec::encode($decoded), false));

        return $decoded;
    }

    private static function refuses(callable $operation): void
    {
        try {
            $operation();
            self::fail('Accepted an illegal reservation transition.');
        } catch (InvalidLedger $failure) {
            self::assertSame('Invalid snapshot ledger.', $failure->getMessage());
            self::assertNull($failure->getPrevious());
        }
    }
}
