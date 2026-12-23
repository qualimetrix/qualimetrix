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
use Qualimetrix\Infrastructure\Cache\Snapshot\Catalog\CatalogCheck;
use Qualimetrix\Infrastructure\Cache\Snapshot\Catalog\CatalogObservation;
use Qualimetrix\Infrastructure\Cache\Snapshot\Catalog\ProjectCheck;
use Qualimetrix\Infrastructure\Cache\Snapshot\Catalog\ProjectContents;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\PublicationLease;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootFailure;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootRefusal;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\SnapshotRoot;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

#[CoversClass(SnapshotRoot::class)]
#[CoversClass(CatalogCheck::class)]
#[CoversClass(CatalogObservation::class)]
#[CoversClass(ProjectCheck::class)]
#[CoversClass(ProjectContents::class)]
final class CatalogObservationTest extends TestCase
{
    private const string PROJECT = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string SNAPSHOT = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const string STAGE = '.qmx-00000000000a';

    private string $parent;
    private string $root;
    private string $project;
    private string $generation;

    protected function setUp(): void
    {
        if (!\function_exists('posix_geteuid')) {
            self::markTestSkipped('Requires native effective uid.');
        }
        $this->parent = realpath(sys_get_temp_dir()) . '/qmx-catalog-' . bin2hex(random_bytes(12));
        mkdir($this->parent, 0700);
        $this->root = $this->parent . '/qmx-history-v1';
        $this->project = $this->root . '/' . self::PROJECT;
        $this->generation = $this->pending()->initialize(0)->generation;
    }

    protected function tearDown(): void
    {
        if (isset($this->parent)) {
            foreach (array_keys($this->image()) as $path) {
                if (is_link($path) || !is_dir($path)) {
                    unlink($path);
                } else {
                    rmdir($path);
                }
            }
            rmdir($this->parent);
        }
    }

    /** @return array<string, array<mixed>> */
    private function image(): array
    {
        clearstatcache(true);
        $image = [];
        $entries = new RecursiveDirectoryIterator($this->parent, FilesystemIterator::SKIP_DOTS);
        foreach (new RecursiveIteratorIterator($entries, RecursiveIteratorIterator::CHILD_FIRST) as $path => $_) {
            $stat = lstat($path);
            self::assertIsArray($stat);
            $image[$path] = [
                $stat['ino'], $stat['mode'], $stat['nlink'],
                is_link($path) ? readlink($path) : (is_file($path) ? file_get_contents($path) : null),
            ];
        }

        return $image;
    }

    private function pending(): SnapshotRoot
    {
        return SnapshotRoot::pending(AbsolutePath::fromString($this->parent), AbsolutePath::fromString((string) getcwd()));
    }

    private static function put(string $path, string $bytes): int
    {
        file_put_contents($path, $bytes);
        chmod($path, 0600);
        $inode = fileinode($path);
        self::assertIsInt($inode);

        return $inode;
    }

    /** @param list<mixed> ...$rows */
    private function seal(array ...$rows): void
    {
        $body = '';
        foreach ($rows as $row) {
            $body .= json_encode($row, \JSON_THROW_ON_ERROR) . "\n";
        }
        self::put($this->root . '/ledger', $body . '["end","' . hash('sha256', $body) . '"]' . "\n");
    }

    /** @return list<mixed> */
    private function header(int $projects, int $records, int $reservations): array
    {
        return ['qmx-ledger-v2', $this->generation, 20, 10, 5, $projects, $records, $reservations];
    }

    /** @return list<mixed> */
    private static function publication(string $tag, int $inode, string $category = 'automatic', ?string $pin = null): array
    {
        $digest = str_repeat('d', 64);

        return [
            $tag, self::PROJECT, 5, $inode, $category, 4, 3,
            $digest, $digest, $digest, self::SNAPSHOT, $digest, $digest, 1, 2, 1, $pin,
        ];
    }

    private function populate(string $stage = 'xy', string $category = 'automatic'): void
    {
        mkdir($this->project, 0700);
        $record = self::put($this->project . '/' . self::SNAPSHOT, 'data');
        $reservation = self::put($this->project . '/' . self::STAGE, $stage);
        $this->seal(
            $this->header(1, 1, 1),
            ['P', self::PROJECT, fileinode($this->project)],
            self::publication('C', $record, $category, $category === 'pin' ? '../ledger' : null),
            ['R', 10, self::PROJECT, 'automatic', 4, null, $reservation, 'bound'],
        );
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

    private static function refuses(callable $action, RootRefusal $reason): void
    {
        try {
            $action();
            self::fail('Expected ' . $reason->name);
        } catch (RootFailure $failure) {
            self::assertSame($reason, $failure->reason);
        }
    }

    private function reject(RootRefusal $reason): void
    {
        $before = $this->image();
        $operation = $this->pending();
        self::refuses(static fn() => $operation->observeCatalog(0), $reason);
        self::assertFalse($operation->completed());
        self::assertFalse($operation->cleanupFailed());
        self::assertSame($before, $this->image());
        $this->assertReleased();
    }

    #[Test]
    #[TestWith(['automatic', ''])]
    #[TestWith(['explicit', 'xy'])]
    #[TestWith(['pin', 'abcd'])]
    public function itReturnsTheBoundInventoryOnceWithoutChangingIt(string $category, string $stage): void
    {
        $this->populate($stage, $category);
        $before = $this->image();
        $operation = $this->pending();
        $inventory = $operation->observeCatalog(0)->inventory;
        self::assertTrue($operation->completed());
        self::assertFalse($operation->cleanupFailed());
        self::assertSame($this->generation, $inventory->header->generation);
        self::assertSame(20, $inventory->header->revision);
        self::assertSame(fileinode($this->project), $inventory->projects[0]->inode);
        self::assertSame($category, $inventory->records[0]->claim->category);
        self::assertSame(self::SNAPSHOT, $inventory->records[0]->payload->snapshot);
        self::assertSame(self::STAGE, $inventory->reservations[0]->leaf);
        self::assertSame(4, $inventory->reservations[0]->maximum);
        self::assertSame($before, $this->image());
        $this->assertReleased();
        $this->expectException(LogicException::class);
        $operation->observeCatalog(0);
    }

    #[Test]
    public function itPreservesHistoricalFloorsAndDistinctNumericLookingProjectNames(): void
    {
        self::assertSame(0, $this->pending()->observeCatalog(0)->inventory->header->revision);
        $this->seal($this->header(0, 0, 0));
        $header = $this->pending()->observeCatalog(0)->inventory->header;
        self::assertSame([20, 10, 5], [$header->revision, $header->transactions, $header->orders]);
        $first = '0e' . str_repeat('1', 62);
        $second = '0e' . str_repeat('2', 62);
        foreach ([$second, $first] as $key) {
            mkdir($this->root . '/' . $key, 0700);
        }
        $this->seal(
            $this->header(2, 0, 0),
            ['P', $first, fileinode($this->root . '/' . $first)],
            ['P', $second, fileinode($this->root . '/' . $second)],
        );
        self::assertSame([$first, $second], array_column($this->pending()->observeCatalog(0)->inventory->projects, 'key'));
        self::put($this->root . '/' . $second . '/extra', '');
        $this->reject(RootRefusal::Unsafe);
        self::put($this->root . '/' . $second . '/another', '');
        $this->reject(RootRefusal::Limit);
    }

    #[Test]
    public function itRequiresAnActiveBoundRootAndAValidLedgerOfTheSameGeneration(): void
    {
        $marker = $this->root . '/state';
        $active = (string) file_get_contents($marker);
        $lines = explode("\n", $active);
        foreach (['frozen' => RootRefusal::Frozen, 'active' => RootRefusal::Invalid] as $variant => $reason) {
            $lines[1] = $variant;
            if ($variant === 'active') {
                [$lines[4], $lines[5]] = [$lines[5], $lines[4]];
            }
            $body = implode("\n", \array_slice($lines, 0, 6)) . "\n";
            self::put($marker, $body . hash('sha256', $body) . "\n");
            $this->reject($reason);
        }
        self::put($marker, $active);
        $ledger = $this->root . '/ledger';
        file_put_contents($ledger, "extra\n", \FILE_APPEND);
        $this->reject(RootRefusal::Invalid);
        $this->generation[0] = $this->generation[0] === 'a' ? 'b' : 'a';
        $this->seal($this->header(0, 0, 0));
        $this->reject(RootRefusal::Invalid);
        unlink($ledger);
        $this->reject(RootRefusal::Incomplete);
        rename($this->root, $this->parent . '/saved');
        self::refuses(fn() => $this->pending()->observeCatalog(0), RootRefusal::Absent);
        self::assertDirectoryDoesNotExist($this->root);
    }

    #[Test]
    #[TestWith(['missing project'])]
    #[TestWith(['extra project'])]
    #[TestWith(['root residue'])]
    #[TestWith(['project case'])]
    #[TestWith(['project mode'])]
    #[TestWith(['missing record'])]
    #[TestWith(['missing stage'])]
    #[TestWith(['extra child'])]
    #[TestWith(['record case'])]
    #[TestWith(['stage case'])]
    #[TestWith(['digest as name'])]
    #[TestWith(['short record'])]
    #[TestWith(['long record'])]
    #[TestWith(['long stage'])]
    public function itRejectsStableNameAndExtentMismatches(string $change): void
    {
        $this->populate();
        $record = $this->project . '/' . self::SNAPSHOT;
        $stage = $this->project . '/' . self::STAGE;
        match ($change) {
            'missing project' => rename($this->project, $this->parent . '/saved'),
            'extra project' => mkdir($this->root . '/' . str_repeat('c', 64), 0700),
            'root residue' => self::put($this->root . '/.qmx-ffffffffffff', ''),
            'project case' => rename($this->project, $this->root . '/' . strtoupper(self::PROJECT)),
            'project mode' => chmod($this->project, 0750),
            'missing record' => unlink($record),
            'missing stage' => unlink($stage),
            'extra child' => self::put($this->project . '/extra', ''),
            'record case' => rename($record, $this->project . '/' . strtoupper(self::SNAPSHOT)),
            'stage case' => rename($stage, $this->project . '/' . strtoupper(self::STAGE)),
            'digest as name' => rename($record, $this->project . '/' . str_repeat('d', 64)),
            'short record' => self::put($record, 'abc'),
            'long record' => self::put($record, 'abcde'),
            'long stage' => self::put($stage, 'abcde'),
            default => throw new LogicException(),
        };
        $this->reject(RootRefusal::Unsafe);
    }

    #[Test]
    #[TestWith([self::SNAPSHOT])]
    #[TestWith([self::STAGE])]
    public function itChecksModeLinksAndIdentityEvenForIdenticalBytes(string $leaf): void
    {
        $path = $this->project . '/' . $leaf;
        $saved = $this->parent . '/saved';
        $this->populate();
        chmod($path, 0640);
        $this->reject(RootRefusal::Unsafe);
        chmod($path, 0600);
        link($path, $saved);
        $this->reject(RootRefusal::Unsafe);
        unlink($path);
        symlink($saved, $path);
        $this->reject(RootRefusal::Unsafe);
        unlink($path);
        self::put($path, (string) file_get_contents($saved));
        $this->reject(RootRefusal::Unsafe);
    }

    #[Test]
    public function itBindsTheProjectEvenWhenBothOriginalFilesRemain(): void
    {
        $this->populate();
        $saved = $this->parent . '/saved';
        rename($this->project, $saved);
        symlink($saved, $this->project);
        $this->reject(RootRefusal::Unsafe);
        unlink($this->project);
        mkdir($this->project, 0700);
        foreach ([self::SNAPSHOT, self::STAGE] as $leaf) {
            rename($saved . '/' . $leaf, $this->project . '/' . $leaf);
        }
        $this->reject(RootRefusal::Unsafe);
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function itNeverInfersAbandonmentFromMissingNames(bool $boundProject): void
    {
        if ($boundProject) {
            mkdir($this->project, 0700);
        }
        $this->seal(
            $this->header(1, 0, 1),
            ['P', self::PROJECT, $boundProject ? fileinode($this->project) : null],
            ['R', 10, self::PROJECT, 'automatic', 4, null, null, 'reserved'],
        );
        $this->reject(RootRefusal::Incomplete);
        if (!$boundProject) {
            mkdir($this->project, 0700);
        }
        self::put($this->project . '/' . self::STAGE, 'data');
        $this->reject(RootRefusal::Incomplete);
    }

    #[Test]
    #[TestWith(['before'])]
    #[TestWith(['files'])]
    #[TestWith(['directories'])]
    public function itRefusesEveryPhaseOfUnfinishedWork(string $phase): void
    {
        $empty = str_repeat('1', 64);
        mkdir($this->root . '/' . $empty, 0700);
        mkdir($this->project, 0700);
        $pending = $phase === 'before';
        $inode = self::put($this->project . '/' . ($pending ? self::STAGE : self::SNAPSHOT), 'data');
        $header = $this->header(2, (int) !$pending, (int) $pending);
        $header[] = [$phase, self::PROJECT, 5, 0, 1];
        $rows = [
            $header,
            ['P', $empty, fileinode($this->root . '/' . $empty)],
            ['P', self::PROJECT, fileinode($this->project)],
        ];
        if ($pending) {
            $rows[] = ['R', 10, self::PROJECT, 'automatic', 4, null, $inode, 'attempting'];
        }
        $rows[] = self::publication($pending ? 'I' : 'C', $inode);
        $rows[] = ['D', $empty];
        $this->seal(...$rows);
        $this->reject(RootRefusal::Incomplete);
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function itKeepsExistingAdmissionInitialOnly(bool $populated): void
    {
        $writer = $this->pending();
        $writer->enterWriter(0);
        try {
            if ($populated) {
                $this->populate();
            } else {
                $this->seal($this->header(0, 0, 0));
            }
            $reason = $populated ? RootRefusal::Unsafe : RootRefusal::Invalid;
            self::refuses($writer->assertActive(...), $reason);
        } finally {
            $writer->release();
        }
        self::assertSame(20, $this->pending()->observeCatalog(0)->inventory->header->revision);
        self::refuses(fn() => $this->pending()->initialize(0), $reason);
        self::refuses(fn() => $this->pending()->enterWriter(0), $reason);
        self::refuses(fn() => $this->pending()->enterExclusive(0), $reason);
        $lease = PublicationLease::pending(AbsolutePath::fromString($this->parent), AbsolutePath::fromString((string) getcwd()));
        self::refuses(static fn() => $lease->enter(0), $reason);
        $this->assertReleased();
    }
}
