<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Cache\Integration\Snapshot;

use FilesystemIterator;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Bounds\LedgerFields;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\Descriptor\PayloadIdentity;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\PublicationClaim;
use Qualimetrix\Infrastructure\Cache\Snapshot\Registration\RegistrationSession;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootFailure;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootRefusal;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootState;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\SnapshotRoot;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

#[CoversClass(RegistrationSession::class)]
final class RegistrationAdmissionTest extends TestCase
{
    private AbsolutePath $parent;
    private AbsolutePath $working;
    private string $root;
    private RootState $state;
    private PublicationClaim $claim;

    protected function setUp(): void
    {
        if (!\function_exists('posix_geteuid')) {
            self::markTestSkipped('Requires native effective uid.');
        }
        $this->parent = AbsolutePath::fromString(realpath(sys_get_temp_dir()) . '/qmx-admission-' . bin2hex(random_bytes(12)));
        mkdir($this->parent->value(), 0700);
        $this->working = AbsolutePath::fromString((string) getcwd());
        $this->root = $this->parent->value() . '/qmx-history-v1';
        $this->state = SnapshotRoot::pending($this->parent, $this->working)->initialize(0);
        $this->claim = new PublicationClaim(str_repeat('a', 64), 'automatic', null);
    }

    protected function tearDown(): void
    {
        if (isset($this->parent)) {
            foreach ($this->entries() as $path => $_) {
                if (is_dir($path) && !is_link($path)) {
                    rmdir($path);
                } else {
                    unlink($path);
                }
            }
            rmdir($this->parent->value());
        }
    }

    #[Test]
    public function itRequiresTheMarkerWithReservedSlots(): void
    {
        $state = $this->state;
        $body = "qmx-history-v1+ledger2\nactive\n{$state->generation}\n{$state->directory}\n{$state->writers}\n{$state->catalog}\n";
        file_put_contents($this->root . '/state', $body . hash('sha256', $body) . "\n");
        $this->reject(RootRefusal::Invalid);
    }

    #[Test]
    public function itRejectsTheLegacyLedgerBeforeCheckingTheCharge(): void
    {
        $body = "qmx-ledger-v1\n{$this->state->generation}\n0\n";
        file_put_contents($this->root . '/ledger', $body . hash('sha256', $body) . "\n");
        $this->reject(RootRefusal::Invalid);
        $this->reject(RootRefusal::Invalid, 0);
    }

    #[Test]
    #[TestWith(['automatic', null])]
    #[TestWith(['explicit', null])]
    #[TestWith(['pin', null])]
    #[TestWith(['automatic', 'before'])]
    #[TestWith(['automatic', 'files'])]
    #[TestWith(['automatic', 'directories'])]
    public function itPreservesCommittedRecordsAndUnfinishedMaintenance(string $category, ?string $phase): void
    {
        $project = $this->claim->project;
        $pending = $phase === 'before';
        $header = ['qmx-ledger-v2', $this->state->generation, 20, 10, 5, $phase === null ? 1 : 2, (int) !$pending, (int) $pending];
        $rows = [];
        $victim = str_repeat('1', 64);
        if ($phase !== null) {
            $header[] = [$phase, $project, 5, 0, 1];
            $rows[] = $this->project($victim);
        }
        $rows[] = $this->project($project);
        $snapshot = str_repeat('b', 64);
        $path = $this->root . '/' . $project . '/' . ($pending ? '.qmx-00000000000a' : $snapshot);
        file_put_contents($path, 'data');
        chmod($path, 0600);
        $inode = fileinode($path);
        if ($pending) {
            $rows[] = ['R', 10, $project, 'automatic', 4, null, $inode, 'attempting'];
        }
        $digest = str_repeat('d', 64);
        $rows[] = [
            $pending ? 'I' : 'C', $project, 5, $inode, $category, 4, 3,
            $digest, $digest, $digest, $snapshot, $digest, $digest, 1, 2, 1, $category === 'pin' ? 'stable' : null,
        ];
        if ($phase !== null) {
            $rows[] = ['D', $victim];
        }
        $this->seal($header, ...$rows);
        $this->reject(RootRefusal::Incomplete);
    }

    #[Test]
    #[TestWith([LedgerFields::MAX_TRANSACTION, LedgerFields::MAX_TRANSACTION, false])]
    #[TestWith([\PHP_INT_MAX - 6, 1, false])]
    #[TestWith([\PHP_INT_MAX - 5, 1, true])]
    public function itReportsExhaustedCountersAsLimits(int $revision, int $transactions, bool $existing): void
    {
        $rows = $existing ? [$this->project($this->claim->project)] : [];
        $this->seal(['qmx-ledger-v2', $this->state->generation, $revision, $transactions, 0, \count($rows), 0, 0], ...$rows);
        $this->reject(RootRefusal::Limit);
    }

    #[Test]
    public function itRefusesANewProjectAtThePhysicalDirectoryLimit(): void
    {
        $rows = [];
        for ($i = 0; $i < 1024; ++$i) {
            $rows[] = $this->project(\sprintf('%064x', $i));
        }
        $this->seal(['qmx-ledger-v2', $this->state->generation, 4096, 1024, 0, 1024, 0, 0], ...$rows);
        $this->reject(RootRefusal::Limit);
    }

    #[Test]
    #[TestWith([-1])]
    #[TestWith([0])]
    #[TestWith([PayloadIdentity::MAX_BYTES + 1])]
    public function itRejectsAnInvalidMaximumAsACallerError(int $maximum): void
    {
        $this->reject(null, $maximum);
    }

    /** @return list<int|string> */
    private function project(string $key): array
    {
        $path = $this->root . '/' . $key;
        mkdir($path, 0700);
        $inode = fileinode($path);
        self::assertIsInt($inode);

        return ['P', $key, $inode];
    }

    /** @param list<mixed> ...$rows */
    private function seal(array ...$rows): void
    {
        $body = '';
        foreach ($rows as $row) {
            $body .= json_encode($row, \JSON_THROW_ON_ERROR) . "\n";
        }
        file_put_contents($this->root . '/ledger', $body . '["end","' . hash('sha256', $body) . '"]' . "\n");
    }

    private function reject(?RootRefusal $expected, int $maximum = 1): void
    {
        $before = $this->image();
        $session = RegistrationSession::pending($this->parent, $this->working);
        try {
            $session->begin($this->claim, $maximum, 0);
            self::fail('Unexpected registration');
        } catch (RootFailure $failure) {
            self::assertSame($expected, $failure->reason);
        } catch (InvalidArgumentException $failure) {
            self::assertNull($expected, $failure->getMessage());
        }
        self::assertFalse($session->cleanupFailed());
        self::assertSame($before, $this->image());
        foreach (['writers', 'catalog'] as $name) {
            $handle = fopen($this->root . '/' . $name, 're');
            self::assertIsResource($handle);
            try {
                self::assertTrue(flock($handle, \LOCK_EX | \LOCK_NB), $name);
            } finally {
                fclose($handle);
            }
        }
    }

    /** @return array<string, array<mixed>> */
    private function image(): array
    {
        clearstatcache(true);
        $image = [];
        foreach ($this->entries() as $path => $_) {
            $stat = lstat($path);
            self::assertIsArray($stat);
            $image[$path] = [$stat['dev'], $stat['ino'], $stat['mode'], $stat['nlink'], is_file($path) ? file_get_contents($path) : null];
        }
        ksort($image);

        return $image;
    }

    /** @return RecursiveIteratorIterator<RecursiveDirectoryIterator> */
    private function entries(): RecursiveIteratorIterator
    {
        $entries = new RecursiveDirectoryIterator($this->parent->value(), FilesystemIterator::SKIP_DOTS);

        return new RecursiveIteratorIterator($entries, RecursiveIteratorIterator::CHILD_FIRST);
    }
}
