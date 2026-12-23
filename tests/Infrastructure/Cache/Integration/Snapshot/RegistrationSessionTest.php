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
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\PublicationClaim;
use Qualimetrix\Infrastructure\Cache\Snapshot\Registration\RegistrationCatalog;
use Qualimetrix\Infrastructure\Cache\Snapshot\Registration\RegistrationJournal;
use Qualimetrix\Infrastructure\Cache\Snapshot\Registration\RegistrationSession;
use Qualimetrix\Infrastructure\Cache\Snapshot\Registration\ReservedProject;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootFailure;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootRefusal;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\SnapshotRoot;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

#[CoversClass(RegistrationSession::class)]
#[CoversClass(RegistrationCatalog::class)]
#[CoversClass(RegistrationJournal::class)]
#[CoversClass(ReservedProject::class)]
final class RegistrationSessionTest extends TestCase
{
    private AbsolutePath $parent;
    private AbsolutePath $working;
    private string $root;
    private PublicationClaim $claim;

    protected function setUp(): void
    {
        if (!\function_exists('posix_geteuid')) {
            self::markTestSkipped('Requires native effective uid.');
        }
        $this->parent = AbsolutePath::fromString(realpath(sys_get_temp_dir()) . '/qmx-register-' . bin2hex(random_bytes(12)));
        mkdir($this->parent->value(), 0700);
        $this->working = AbsolutePath::fromString((string) getcwd());
        $this->root = $this->parent->value() . '/qmx-history-v1';
        $this->claim = new PublicationClaim(str_repeat('a', 64), 'automatic', null);
        $this->reader()->initialize(0);
    }

    protected function tearDown(): void
    {
        if (isset($this->parent)) {
            $entries = new RecursiveDirectoryIterator($this->parent->value(), FilesystemIterator::SKIP_DOTS);
            foreach (new RecursiveIteratorIterator($entries, RecursiveIteratorIterator::CHILD_FIRST) as $path => $_) {
                if (is_dir($path)) {
                    rmdir($path);
                } else {
                    unlink($path);
                }
            }
            rmdir($this->parent->value());
        }
    }

    private function session(): RegistrationSession
    {
        return RegistrationSession::pending($this->parent, $this->working);
    }

    private function reader(): SnapshotRoot
    {
        return SnapshotRoot::pending($this->parent, $this->working);
    }

    #[Test]
    public function itRetainsThePairUntilAbortAndReusesOnlyTheBoundDirectory(): void
    {
        $project = $this->root . '/' . $this->claim->project;
        $inode = null;
        foreach (['automatic', 'explicit', 'pin'] as $index => $category) {
            $claim = new PublicationClaim($this->claim->project, $category, $index === 2 ? '0e12' : null);
            $session = $this->session();
            $id = $session->begin($claim, 1 << 40, 0);
            self::assertSame($index + 1, $id);
            $inode ??= fileinode($project);
            self::assertSame(['.', '..', \sprintf('.qmx-%012x', $id)], scandir($project));
            try {
                $this->reader()->observeCatalog(0);
                self::fail('Concurrent observation acquired the catalog');
            } catch (RootFailure $failure) {
                self::assertSame(RootRefusal::Busy, $failure->reason);
            }
            $session->cancel();
            $session->abort();
            $session->release();
            self::assertFalse($session->cleanupFailed());
            $inventory = $this->reader()->observeCatalog(0)->inventory;
            self::assertSame($id, $inventory->header->transactions);
            self::assertSame(4 + 3 * $index, $inventory->header->revision);
            self::assertSame(0, $inventory->header->orders);
            self::assertSame([], $inventory->reservations);
            self::assertSame($inode, $inventory->projects[0]->inode);
            self::assertSame(['.', '..'], scandir($project));
        }
    }

    #[Test]
    #[TestWith([0100, false])]
    #[TestWith([0200, false])]
    #[TestWith([0400, false])]
    #[TestWith([0100, true])]
    #[TestWith([0200, true])]
    #[TestWith([0400, true])]
    public function itChecksAllRequiredPermissionsBeforeDurableRegistration(int $mask, bool $existing): void
    {
        if ($existing) {
            $first = $this->session();
            $first->begin($this->claim, 1, 0);
            $first->abort();
        }
        $previous = umask($mask);
        try {
            if ($existing && $mask === 0100) {
                $session = $this->session();
                self::assertSame(2, $session->begin($this->claim, 1, 0));
                $session->abort();
            } else {
                $this->expectUnchangedRefusal();
            }
            self::assertSame($mask, umask());
        } finally {
            umask($previous);
        }
    }

    #[Test]
    public function itRejectsEveryOccupiedMetadataSlotWithoutAdoption(): void
    {
        for ($i = 0; $i < 8; ++$i) {
            $path = $this->root . \sprintf('/.qmx-%012x', $i);
            file_put_contents($path, 'occupied');
            chmod($path, 0600);
            $this->expectUnchangedRefusal();
            self::assertSame('occupied', file_get_contents($path));
            unlink($path);
        }
    }

    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function itLeavesAnOutstandingChargeOnReleaseOrDestruction(bool $explicit): void
    {
        $session = $this->session();
        $session->begin($this->claim, 42, 0);
        if ($explicit) {
            $session->release();
            $session->release();
        }
        unset($session);
        $inventory = $this->reader()->observeCatalog(0)->inventory;
        self::assertSame(42, $inventory->reservations[0]->maximum);
        self::assertSame('bound', $inventory->reservations[0]->phase);
        $this->expectUnchangedRefusal();
        try {
            $this->session()->begin($this->claim, 0, 0);
            self::fail('Evaluated a new charge with outstanding work');
        } catch (RootFailure $failure) {
            self::assertSame(RootRefusal::Incomplete, $failure->reason);
        }
    }

    #[Test]
    public function itCannotReuseACompletedSession(): void
    {
        $session = $this->session();
        $session->begin($this->claim, 1, 0);
        $session->abort();
        $this->expectException(LogicException::class);
        $session->begin($this->claim, 1, 0);
    }

    private function expectUnchangedRefusal(): void
    {
        $path = $this->root . '/ledger';
        $before = [scandir($this->root), fileinode($path), file_get_contents($path)];
        try {
            $this->session()->begin($this->claim, 1, 0);
            self::fail('Unexpected admission');
        } catch (RootFailure $failure) {
            self::assertNotSame(RootRefusal::Busy, $failure->reason);
        }
        clearstatcache(true);
        self::assertSame($before, [scandir($this->root), fileinode($path), file_get_contents($path)]);
    }
}
