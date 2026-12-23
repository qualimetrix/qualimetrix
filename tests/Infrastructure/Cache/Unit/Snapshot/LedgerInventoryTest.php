<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Cache\Unit\Snapshot;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Bounds\LedgerFields;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\InvalidLedger;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\Descriptor\ObservationStamp;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\Descriptor\PayloadIdentity;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\InventoryCheck;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\LedgerHeader;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\LedgerInventory;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\ProjectDirectory;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\Publication;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\PublicationClaim;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\Registration;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\LedgerCodec;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Maintenance\PublicationWork;

#[CoversClass(LedgerInventory::class)]
#[CoversClass(InventoryCheck::class)]
#[CoversClass(LedgerHeader::class)]
#[CoversClass(LedgerFields::class)]
#[CoversClass(ProjectDirectory::class)]
#[CoversClass(Publication::class)]
#[CoversClass(PublicationClaim::class)]
#[CoversClass(PayloadIdentity::class)]
#[CoversClass(ObservationStamp::class)]
#[CoversClass(Registration::class)]
final class LedgerInventoryTest extends TestCase
{
    private const G = '0123456789abcdef0123456789abcdef';
    private const A = '1111111111111111111111111111111111111111111111111111111111111111';
    private const B = '1111111111111111111111111111111111111111111111111111111111111112';

    private static function record(int $order, string $key = self::A): Publication
    {
        return new Publication(
            new PublicationClaim($key, 'pin', '42'),
            new ObservationStamp(self::A, self::B, self::A, self::B, 1, 2, 1),
            new PayloadIdentity(5, self::A, hash('sha256', (string) $order)),
            $order,
            -$order,
            0,
        );
    }

    #[Test]
    public function itSortsDetachedListsAndAllowsSparseOrdersAndIdenticalPayloads(): void
    {
        $a = new ProjectDirectory(self::A, 1);
        $b = new ProjectDirectory(self::B, 2);
        $first = self::record(2);
        $last = self::record(9, self::B);
        $claim = new PublicationClaim(self::A, 'automatic', null);
        $early = new Registration($claim, 1, 42, null);
        $late = new Registration($claim, 12, 42, 3);
        $inventory = new LedgerInventory(new LedgerHeader(self::G, 22, 12, 10), [$b, &$a], [$last, &$first], [$late, &$early]);
        $a = $b;
        $first = $last;
        $early = $late;
        self::assertSame(self::A, $inventory->projects[0]->key);
        self::assertSame([2, 9], array_column($inventory->records, 'order'));
        self::assertSame([1, 12], array_column($inventory->reservations, 'transaction'));
        self::assertSame('.qmx-000000000001', $inventory->reservations[0]->leaf);
        self::assertEquals($inventory, LedgerCodec::decode(LedgerCodec::encode($inventory), self::G));
    }

    #[Test]
    public function itAllowsRetiredOrdersToExplainEmptyDirectoriesAndCountsAnIntentOnce(): void
    {
        $a = new ProjectDirectory(self::A, 1);
        $b = new ProjectDirectory(self::B, 2);
        $intent = self::record(1);
        $pending = new Registration($intent->claim, 1, 5, -1, $intent);
        foreach ([
            new LedgerInventory(new LedgerHeader(self::G, 4, 2, 2), [], [], []),
            new LedgerInventory(new LedgerHeader(self::G, 4, 2, 2), [$a, $b], [self::record(1)], []),
            new LedgerInventory(new LedgerHeader(self::G, 2, 1, 1), [$a], [], [$pending], new PublicationWork('before', self::A, 1, [], [])),
            new LedgerInventory(new LedgerHeader(self::G, 1, 1, 0), [new ProjectDirectory(self::A, null)], [], [
                new Registration($intent->claim, 1, 5, null),
            ]),
        ] as $inventory) {
            self::assertEquals($inventory, LedgerCodec::decode(LedgerCodec::encode($inventory), self::G));
        }
    }

    #[Test]
    public function itRejectsMultipleUnboundReservationsForOnePendingDirectory(): void
    {
        $claim = new PublicationClaim(self::A, 'automatic', null);
        $this->expectException(InvalidLedger::class);
        new LedgerInventory(new LedgerHeader(self::G, 4, 2, 0), [new ProjectDirectory(self::A, null)], [], [
            new Registration($claim, 1, 5, null),
            new Registration($claim, 2, 5, null),
        ]);
    }

    #[Test]
    public function itRejectsAChangeOfUnpinnedCategoryInAnIntent(): void
    {
        $record = self::record(1);
        $intent = new Publication(new PublicationClaim(self::A, 'automatic', null), $record->observation, $record->payload, 1, -1, 0);
        $this->expectException(InvalidLedger::class);
        new Registration(new PublicationClaim(self::A, 'explicit', null), 1, 5, -1, $intent);
    }

    #[Test]
    public function itRejectsTwoDistinctPendingPublications(): void
    {
        $first = self::record(2);
        $second = new Publication(
            new PublicationClaim(self::B, 'automatic', null),
            $first->observation,
            new PayloadIdentity(5, self::A, self::B),
            2,
            -3,
            0,
        );
        $this->expectException(InvalidLedger::class);
        new LedgerInventory(new LedgerHeader(self::G, 8, 4, 2), [new ProjectDirectory(self::A, 1), new ProjectDirectory(self::B, 2)], [], [
            new Registration($first->claim, 1, 5, -2, $first),
            new Registration($second->claim, 2, 5, -3, $second),
        ], new PublicationWork('before', self::A, 2, [], []));
    }

    #[Test]
    #[TestWith(['projects'])]
    #[TestWith(['records'])]
    #[TestWith(['reservations'])]
    public function itBoundsDirectListsIndependentlyOfWireCounts(string $kind): void
    {
        $projects = [new ProjectDirectory(self::A, -1)];
        $records = $reservations = [];
        $claim = new PublicationClaim(self::A, 'automatic', null);
        $stamp = self::record(1)->observation;
        $limit = match ($kind) {
            'projects' => 1024,
            'records' => 10000,
            'reservations' => 32,
            default => self::fail('Unknown list.'),
        };
        $header = new LedgerHeader(self::G, 40_000, 20_000, 10_001);
        for ($i = 1; $i <= $limit + 1; ++$i) {
            if ($kind === 'projects') {
                $projects[$i - 1] = new ProjectDirectory(hash('sha256', (string) $i), $i);
            } elseif ($kind === 'records') {
                $records[] = new Publication($claim, $stamp, new PayloadIdentity(1, self::A, hash('sha256', (string) $i)), $i, $i, 0);
            } else {
                $reservations[] = new Registration($claim, $i, 5, $i);
            }
            if ($i === $limit) {
                $valid = new LedgerInventory($header, $projects, $records, $reservations);
                self::assertCount($limit, match ($kind) {
                    'projects' => $valid->projects,
                    'records' => $valid->records,
                    'reservations' => $valid->reservations,
                });
                unset($valid);
            }
        }
        $this->expectException(InvalidLedger::class);
        new LedgerInventory($header, $projects, $records, $reservations);
    }

    #[Test]
    public function itAcceptsMaximaWithoutReusingTheBootstrapAddress(): void
    {
        $limit = 0xfffffffffffe;
        $header = new LedgerHeader(self::G, \PHP_INT_MAX - 1, $limit, $limit);
        $claim = new PublicationClaim(self::A, 'pin', str_repeat('/', 128));
        $intent = new Publication(
            $claim,
            new ObservationStamp(self::B, self::A, self::B, self::A, 0, \PHP_INT_MAX, \PHP_INT_MAX),
            new PayloadIdentity(1 << 40, self::B, self::A),
            $limit,
            \PHP_INT_MIN,
            \PHP_INT_MAX,
        );
        $pending = new Registration($claim, $limit, 1 << 40, \PHP_INT_MIN, $intent);
        self::assertSame('.qmx-fffffffffffe', $pending->leaf);
        $inventory = new LedgerInventory($header, [new ProjectDirectory(self::A, 1)], [], [$pending], new PublicationWork('before', self::A, $limit, [], []));
        self::assertEquals($inventory, LedgerCodec::decode(LedgerCodec::encode($inventory), self::G));
        $quiet = new LedgerInventory(new LedgerHeader(self::G, \PHP_INT_MAX, $limit, $limit), [], [], []);
        self::assertEquals($quiet, LedgerCodec::decode(LedgerCodec::encode($quiet), self::G));
    }

    /** @return iterable<string, array{int, int, int, int, int, int}> */
    public static function impossibleCounts(): iterable
    {
        yield 'survivor exceeds floor' => [10, 3, 1, 1, 2, 0];
        yield 'missing order assignment' => [10, 1, 0, 1, 1, 0];
        yield 'one transaction used twice' => [10, 1, 1, 1, 1, 1];
        yield 'two empty projects' => [10, 1, 0, 2, 0, 0];
        yield 'no spare transaction for bound R' => [10, 2, 2, 1, 0, 1];
        yield 'missing revision' => [3, 2, 2, 1, 1, 0];
        yield 'more orders than registrations' => [10, 1, 2, 1, 1, 0];
        yield 'transaction exhausted' => [\PHP_INT_MAX, 0xffffffffffff, 1, 1, 1, 0];
    }

    #[Test]
    #[DataProvider('impossibleCounts')]
    public function itRequiresConsistentHighWaterMarksOnBothPaths(int $revision, int $transactions, int $orders, int $projects, int $order, int $reserved): void
    {
        $directories = [new ProjectDirectory(self::A, 1)];
        if ($projects === 2) {
            $directories[] = new ProjectDirectory(self::B, 2);
        }
        $records = $order === 0 ? [] : [self::record($order)];
        $pending = $reserved === 0 ? [] : [new Registration(new PublicationClaim(self::A, 'explicit', null), 1, 10, 3)];
        $valid = new LedgerInventory(new LedgerHeader(self::G, 20, 10, 5), $directories, $records, $pending);
        $lines = iterator_to_array(LedgerCodec::encode($valid), false);
        $lines[0] = json_encode(['qmx-ledger-v2', self::G, $revision, $transactions, $orders, $projects, \count($records), $reserved], \JSON_THROW_ON_ERROR) . "\n";
        self::refuses($lines);
        $this->expectException(InvalidLedger::class);
        new LedgerInventory(new LedgerHeader(self::G, $revision, $transactions, $orders), $directories, $records, $pending);
    }

    /** @return iterable<string, array{int, int, int|string|null}> */
    public static function conflicts(): iterable
    {
        yield 'unbound project with history' => [1, 2, null];
        yield 'duplicate directory inode' => [2, 2, 1];
        yield 'record collides with project' => [3, 3, 2];
        yield 'pending inode reused' => [4, 6, -1];
        yield 'pin already committed' => [4, 5, '42'];
        yield 'transaction above floor' => [4, 1, 9];
        yield 'intent project' => [5, 1, self::B];
        yield 'intent order below floor' => [5, 2, 4];
        yield 'intent inode' => [5, 3, -6];
        yield 'intent length' => [5, 5, 6];
        yield 'intent token reused' => [5, 10, hash('sha256', '1')];
        yield 'intent name' => [5, 16, 'other'];
        yield 'pin control char' => [3, 16, "x\n"];
        yield 'pin oversized' => [3, 16, str_repeat('x', 129)];
        yield 'pin missing' => [3, 16, null];
        yield 'not a pin' => [3, 4, 'automatic'];
        yield 'unknown category' => [3, 4, 'Pin'];
        yield 'zero inode' => [3, 3, 0];
        yield 'time reversal' => [3, 14, 0];
        yield 'negative epoch' => [3, 6, -1];
        yield 'unknown schema' => [3, 15, 0];
        yield 'invalid digest' => [3, 9, str_repeat('A', 64)];
        yield 'missing length' => [3, 5, 0];
        yield 'length overflow' => [3, 5, (1 << 40) + 1];
        yield 'stage overflow' => [4, 4, (1 << 40) + 1];
        yield 'unsupported phase' => [4, 7, 'cleanup'];
        yield 'attempt without inode' => [4, 6, null];
    }

    #[Test]
    #[DataProvider('conflicts')]
    public function itRejectsConflictingFactsEvenWithAValidChecksum(int $line, int $field, int|string|null $value): void
    {
        $candidate = self::record(5);
        $claim = new PublicationClaim(self::A, 'pin', 'candidate');
        $intent = new Publication($claim, $candidate->observation, $candidate->payload, 5, -5, 0);
        $inventory = new LedgerInventory(
            new LedgerHeader(self::G, 20, 8, 5),
            [new ProjectDirectory(self::A, 1), new ProjectDirectory(self::B, 2)],
            [self::record(1)],
            [new Registration($claim, 7, 5, -5, $intent)],
            new PublicationWork('before', self::A, 5, [], []),
        );
        $lines = iterator_to_array(LedgerCodec::encode($inventory), false);
        $row = json_decode($lines[$line], false, 4, \JSON_THROW_ON_ERROR);
        self::assertIsArray($row);
        self::assertNotSame($value, $row[$field]);
        $row[$field] = $value;
        $lines[$line] = json_encode($row, \JSON_THROW_ON_ERROR) . "\n";
        self::refuses($lines);
    }

    /** @param array<int, string> $lines */
    private static function refuses(array $lines): void
    {
        array_pop($lines);
        $lines[] = json_encode(['end', hash('sha256', implode('', $lines))], \JSON_THROW_ON_ERROR) . "\n";
        try {
            LedgerCodec::decode($lines, self::G);
            self::fail('Accepted inconsistent facts.');
        } catch (InvalidLedger $failure) {
            self::assertNull($failure->getPrevious());
        }
    }
}
