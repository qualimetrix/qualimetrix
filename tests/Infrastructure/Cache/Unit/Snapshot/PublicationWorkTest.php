<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Cache\Unit\Snapshot;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\InvalidLedger;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\Descriptor\ObservationStamp;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\Descriptor\PayloadIdentity;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\LedgerHeader;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\LedgerInventory;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\ProjectDirectory;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\Publication;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\PublicationClaim;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\Registration;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Maintenance\PublicationProgress;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Maintenance\PublicationWork;

#[CoversClass(PublicationWork::class)]
#[CoversClass(PublicationProgress::class)]
#[CoversClass(LedgerInventory::class)]
final class PublicationWorkTest extends TestCase
{
    private const G = '0123456789abcdef0123456789abcdef';
    private const A = '1111111111111111111111111111111111111111111111111111111111111111';
    private const B = '1111111111111111111111111111111111111111111111111111111111111112';
    private const C = 'cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc';
    private const D = 'dddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddd';
    private const E = 'eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee';
    private const F = 'ffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffff';
    private const FILES = [[self::C, 7], [self::A, 1], [self::C, 4]];
    private const DIRECTORIES = [self::D, self::C];

    private static function record(int $order, string $key = self::B, string $category = 'automatic'): Publication
    {
        return new Publication(
            new PublicationClaim($key, $category, $category === 'pin' ? 'keep' : null),
            new ObservationStamp(self::A, self::B, self::A, self::B, 1, 2, 1),
            new PayloadIdentity(5, self::A, hash('sha256', (string) $order)),
            $order,
            -$order,
            0,
        );
    }

    private static function inventory(int $revision = 18): LedgerInventory
    {
        return new LedgerInventory(
            new LedgerHeader(self::G, $revision, 11, 7),
            [
                new ProjectDirectory(self::A, 1),
                new ProjectDirectory(self::B, 2),
                new ProjectDirectory(self::C, 3),
                new ProjectDirectory(self::D, 4),
                new ProjectDirectory(self::E, 5),
                new ProjectDirectory(self::F, null),
            ],
            [
                self::record(1, self::A),
                self::record(2, self::A, 'pin'),
                self::record(3, self::A, 'explicit'),
                self::record(4, self::C),
                self::record(7, self::C),
            ],
            [
                new Registration(new PublicationClaim(self::A, 'automatic', null), 6, 5, 10),
                new Registration(new PublicationClaim(self::B, 'automatic', null), 8, 6, -8),
                new Registration(new PublicationClaim(self::E, 'automatic', null), 9, 5, null),
                new Registration(new PublicationClaim(self::F, 'automatic', null), 11, 5, null),
            ],
        );
    }

    #[Test]
    public function itRetainsEvidenceUntilEachCompleteOrderedPhaseIsConfirmed(): void
    {
        $initial = self::inventory();
        [$a, $publisher, $e, $f] = $initial->reservations;
        $candidate = self::record(8);
        $work = new PublicationWork('before', self::B, 8, self::FILES, self::DIRECTORIES);
        $before = PublicationProgress::prepare($initial, 8, $candidate, $work);
        $files = PublicationProgress::confirmPublication($before);
        $directories = PublicationProgress::confirmFiles($files);
        $done = PublicationProgress::confirmDirectories($directories);

        self::assertEquals(self::inventory(), $initial);
        self::assertEquals([$a, new Registration($publisher->claim, 8, 6, -8, $candidate), $e, $f], $before->reservations);
        self::assertEquals($initial->records, $before->records);
        self::assertEquals($work, $before->work);
        self::assertEquals([...$initial->records, $candidate], $files->records);
        self::assertEquals(new PublicationWork('files', self::B, 8, self::FILES, self::DIRECTORIES), $files->work);
        self::assertEquals(new PublicationWork('directories', self::B, 8, [], self::DIRECTORIES), $directories->work);
        self::assertNull($done->work);
        foreach ([$before, $files, $directories, $done] as $index => $image) {
            self::assertEquals(new LedgerHeader(self::G, 19 + $index, 11, 8), $image->header);
            if ($image !== $before) {
                self::assertEquals([$a, $e, $f], $image->reservations);
            }
            if ($image !== $done) {
                self::assertEquals($initial->projects, $image->projects);
            }
        }
        foreach ([$directories, $done] as $image) {
            self::assertEquals([$initial->records[1], $initial->records[2], $candidate], $image->records);
        }
        self::assertSame([self::A, self::B, self::E, self::F], array_column($done->projects, 'key'));
    }

    #[Test]
    public function itKeepsTheDirectoryAndForeignReservationAfterRemovingItsLastRecord(): void
    {
        $held = new Registration(new PublicationClaim(self::A, 'automatic', null), 2, 5, 3);
        $candidate = self::record(2);
        $initial = new LedgerInventory(
            new LedgerHeader(self::G, 4, 3, 1),
            [new ProjectDirectory(self::A, 1), new ProjectDirectory(self::B, 2)],
            [self::record(1, self::A)],
            [$held, new Registration($candidate->claim, 3, 5, -2)],
        );
        $work = new PublicationWork('before', self::B, 2, [[self::A, 1]], []);
        $before = PublicationProgress::prepare($initial, 3, $candidate, $work);
        $done = PublicationProgress::confirmFiles(PublicationProgress::confirmPublication($before));
        self::assertEquals([$candidate], $done->records);
        self::assertEquals([$held], $done->reservations);
        self::assertEquals($initial->projects, $done->projects);
        $this->expectException(InvalidLedger::class);
        PublicationProgress::prepare($initial, 3, $candidate, new PublicationWork('before', self::B, 2, [[self::A, 1]], [self::A]));
    }

    #[Test]
    public function itDetachesBothLevelsOfFileReferencesAndDirectoryKeys(): void
    {
        $key = self::A;
        $order = 1;
        $pair = [self::C, 7];
        $directory = self::D;
        $work = new PublicationWork('before', self::B, 8, [&$pair, [&$key, &$order]], [&$directory]);
        $pair = [self::B, 8];
        $key = $directory = self::B;
        $order = 8;
        self::assertSame([[self::C, 7], [self::A, 1]], $work->files);
        self::assertSame([self::D], $work->directories);
    }

    #[Test]
    #[TestWith([false, false, 2])]
    #[TestWith([true, false, 3])]
    #[TestWith([false, true, 4])]
    #[TestWith([true, true, 4])]
    public function itReservesExactlyEnoughRevisionsBeforeLink(bool $file, bool $directory, int $steps): void
    {
        $work = new PublicationWork('before', self::B, 8, $file ? [[self::A, 1]] : [], $directory ? [self::D] : []);
        $initial = self::inventory(\PHP_INT_MAX - $steps);
        $image = PublicationProgress::confirmPublication(PublicationProgress::prepare($initial, 8, self::record(8), $work));
        if ($file || $directory) {
            self::assertSame('files', $image->work?->phase);
            $image = PublicationProgress::confirmFiles($image);
        }
        if ($directory) {
            self::assertSame('directories', $image->work?->phase);
            $image = PublicationProgress::confirmDirectories($image);
        }
        self::assertNull($image->work);
        self::assertSame(\PHP_INT_MAX, $image->header->revision);
        self::assertSame($file ? [2, 3, 4, 7, 8] : [1, 2, 3, 4, 7, 8], array_column($image->records, 'order'));
        self::assertCount($directory ? 5 : 6, $image->projects);

        $short = self::inventory(\PHP_INT_MAX - $steps + 1);
        $this->expectException(InvalidLedger::class);
        PublicationProgress::prepare($short, 8, self::record(8), $work);
    }

    #[Test]
    #[TestWith(['before', 3])]
    #[TestWith(['files', 2])]
    #[TestWith(['directories', 1])]
    public function itChecksRevisionBoundsAndRetirementOnDirectConstruction(string $phase, int $remaining): void
    {
        $candidate = self::record(2);
        $projects = [new ProjectDirectory(self::A, 1), new ProjectDirectory(self::B, 2)];
        $before = $phase === 'before';
        $records = $before ? [] : [$candidate];
        $pending = $before ? [new Registration($candidate->claim, 1, 5, -2, $candidate)] : [];
        for ($i = 2; $i <= 32; ++$i) {
            $pending[] = new Registration($candidate->claim, $i, 5, null);
        }
        $work = new PublicationWork($phase, self::B, 2, [], [self::A]);
        $minimum = 33 + 2 + (3 - $remaining);
        foreach ([$minimum, \PHP_INT_MAX - $remaining] as $revision) {
            $valid = new LedgerInventory(new LedgerHeader(self::G, $revision, 33, 2), $projects, $records, $pending, $work);
            self::assertCount($before ? 32 : 31, $valid->reservations);
        }
        foreach ([$minimum - 1, \PHP_INT_MAX - $remaining + 1] as $revision) {
            self::refuses(static fn() => new LedgerInventory(new LedgerHeader(self::G, $revision, 33, 2), $projects, $records, $pending, $work));
        }
        $pending[] = new Registration($candidate->claim, 33, 5, null);
        $this->expectException(InvalidLedger::class);
        new LedgerInventory(new LedgerHeader(self::G, 40, 34, 2), $projects, $records, $pending, $work);
    }

    #[Test]
    public function itBoundsStandaloneVectorsBeforeInventoryReconciliation(): void
    {
        $files = [];
        for ($i = 1; $i <= 10_001; ++$i) {
            $files[] = [self::A, $i];
        }
        self::refuses(static fn() => new PublicationWork('before', self::B, 10_002, $files, []));
        $directories = [];
        for ($i = 1; $i <= 1025; ++$i) {
            $directories[] = hash('sha256', (string) $i);
        }
        self::refuses(static fn() => new PublicationWork('before', self::B, 1, [], $directories));
    }

    #[Test]
    public function itNeverCreditsPlannedVictimsAgainstTheHardRecordLimit(): void
    {
        $records = [];
        for ($order = 1; $order <= 10_000; ++$order) {
            $records[] = self::record($order);
        }
        $projects = [new ProjectDirectory(self::B, 1)];
        $candidate = self::record(10_001);
        $bound = new Registration($candidate->claim, 1, 5, -10_001);
        $work = new PublicationWork('before', self::B, 10_001, [[self::B, 1]], []);
        $header = new LedgerHeader(self::G, 20_001, 10_001, 10_000);
        $full = new LedgerInventory($header, $projects, $records, [$bound]);
        self::refuses(static fn() => PublicationProgress::prepare($full, 1, $candidate, $work));
        $intent = new Registration($candidate->claim, 1, 5, -10_001, $candidate);
        $next = new LedgerHeader(self::G, 20_002, 10_001, 10_001);
        self::refuses(static fn() => new LedgerInventory($next, $projects, $records, [$intent], $work));
        array_pop($records);
        $available = new LedgerInventory($header, $projects, $records, [$bound]);
        $before = PublicationProgress::prepare($available, 1, $candidate, $work);
        self::assertCount(10_000, PublicationProgress::confirmPublication($before)->records);
    }

    #[Test]
    public function itRejectsStaleOrUnboundPreparationInputs(): void
    {
        $initial = self::inventory();
        $work = new PublicationWork('before', self::B, 8, [], []);
        $candidate = self::record(8);
        self::refuses(static fn() => PublicationProgress::prepare(self::inventory(\PHP_INT_MAX), 8, $candidate, $work));
        foreach ([5, 6, 9] as $transaction) {
            self::refuses(static fn() => PublicationProgress::prepare($initial, $transaction, $candidate, $work));
        }
        foreach ([
            new Registration($candidate->claim, 8, 5, null),
            new Registration($candidate->claim, 8, 4, -8),
            new Registration($candidate->claim, 8, 5, -9),
            new Registration(new PublicationClaim(self::A, 'automatic', null), 8, 5, -8),
            new Registration(new PublicationClaim(self::B, 'explicit', null), 8, 5, -8),
        ] as $registration) {
            $input = new LedgerInventory($initial->header, $initial->projects, $initial->records, [$registration, $initial->reservations[3]]);
            self::refuses(static fn() => PublicationProgress::prepare($input, 8, $candidate, $work));
        }
        foreach ([6, 9] as $order) {
            $other = new Publication($candidate->claim, $candidate->observation, $candidate->payload, $order, -8, 0);
            $decision = new PublicationWork('before', self::B, $order, [], []);
            self::refuses(static fn() => PublicationProgress::prepare($initial, 8, $other, $decision));
        }
        $late = new PublicationWork('files', self::B, 8, [[self::A, 1]], []);
        self::refuses(static fn() => PublicationProgress::prepare($initial, 8, $candidate, $late));
    }

    #[Test]
    public function itRejectsOutOfSequenceAndRepeatedConfirmationsAndConcurrentPreparation(): void
    {
        $initial = self::inventory();
        $work = new PublicationWork('before', self::B, 8, self::FILES, self::DIRECTORIES);
        $before = PublicationProgress::prepare($initial, 8, self::record(8), $work);
        $files = PublicationProgress::confirmPublication($before);
        $directories = PublicationProgress::confirmFiles($files);
        $done = PublicationProgress::confirmDirectories($directories);
        $other = self::record(9, self::A);
        $candidate = new Publication($other->claim, $other->observation, $other->payload, 9, 10, 0);
        $decision = new PublicationWork('before', self::A, 9, [], []);
        foreach ([$initial, $before, $files, $directories, $done] as $image) {
            if ($image !== $before) {
                self::refuses(static fn() => PublicationProgress::confirmPublication($image));
            }
            if ($image !== $files) {
                self::refuses(static fn() => PublicationProgress::confirmFiles($image));
            }
            if ($image !== $directories) {
                self::refuses(static fn() => PublicationProgress::confirmDirectories($image));
            }
            if ($image->work !== null) {
                self::refuses(static fn() => PublicationProgress::prepare($image, 6, $candidate, $decision));
            }
        }
        self::assertEquals($decision, PublicationProgress::prepare($done, 6, $candidate, $decision)->work);
    }

    /** @return iterable<string, array{array<mixed>, array<mixed>}> */
    public static function invalidVectors(): iterable
    {
        yield 'sparse files' => [[1 => [self::A, 1]], []];
        yield 'sparse directories' => [[], [1 => self::D]];
        yield 'scalar file' => [[self::A], []];
        yield 'missing order' => [[[self::A]], []];
        yield 'extra field' => [[[self::A, 1, null]], []];
        yield 'associative pair' => [[['key' => self::A, 'order' => 1]], []];
        yield 'string order' => [[[self::A, '1']], []];
        yield 'boolean order' => [[[self::A, true]], []];
        yield 'zero order' => [[[self::A, 0]], []];
        yield 'malformed file key' => [[['bad', 1]], []];
        yield 'malformed directory key' => [[], ['bad']];
        yield 'non-string directory' => [[], [1]];
        yield 'duplicate file' => [[[self::A, 1], [self::A, 1]], []];
        yield 'duplicate directory' => [[], [self::D, self::D]];
        yield 'numeric key collision' => [[[self::B, 1]], []];
        yield 'deleted order' => [[[self::C, 6]], []];
        yield 'pin' => [[[self::A, 2]], []];
        yield 'explicit' => [[[self::A, 3]], []];
        yield 'candidate' => [[[self::B, 8]], []];
        yield 'publisher directory' => [[], [self::B]];
        yield 'surviving record' => [[[self::C, 4]], [self::C]];
        yield 'held directory' => [[], [self::E]];
        yield 'pending mkdir' => [[], [self::F]];
        yield 'absent directory' => [[], [str_repeat('0', 64)]];
    }

    /**
     * @param array<mixed> $files
     * @param array<mixed> $directories
     */
    #[Test]
    #[DataProvider('invalidVectors')]
    public function itRejectsMalformedOrIneligibleVictimsBeforeAndAfterPublication(array $files, array $directories): void
    {
        $initial = self::inventory();
        $before = PublicationProgress::prepare($initial, 8, self::record(8), new PublicationWork('before', self::B, 8, self::FILES, []));
        $published = PublicationProgress::confirmPublication($before);
        foreach (['before' => $before, 'files' => $published] as $phase => $image) {
            self::refuses(static fn() => new LedgerInventory(
                $image->header,
                $image->projects,
                $image->records,
                $image->reservations,
                new PublicationWork($phase, self::B, 8, $files, $directories),
            ));
        }
    }

    #[Test]
    public function itRequiresAnExactIntentOrCommittedCandidateInTheCorrespondingPhase(): void
    {
        $initial = self::inventory();
        $work = new PublicationWork('before', self::B, 8, [], [self::D]);
        $before = PublicationProgress::prepare($initial, 8, self::record(8), $work);
        $files = PublicationProgress::confirmPublication($before);
        self::refuses(static fn() => new LedgerInventory($before->header, $before->projects, $before->records, $before->reservations));
        self::refuses(static fn() => new LedgerInventory($before->header, $before->projects, $before->records, $initial->reservations, $work));
        $directoryPhase = PublicationProgress::confirmFiles($files);
        foreach (['files' => $files, 'directories' => $directoryPhase] as $phase => $current) {
            $after = new PublicationWork($phase, self::B, 8, [], [self::D]);
            self::refuses(static fn() => new LedgerInventory($current->header, $current->projects, $before->records, $before->reservations, $after));
            self::refuses(static fn() => new LedgerInventory($current->header, $current->projects, $before->records, $current->reservations, $after));
        }
        foreach ([
            [$before, 'before', self::A, 8, [], []],
            [$before, 'before', self::B, 7, [], []],
            [$before, 'before', self::B, 0, [], []],
            [$before, 'before', 'bad', 8, [], []],
            [$files, 'Files', self::B, 8, [], [self::D]],
            [$files, 'files', self::A, 8, [], [self::D]],
            [$files, 'files', self::C, 7, [], [self::D]],
            [$files, 'files', self::B, 8, [], []],
            [$directoryPhase, 'directories', self::B, 8, [], []],
            [$directoryPhase, 'directories', self::B, 8, [[self::A, 1]], [self::D]],
            [$directoryPhase, 'directories', self::B, 8, [], [self::C]],
        ] as [$image, $phase, $publisher, $order, $victims, $directories]) {
            self::refuses(static fn() => new LedgerInventory(
                $image->header,
                $image->projects,
                $image->records,
                $image->reservations,
                new PublicationWork($phase, $publisher, $order, $victims, $directories),
            ));
        }
    }

    private static function refuses(callable $operation): void
    {
        try {
            $operation();
            self::fail('Accepted inconsistent publication work.');
        } catch (InvalidLedger $failure) {
            self::assertSame('Invalid snapshot ledger.', $failure->getMessage());
            self::assertNull($failure->getPrevious());
        }
    }
}
