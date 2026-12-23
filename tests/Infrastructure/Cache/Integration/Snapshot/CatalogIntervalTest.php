<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Cache\Integration\Snapshot;

use Closure;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\CatalogInterval;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\PublicationLease;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\PublicationPhase;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootFailure;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootRefusal;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\SnapshotRoot;

#[CoversClass(CatalogInterval::class)]
#[CoversClass(PublicationLease::class)]
#[CoversClass(PublicationPhase::class)]
final class CatalogIntervalTest extends TestCase
{
    private AbsolutePath $parent;
    private AbsolutePath $working;
    private string $directory;

    protected function setUp(): void
    {
        if (!\function_exists('posix_geteuid')) {
            self::markTestSkipped('Requires native effective uid.');
        }
        $parent = realpath(sys_get_temp_dir()) . '/qmx-interval-' . bin2hex(random_bytes(12));
        mkdir($parent, 0700);
        $this->parent = AbsolutePath::fromString($parent);
        $this->working = AbsolutePath::fromString((string) getcwd());
        $this->directory = $parent . '/qmx-history-v1';
        SnapshotRoot::pending($this->parent, $this->working)->initialize(0);
    }

    protected function tearDown(): void
    {
        if (isset($this->directory)) {
            foreach (['catalog', 'ledger', 'writers', 'state'] as $name) {
                unlink($this->directory . '/' . $name);
            }
            rmdir($this->directory);
            rmdir($this->parent->value());
        }
    }

    private function pending(): PublicationLease
    {
        return PublicationLease::pending($this->parent, $this->working);
    }

    private function locks(bool $writers, bool $catalog): void
    {
        foreach (['writers' => $writers, 'catalog' => $catalog] as $name => $held) {
            $handle = fopen($this->directory . '/' . $name, 're');
            self::assertIsResource($handle);
            try {
                self::assertSame(!$held, flock($handle, \LOCK_EX | \LOCK_NB, $blocked), $name);
                if ($held) {
                    self::assertSame(1, $blocked);
                }
            } finally {
                fclose($handle);
            }
        }
    }

    private static function refuses(Closure $operation, ?RootRefusal $reason = null): void
    {
        try {
            $operation();
        } catch (RootFailure $failure) {
            self::assertSame($reason, $failure->reason);

            return;
        } catch (LogicException $failure) {
            self::assertNull($reason);
            self::assertNotInstanceOf(InvalidArgumentException::class, $failure);

            return;
        }
        self::fail('Unexpected authority');
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function itJudgesTheCurrentLedgerOnlyWhenReturningToCatalog(bool $cleanup): void
    {
        $owner = $this->pending();
        $peer = $this->pending();
        $ledger = $this->directory . '/ledger';
        try {
            $owner->enter(0);
            $owner->leaveCatalog();
            $peer->enter(0);
            $this->locks(true, true);
            $original = file_get_contents($ledger);
            self::assertIsString($original);
            $generation = explode('"', $original)[3];
            $generation[0] = $generation[0] === '0' ? '1' : '0';
            $body = '["qmx-ledger-v2","' . $generation . '",0,0,0,0,0,0]' . "\n";
            $foreign = $body . '["end","' . hash('sha256', $body) . '"]' . "\n";
            self::assertSame(\strlen($original), file_put_contents($ledger, $foreign));
            $owner->assertBarrier();
            $peer->release();
            $this->locks(true, false);
            $owner->assertBarrier();
            self::refuses(
                $cleanup ? static fn() => $owner->enterCleanup(0) : static fn() => $owner->reenterCatalog(0),
                RootRefusal::Invalid,
            );
            $this->locks(true, false);
            self::refuses(static fn() => $owner->enterCleanup(0));
            self::assertSame($foreign, file_get_contents($ledger));
        } finally {
            $peer->release();
            $owner->release();
        }
        $this->locks(false, false);
    }

    #[Test]
    public function itHoldsOneBarrierAcrossIndependentCatalogOwners(): void
    {
        $a = $this->pending();
        $b = $this->pending();
        try {
            $a->enter(0);
            self::refuses($a->assertBarrier(...));
            $a->leaveCatalog();
            $b->enter(0);
            $b->leaveCatalog();
            $baseline = \count(get_resources('stream'));
            for ($i = 0; $i < 5; ++$i) {
                foreach ([$a, $b] as $owner) {
                    $owner->assertBarrier();
                    self::refuses($owner->assertActive(...));
                    $this->locks(true, false);
                    $owner->reenterCatalog(0);
                    $owner->assertActive();
                    $this->locks(true, true);
                    self::assertCount($baseline + 1, get_resources('stream'));
                    $owner->leaveCatalog();
                    self::assertCount($baseline, get_resources('stream'));
                }
            }
            $a->release();
            $this->locks(true, false);
            $b->enterCleanup(0);
            $b->assertCleanup();
        } finally {
            $a->release();
            $b->release();
        }
        $this->locks(false, false);
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function itPreservesOnlyCleanupAuthorityOnCancellation(bool $depart): void
    {
        $lease = $this->pending();
        $lease->enter(0);
        try {
            if ($depart) {
                $lease->leaveCatalog();
            }
            $lease->cancel();
            if ($depart) {
                self::refuses($lease->assertBarrier(...), RootRefusal::Cancelled);
                self::refuses(static fn() => $lease->reenterCatalog(0), RootRefusal::Cancelled);
            } else {
                self::refuses($lease->assertActive(...), RootRefusal::Cancelled);
                self::refuses($lease->leaveCatalog(...), RootRefusal::Cancelled);
            }
            $this->locks(true, !$depart);
            $lease->enterCleanup(0);
            $lease->cancel();
            self::refuses($lease->assertActive(...));
            self::refuses($lease->leaveCatalog(...));
            self::refuses(static fn() => $lease->enterCleanup(0));
            $lease->assertCleanup();
            $this->locks(true, true);
        } finally {
            $lease->release();
        }
        $this->locks(false, false);
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function itAllowsOnlyOneCleanupAttemptAfterContention(bool $blockCleanup): void
    {
        $owner = $this->pending();
        $other = $this->pending();
        $owner->enter(0);
        try {
            $owner->leaveCatalog();
            $other->enter(0);
            self::refuses(static fn() => $owner->reenterCatalog(0), RootRefusal::Busy);
            self::refuses(static fn() => $owner->reenterCatalog(0));
            self::refuses($owner->assertBarrier(...));
            if ($blockCleanup) {
                self::refuses(static fn() => $owner->enterCleanup(0), RootRefusal::Busy);
            }
            $other->release();
            $this->locks(true, false);
            if ($blockCleanup) {
                self::refuses(static fn() => $owner->enterCleanup(0));
            } else {
                $owner->enterCleanup(0);
                $owner->assertCleanup();
            }
        } finally {
            $owner->release();
            $other->release();
        }
        $this->locks(false, false);
    }

    #[Test]
    public function itKeepsTheBarrierAfterInvalidReentryAndDeniesASecondAdmission(): void
    {
        $owner = $this->pending();
        $owner->enter(0);
        $owner->leaveCatalog();
        try {
            $owner->reenterCatalog(-1);
            self::fail('Accepted an invalid timeout');
        } catch (InvalidArgumentException) {
            self::refuses(static fn() => $owner->enterCleanup(0));
            $this->locks(true, false);
        } finally {
            $owner->release();
        }
        self::refuses(static fn() => $owner->enter(0));
        $this->locks(false, false);
    }

    #[Test]
    public function itClosesPendingAndFailedInitialAdmissions(): void
    {
        $cancelled = $this->pending();
        $cancelled->cancel();
        self::refuses(static fn() => $cancelled->enter(0), RootRefusal::Cancelled);
        $closed = $this->pending();
        $closed->release();
        $invalid = $this->pending();
        try {
            $invalid->enter(\NAN);
            self::fail('Invalid initial timeout');
        } catch (InvalidArgumentException) {
            $this->locks(false, false);
        }
        foreach ([$closed, $invalid, $cancelled] as $lease) {
            self::refuses(static fn() => $lease->enter(0));
            self::refuses(static fn() => $lease->enterCleanup(0));
        }
    }
}
