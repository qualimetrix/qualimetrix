<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Cache\Unit\Snapshot;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\SnapshotHistory;
use Qualimetrix\Analysis\Snapshot\Format\Publication;
use Qualimetrix\Analysis\Snapshot\Retention\HistoryCategory;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Cache\Contract\SnapshotLocation;
use Qualimetrix\Infrastructure\Cache\Snapshot\ProjectFiles;
use Qualimetrix\Infrastructure\Cache\Snapshot\SnapshotRoot;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(SnapshotLocation::class)]
#[CoversClass(SnapshotRoot::class)]
final class SnapshotLocationTest extends TestCase
{
    private const int NOW = 1_800_000_000;

    private string $base;
    private string $cache;

    protected function setUp(): void
    {
        $this->base = realpath(sys_get_temp_dir()) . '/qmx-history-clear-' . bin2hex(random_bytes(12));
        $this->cache = $this->base . '/cache';
        mkdir($this->base, 0700);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->base);
    }

    #[Test]
    public function itClearsEachManagedHistoryWithoutTheOriginalCheckoutAndKeepsPinsAndLocks(): void
    {
        $projects = [];
        foreach (['one', 'two'] as $name) {
            $files = $this->project($name);
            $directory = $this->cache . '/snapshots/' . $files->projectKey();
            $this->publish($files, HistoryCategory::Automatic);
            $this->publish($files, HistoryCategory::Explicit);
            $pin = $this->publish($files, HistoryCategory::Pin);
            touch($directory . '/.qmx-0123456789ab', 1);
            touch($directory . '/.qmx-0123456789ac', self::NOW);
            file_put_contents($directory . '/keep.txt', 'foreign');
            $projects[$directory] = [$files, $pin, fileinode($directory . '/.lock')];
            rmdir($this->base . '/' . $name);
        }
        $unknown = $this->cache . '/snapshots/other';
        mkdir($unknown, 0700);
        touch($unknown . '/.qmx-0123456789ab', 1);
        $empty = $this->cache . '/snapshots/' . str_repeat('f', 64);
        mkdir($empty, 0700);
        file_put_contents($this->cache . '/unrelated', 'preserve');

        $clear = SnapshotLocation::prepareClear($this->cache);
        self::assertTrue($clear->clear(self::NOW)->complete);
        self::assertTrue($clear->clear(self::NOW)->complete);
        foreach ($projects as $directory => [$files, $pin, $inode]) {
            self::assertSame([3], array_keys($files->inventory()));
            self::assertSame($pin->suffix(), $files->inventory()[3]['suffix']);
            self::assertSame($inode, fileinode($directory . '/.lock'));
            self::assertFileDoesNotExist($directory . '/.qmx-0123456789ab');
            self::assertFileExists($directory . '/.qmx-0123456789ac');
            self::assertSame('foreign', file_get_contents($directory . '/keep.txt'));
        }
        self::assertFileExists($unknown . '/.qmx-0123456789ab');
        self::assertSame(['.', '..'], scandir($empty));
        self::assertSame('preserve', file_get_contents($this->cache . '/unrelated'));
    }

    #[Test]
    public function itAgesOnlyTheActiveProjectAndLeavesOtherProjectsForExplicitClear(): void
    {
        $active = $this->project('active');
        $other = $this->project('other');
        $this->publish($active, HistoryCategory::Automatic);
        $this->publish($other, HistoryCategory::Explicit);
        $link = $this->cache . '/snapshots/' . str_repeat('c', 64);
        symlink($this->base . '/active', $link);
        self::assertSame(1, (new SnapshotHistory($active))->age(self::NOW)['removed']);
        self::assertCount(1, $other->inventory());
        $result = SnapshotLocation::prepareClear($this->cache)->clear(self::NOW);
        self::assertFalse($result->complete);
        self::assertNotNull($result->reason);
        self::assertSame([], $other->inventory());
        self::assertTrue(is_link($link));
        self::assertSame(['.', '..'], scandir($this->base . '/active'));
    }

    #[Test]
    public function itReportsSkippedDescriptorsAndProtectsPinsRenamedToExplicit(): void
    {
        $files = $this->project('one');
        $pin = $this->publish($files, HistoryCategory::Pin);
        $path = $this->cache . '/snapshots/' . $files->projectKey() . '/1-' . $pin->suffix();
        $renamed = str_replace('-Pin-', '-Explicit-', $path);
        rename($path, $renamed);
        $result = SnapshotLocation::prepareClear($this->cache)->clear(self::NOW);
        self::assertFalse($result->complete);
        self::assertSame(1, $result->remaining);
        self::assertFileExists($renamed);
    }

    #[Test]
    public function itCannotStartAWriterBySupplyingAnEnumeratedKey(): void
    {
        $files = new ProjectFiles(AbsolutePath::fromString($this->base), AbsolutePath::fromString($this->cache), hash('sha256', 'other'));
        try {
            $files->beginImage();
            self::fail('Created a stage for an enumerated project.');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('Cannot publish', $error->getMessage());
        }
        self::assertDirectoryDoesNotExist($this->cache);
    }

    #[Test]
    public function itRefusesAnIndirectSnapshotRootBeforeStartingClear(): void
    {
        mkdir($this->cache, 0700);
        symlink($this->base, $this->cache . '/snapshots');
        $this->expectException(RuntimeException::class);
        SnapshotLocation::prepareClear($this->cache);
    }

    private function project(string $name): ProjectFiles
    {
        mkdir($this->base . '/' . $name, 0700);

        return new ProjectFiles(AbsolutePath::fromString($this->base . '/' . $name), AbsolutePath::fromString($this->cache));
    }

    private function publish(ProjectFiles $files, HistoryCategory $category): Publication
    {
        $scope = hash('sha256', 'scope');
        $publication = new Publication(
            $files->projectKey(),
            $scope,
            hash('sha256', 'old build'),
            Publication::newId(1, $scope, 'roster'),
            1,
            $category,
            $category === HistoryCategory::Pin ? 'keep' : null,
        );
        // A legacy descriptor must remain maintainable without a SQLite driver.
        $directory = $this->cache . '/snapshots/' . $files->projectKey();
        if (!is_dir($directory)) {
            mkdir($directory, 0700, true);
            touch($directory . '/.lock');
        }
        $order = \count($files->inventory()) + 1;
        $body = "body\n";
        file_put_contents($directory . '/' . $order . '-' . $publication->suffix(), $body . $publication->terminal(hash('sha256', $body)));

        return $publication;
    }
}
