<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Cache\Integration\Snapshot;

use FilesystemIterator;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\Descriptor\ObservationStamp;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\Descriptor\PayloadIdentity;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\LedgerHeader;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\LedgerInventory;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\ProjectDirectory;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\Publication;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\PublicationClaim;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\Registration;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\LedgerCodec;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Maintenance\PublicationProgress;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Maintenance\PublicationWork;
use Qualimetrix\Infrastructure\Cache\Snapshot\Publication\LinkInspection;
use Qualimetrix\Infrastructure\Cache\Snapshot\Registration\RegistrationSession;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootFailure;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootRefusal;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\SnapshotRoot;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

#[CoversClass(LinkInspection::class)]
final class LinkInspectionTest extends TestCase
{
    private const string PROJECT = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string VICTIM = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const string STAGE = '.qmx-00000000000a';
    private const string PEER = '.qmx-000000000009';

    private string $sandbox;
    private AbsolutePath $working;
    private AbsolutePath $parent;
    private string $root;
    private string $project;
    private string $generation;
    private string $candidate;

    protected function setUp(): void
    {
        if (!\function_exists('posix_geteuid')) {
            self::markTestSkipped('Requires native effective uid.');
        }
        $this->sandbox = realpath(sys_get_temp_dir()) . '/qmx-link-' . bin2hex(random_bytes(12));
        mkdir($this->sandbox, 0700);
        $this->working = AbsolutePath::fromString((string) getcwd());
        $this->initialize('first');
    }

    private function initialize(string $name): void
    {
        $this->parent = AbsolutePath::fromString($this->sandbox . '/' . $name);
        mkdir($this->parent->value(), 0700);
        $this->root = $this->parent->value() . '/qmx-history-v1';
        $this->project = $this->root . '/' . self::PROJECT;
        $this->generation = SnapshotRoot::pending($this->parent, $this->working)->initialize(0)->generation;
    }

    protected function tearDown(): void
    {
        if (isset($this->sandbox)) {
            foreach (array_keys($this->image()) as $path) {
                if (is_link($path) || !is_dir($path)) {
                    unlink($path);
                } else {
                    rmdir($path);
                }
            }
            rmdir($this->sandbox);
        }
    }

    /** @return array<string, array<mixed>> */
    private function image(): array
    {
        clearstatcache(true);
        $image = [];
        $entries = new RecursiveDirectoryIterator($this->sandbox, FilesystemIterator::SKIP_DOTS);
        foreach (new RecursiveIteratorIterator($entries, RecursiveIteratorIterator::CHILD_FIRST) as $path => $_) {
            $stat = lstat($path);
            self::assertIsArray($stat);
            $image[$path] = [
                $stat['dev'], $stat['ino'], $stat['uid'], $stat['gid'], $stat['mode'], $stat['nlink'],
                is_link($path) ? readlink($path) : (is_file($path) ? file_get_contents($path) : null),
            ];
        }

        return $image;
    }

    private static function put(string $path, string $bytes): int
    {
        self::assertSame(\strlen($bytes), file_put_contents($path, $bytes));
        self::assertTrue(chmod($path, 0600));
        $inode = fileinode($path);
        self::assertIsInt($inode);

        return $inode;
    }

    private function seal(LedgerInventory $inventory): void
    {
        self::put($this->root . '/ledger', implode('', iterator_to_array(LedgerCodec::encode($inventory), false)));
    }

    private function populate(bool $linked, string $bytes = 'opaque'): LedgerInventory
    {
        $victim = $this->root . '/' . self::VICTIM;
        mkdir($this->project, 0700);
        mkdir($victim, 0700);
        $stamp = new ObservationStamp(self::PROJECT, self::PROJECT, self::PROJECT, self::PROJECT, 1, 2, 1);
        $claim = new PublicationClaim(self::PROJECT, 'automatic', null);
        $pin = new PublicationClaim(self::PROJECT, 'pin', '../ledger');
        $pinned = new PayloadIdentity(3, hash('sha256', 'pin'), str_repeat('c', 64));
        $old = new PayloadIdentity(3, hash('sha256', 'old'), str_repeat('d', 64));
        $stage = $this->project . '/' . self::STAGE;
        $inode = self::put($stage, $bytes);
        $payload = new PayloadIdentity(\strlen($bytes), hash('sha256', $bytes), hash('sha256', 'token:' . $bytes));
        $this->candidate = $this->project . '/' . $payload->snapshot;
        $inventory = new LedgerInventory(
            new LedgerHeader($this->generation, 40, 11, 4),
            [new ProjectDirectory(self::PROJECT, fileinode($this->project)), new ProjectDirectory(self::VICTIM, fileinode($victim))],
            [
                new Publication($pin, $stamp, $pinned, 1, self::put($this->project . '/' . $pinned->snapshot, 'pin'), 2),
                new Publication(new PublicationClaim(self::VICTIM, 'automatic', null), $stamp, $old, 3, self::put($victim . '/' . $old->snapshot, 'old'), 2),
            ],
            [
                new Registration($claim, 9, 8, self::put($this->project . '/' . self::PEER, 'peer')),
                new Registration($claim, 10, $payload->length + 10, $inode, new Publication($claim, $stamp, $payload, 4, $inode, 2)),
                new Registration($claim, 11, 8, self::put($this->project . '/.qmx-00000000000b', '')),
            ],
            new PublicationWork('before', self::PROJECT, 4, [[self::VICTIM, 3]], [self::VICTIM]),
        );
        $this->seal($inventory);
        self::assertTrue(link($stage, $this->candidate));
        if (!$linked) {
            self::assertTrue(unlink($stage));
        }

        return $inventory;
    }

    private function pending(): LinkInspection
    {
        return LinkInspection::pending($this->parent, $this->working);
    }

    private function assertReleased(): void
    {
        foreach (['writers', 'catalog'] as $name) {
            $handle = fopen($this->root . '/' . $name, 're');
            self::assertIsResource($handle);
            try {
                self::assertTrue(flock($handle, \LOCK_EX | \LOCK_NB));
            } finally {
                fclose($handle);
            }
        }
    }

    private function refuses(callable $action, ?RootRefusal $reason = null): void
    {
        $before = $this->image();
        try {
            $action();
            self::fail('Expected a root refusal.');
        } catch (RootFailure $failure) {
            if ($reason !== null) {
                self::assertSame($reason, $failure->reason);
            }
        }
        self::assertSame($before, $this->image());
    }

    private function reject(?string $generation = null, int $transaction = 10, int $budget = 100000, ?RootRefusal $reason = null): void
    {
        $operation = $this->pending();
        $this->refuses(fn() => $operation->inspect($generation ?? $this->generation, $transaction, $budget, 0), $reason);
        self::assertFalse($operation->cleanupFailed());
        $this->assertReleased();
    }

    private function accept(LedgerInventory $inventory, bool $linked, int $budget): void
    {
        $before = $this->image();
        $operation = $this->pending();
        $evidence = $operation->inspect($this->generation, 10, $budget, 0);
        self::assertSame($linked, $evidence->linkedStage);
        self::assertEquals($inventory, $evidence->inventory);
        self::assertFalse($operation->cleanupFailed());
        self::assertSame($before, $this->image());
        $this->assertReleased();
    }

    #[Test]
    #[TestWith([false, 65535])]
    #[TestWith([true, 65536])]
    #[TestWith([false, 65537])]
    #[TestWith([true, 65537])]
    public function itVerifiesOnlyTheCandidateWithinTheByteBudgetAndPreservesAllWork(bool $linked, int $length): void
    {
        $inventory = $this->populate($linked, str_repeat("\0", $length - 1) . "\xff");
        $this->reject(budget: $length - 1, reason: RootRefusal::Limit);
        $this->accept($inventory, $linked, $length);
        $this->accept($inventory, $linked, $length + 1);
    }

    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function itRejectsDifferentBytesAtTheSameBoundInodeAndLength(bool $linked): void
    {
        $bytes = str_repeat('a', 65536);
        $inventory = $this->populate($linked, $bytes . 'x');
        $this->accept($inventory, $linked, 65537);
        self::assertSame(65537, file_put_contents($this->candidate, $bytes . 'y'));
        clearstatcache(true);
        $stat = lstat($this->candidate);
        self::assertIsArray($stat);
        self::assertSame($inventory->reservations[1]->inode, $stat['ino']);
        self::assertSame(65537, $stat['size']);
        self::assertSame(0600, $stat['mode'] & 07777);
        self::assertSame($linked ? 2 : 1, $stat['nlink']);
        $this->reject(reason: RootRefusal::Invalid);
    }

    #[Test]
    public function itRequiresTheRequestedGenerationEvenWithTheSameTransactionInTwoValidRoots(): void
    {
        $first = $this->populate(false, 'first');
        $this->accept($first, false, 5);
        $this->initialize('second');
        $second = $this->populate(true, 'other');
        $this->accept($second, true, 5);
        self::assertNotSame($first->header->generation, $this->generation);
        $this->reject($first->header->generation);
        $foreign = new LedgerHeader($first->header->generation, 40, 11, 4);
        $this->seal(new LedgerInventory($foreign, $second->projects, $second->records, $second->reservations, $second->work));
        $this->reject();
        $this->reject($first->header->generation);
    }

    #[Test]
    public function itRejectsPeersMissingTransactionsAndAlreadyConfirmedPublications(): void
    {
        $inventory = $this->populate(false);
        foreach ([9, 11, 8] as $transaction) {
            $this->reject(transaction: $transaction);
        }
        $confirmed = PublicationProgress::confirmPublication($inventory);
        $this->seal($confirmed);
        $this->reject();
        $this->seal(new LedgerInventory($confirmed->header, $confirmed->projects, $confirmed->records, $confirmed->reservations));
        $this->reject();
        SnapshotRoot::pending($this->parent, $this->working)->observeCatalog(0);
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function itKeepsOrdinaryObservationAndRegistrationClosedToIntent(bool $linked): void
    {
        $this->populate($linked);
        $this->refuses(fn() => SnapshotRoot::pending($this->parent, $this->working)->observeCatalog(0));
        $session = RegistrationSession::pending($this->parent, $this->working);
        $this->refuses(static fn() => $session->begin(new PublicationClaim(self::PROJECT, 'automatic', null), 1, 0));
        $this->assertReleased();
    }

    #[Test]
    #[TestWith(['writers', false])]
    #[TestWith(['writers', true])]
    #[TestWith(['catalog', false])]
    #[TestWith(['catalog', true])]
    public function itRequiresBothLocksExclusively(string $name, bool $exclusive): void
    {
        $inventory = $this->populate(true);
        $handle = fopen($this->root . '/' . $name, 're');
        self::assertIsResource($handle);
        $operation = $this->pending();
        try {
            self::assertTrue(flock($handle, ($exclusive ? \LOCK_EX : \LOCK_SH) | \LOCK_NB));
            $this->refuses(fn() => $operation->inspect($this->generation, 10, 6, 0), RootRefusal::Busy);
        } finally {
            fclose($handle);
        }
        $this->accept($inventory, true, 6);
    }

    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function itConsumesTheOperationEvenOnCancellation(bool $cancel): void
    {
        $this->populate(true);
        $operation = $this->pending();
        $inspect = fn() => $operation->inspect($this->generation, 10, 6, 0);
        if ($cancel) {
            $operation->cancel();
            $this->refuses($inspect);
        } else {
            $inspect();
        }
        $this->assertReleased();
        $this->expectException(LogicException::class);
        $inspect();
    }

    #[Test]
    public function itNeverInitializesAMissingRootOrRepairsAnIncompleteOne(): void
    {
        unlink($this->root . '/state');
        $this->reject();
        foreach (['writers', 'catalog', 'ledger'] as $name) {
            unlink($this->root . '/' . $name);
        }
        rmdir($this->root);
        $this->refuses(fn() => $this->pending()->inspect($this->generation, 10, 6, 0));
    }

    #[Test]
    public function itRequiresTheCandidateEvenWhenTheStageIsIntact(): void
    {
        $this->populate(true);
        unlink($this->candidate);
        $this->reject();
        unlink($this->project . '/' . self::STAGE);
        $this->reject();
    }

    #[Test]
    public function itDoesNotRequireDigestProofForExistingRecords(): void
    {
        $inventory = $this->populate(true);
        self::put($this->project . '/' . str_repeat('c', 64), 'PIN');
        self::put($this->root . '/' . self::VICTIM . '/' . str_repeat('d', 64), 'OLD');
        $this->accept($inventory, true, 6);
    }

    #[Test]
    public function itRefusesAnUnboundForeignProject(): void
    {
        $inventory = $this->populate(true);
        $foreign = str_repeat('e', 64);
        $pending = $inventory->reservations;
        unlink($this->project . '/' . self::PEER);
        $pending[0] = new Registration(new PublicationClaim($foreign, 'automatic', null), 9, 8, null);
        $projects = [...$inventory->projects, new ProjectDirectory($foreign, null)];
        $this->seal(new LedgerInventory($inventory->header, $projects, $inventory->records, $pending, $inventory->work));
        $this->reject();
    }

    #[Test]
    public function itRejectsAnUnboundPeerEvenWithoutUnexpectedFiles(): void
    {
        $inventory = $this->populate(false);
        $pending = $inventory->reservations;
        unlink($this->project . '/' . self::PEER);
        $pending[0] = new Registration($pending[0]->claim, 9, 8, null);
        $this->seal(new LedgerInventory($inventory->header, $inventory->projects, $inventory->records, $pending, $inventory->work));
        $this->reject();
    }

    #[Test]
    public function itRejectsAReplacementDirectoryEvenWithEveryOriginalFile(): void
    {
        $this->populate(true);
        $original = $this->sandbox . '/original';
        rename($this->project, $original);
        mkdir($this->project, 0700);
        foreach (new FilesystemIterator($original) as $path => $_) {
            rename($path, $this->project . '/' . basename($path));
        }
        $this->reject();
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function itRequiresTheBoundInodeEvenWithMatchingNamesBytesAndLinkCount(bool $linked): void
    {
        $this->populate(false);
        $outside = $this->sandbox . '/outside';
        rename($this->candidate, $outside);
        $replacement = self::put($this->candidate, 'opaque');
        self::assertNotSame(fileinode($outside), $replacement);
        if ($linked) {
            self::assertTrue(link($this->candidate, $this->project . '/' . self::STAGE));
        }
        $this->reject();
    }

    #[Test]
    #[TestWith(['symlink'])]
    #[TestWith(['independent stage'])]
    #[TestWith(['external link'])]
    #[TestWith(['third link'])]
    #[TestWith(['wrong stage'])]
    #[TestWith(['candidate mode'])]
    #[TestWith(['directory mode'])]
    #[TestWith(['short'])]
    #[TestWith(['long'])]
    #[TestWith(['oversized peer'])]
    #[TestWith(['missing pin'])]
    #[TestWith(['missing victim'])]
    #[TestWith(['extra file'])]
    #[TestWith(['extra directory'])]
    #[TestWith(['slot zero'])]
    #[TestWith(['slot seven'])]
    public function itRefusesPhysicalDisagreementWithoutCleanup(string $change): void
    {
        $this->populate($change === 'third link');
        $stage = $this->project . '/' . self::STAGE;
        $outside = $this->sandbox . '/outside';
        if ($change === 'symlink') {
            rename($this->candidate, $outside);
        }
        match ($change) {
            'symlink' => symlink($outside, $this->candidate),
            'independent stage' => self::put($stage, 'opaque'),
            'external link', 'third link' => link($this->candidate, $outside),
            'wrong stage' => link($this->candidate, $this->project . '/.qmx-00000000000c'),
            'candidate mode' => chmod($this->candidate, 0640),
            'directory mode' => chmod($this->project, 0750),
            'short' => self::put($this->candidate, 'opaqu'),
            'long' => self::put($this->candidate, 'opaque!'),
            'oversized peer' => self::put($this->project . '/' . self::PEER, '123456789'),
            'missing pin' => unlink($this->project . '/' . str_repeat('c', 64)),
            'missing victim' => unlink($this->root . '/' . self::VICTIM . '/' . str_repeat('d', 64)),
            'extra file' => self::put($this->project . '/extra', ''),
            'extra directory' => mkdir($this->root . '/' . str_repeat('e', 64), 0700),
            'slot zero' => self::put($this->root . '/.qmx-000000000000', ''),
            'slot seven' => self::put($this->root . '/.qmx-000000000007', ''),
            default => self::fail('Unknown physical change: ' . $change),
        };
        $this->reject(reason: $change === 'third link' ? RootRefusal::Unsafe : null);
    }
}
