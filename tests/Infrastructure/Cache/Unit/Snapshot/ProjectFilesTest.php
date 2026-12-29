<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Cache\Unit\Snapshot;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Core\FileTarget\Publication\StagedReplacement;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Cache\Snapshot\Catalog;
use Qualimetrix\Infrastructure\Cache\Snapshot\PendingFile;
use Qualimetrix\Infrastructure\Cache\Snapshot\ProjectDirectory;
use Qualimetrix\Infrastructure\Cache\Snapshot\ProjectFiles;
use Qualimetrix\Infrastructure\Cache\Snapshot\SnapshotInput;
use Qualimetrix\Subprocess\ChildProcess;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

require_once \dirname(__DIR__, 5) . '/scripts/subprocess/ChildProcess.php';

#[CoversClass(ProjectFiles::class)]
#[CoversClass(ProjectDirectory::class)]
#[CoversClass(PendingFile::class)]
#[CoversClass(Catalog::class)]
#[CoversClass(SnapshotInput::class)]
final class ProjectFilesTest extends TestCase
{
    private const string ID = '2026-03-24T11-09Z-0123456789ab-0123456789abcdef0123456789abcdef';

    private string $base;
    private string $directory;
    private ProjectFiles $files;

    protected function setUp(): void
    {
        $this->base = realpath(sys_get_temp_dir()) . '/qmx-snapshot-' . bin2hex(random_bytes(6));
        mkdir($this->base . '/project', 0700, true);
        $this->files = $this->storage($this->base . '/cache');
        $this->directory = $this->base . '/cache/snapshots/' . hash('sha256', $this->base . '/project');
    }

    protected function tearDown(): void
    {
        $entries = new RecursiveDirectoryIterator($this->base, FilesystemIterator::SKIP_DOTS);
        foreach (new RecursiveIteratorIterator($entries, RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
            if ($entry->isLink() || !$entry->isDir()) {
                unlink($entry->getPathname());
            } else {
                rmdir($entry->getPathname());
            }
        }
        rmdir($this->base);
    }

    #[Test]
    public function itRechecksADirectoryCreatedDuringTheAbsenceProof(): void
    {
        $script = <<<'PHP'
            namespace Qualimetrix\Infrastructure\Cache\Snapshot {
                function lstat($path) {
                    $stat = \lstat($path);
                    if ($stat === false && basename($path) === 'history') {
                        mkdir($path, 0700);
                        if ($GLOBALS['unsafe']) {
                            chmod($path, 0777);
                        }
                    }
                    return $stat;
                }
                function file_exists($path) {
                    if (basename($path) === 'intermediate' && !\file_exists($path)) {
                        mkdir($path, 0700);
                        return false;
                    }
                    return \file_exists($path);
                }
            }
            namespace {
                use Qualimetrix\Core\Path\AbsolutePath;
                use Qualimetrix\Infrastructure\Cache\Snapshot\SnapshotRoot;
                require $argv[1];
                foreach (['history', 'intermediate/leaf', 'unsafe/history'] as $name) {
                    $unsafe = str_starts_with($name, 'unsafe');
                    try {
                        $answers[] = SnapshotRoot::directory(AbsolutePath::fromString($argv[2] . '/' . $name), true);
                    } catch (RuntimeException) {
                        $answers[] = false;
                    }
                }
                echo json_encode($answers, JSON_THROW_ON_ERROR);
            }
            PHP;
        mkdir($this->base . '/unsafe', 0700);
        $result = ChildProcess::run([\PHP_BINARY, '-r', $script, \dirname(__DIR__, 5) . '/vendor/autoload.php', $this->base]);
        self::assertSame(0, $result['exitCode'], $result['stderr']);
        self::assertSame('', $result['stderr']);
        self::assertSame([true, true, false], json_decode($result['stdout'], true, flags: \JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function itRequiresPositiveEvidenceBeforeIgnoringARacingRemovalDuringProtection(): void
    {
        $this->publish(self::suffix());
        $script = <<<'PHP'
            namespace Qualimetrix\Infrastructure\Cache\Snapshot {
                function scandir($path, $sorting) {
                    if ($GLOBALS['fault'] === 'listing') {
                        trigger_error('listing incomplete', E_USER_WARNING);
                    }
                    return \scandir($path, $sorting);
                }
                function lstat($path) {
                    if ($GLOBALS['fault'] === 'ancestor' && basename($path) === 'snapshots') {
                        return false;
                    }
                    if ($GLOBALS['fault'] === 'project' && $path === $GLOBALS['argv'][3]) {
                        return false;
                    }
                    if ($GLOBALS['fault'] === 'published' && str_ends_with($path, '.qmx')) {
                        return false;
                    }
                    if (basename($path) === '.qmx-123456abcdef') {
                        if ($GLOBALS['fault'] === 'gone') {
                            unlink($path);
                        }
                        if ($GLOBALS['fault'] === 'denied') {
                            return false;
                        }
                        if ($GLOBALS['fault'] === 'warning') {
                            trigger_error('incomplete stat', E_USER_WARNING);
                        }
                    }
                    return \lstat($path);
                }
            }
            namespace {
                use Qualimetrix\Core\Path\AbsolutePath;
                use Qualimetrix\Infrastructure\Cache\Snapshot\ProjectFiles;
                require $argv[1];
                $files = new ProjectFiles(AbsolutePath::fromString($argv[2] . '/project'), AbsolutePath::fromString($argv[2] . '/cache'));
                $temp = $argv[3] . '/.qmx-123456abcdef';
                file_put_contents($temp, '');
                foreach (['ancestor', 'project', 'published', 'listing', 'denied', 'warning', 'gone', 'ok'] as $fault) {
                    $seen = [];
                    try {
                        $files->protect(static function ($identity) use (&$seen) {
                            $seen[] = $identity->inode;
                        });
                        $result[$fault] = count($seen);
                    } catch (RuntimeException) {
                        $result[$fault] = 'refused';
                    }
                }
                echo json_encode($result, JSON_THROW_ON_ERROR);
            }
            PHP;
        $result = ChildProcess::run([\PHP_BINARY, '-r', $script, \dirname(__DIR__, 5) . '/vendor/autoload.php', $this->base, $this->directory]);
        self::assertSame(0, $result['exitCode'], $result['stderr']);
        self::assertSame('', $result['stderr']);
        self::assertSame(
            [
                'ancestor' => 'refused', 'project' => 'refused', 'published' => 'refused',
                'listing' => 'refused', 'denied' => 'refused', 'warning' => 'refused', 'gone' => 2, 'ok' => 2,
            ],
            json_decode($result['stdout'], true, flags: \JSON_THROW_ON_ERROR),
        );
    }

    #[Test]
    #[TestWith(['cache', 0600])]
    #[TestWith(['cache/snapshots', 0600])]
    #[TestWith(['cache/snapshots', 0000])]
    #[TestWith(['project', 0300])]
    #[TestWith(['project', 0755])]
    public function itRefusesProtectionWhenExistingNamesCannotBeInspected(string $component, int $mode): void
    {
        if (\function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('Directory permissions do not refuse root.');
        }
        $this->publish(self::suffix());
        $path = $component === 'project' ? $this->directory : $this->base . '/' . $component;
        chmod($path, $mode);
        try {
            $this->expectException(RuntimeException::class);
            $this->files->protect(static function (): void {});
        } finally {
            chmod($path, 0700);
        }
    }

    #[Test]
    public function itAcceptsProvenAbsenceWithoutCreatingTheCacheHierarchy(): void
    {
        $files = $this->storage($this->base . '/missing/cache');
        $files->protect(static function (): void {
            self::fail('Unexpected file in a missing directory');
        });
        self::assertDirectoryDoesNotExist($this->base . '/missing');
    }

    #[Test]
    #[RequiresPhpExtension('sqlite3')]
    public function itCapturesTheDefaultRootForTheInvocation(): void
    {
        $xdg = $this->base . '/xdg-cache';
        mkdir($xdg, 0700);
        $old = getenv('XDG_CACHE_HOME');
        $env = $_ENV['XDG_CACHE_HOME'] ?? null;
        $server = $_SERVER['XDG_CACHE_HOME'] ?? null;
        try {
            putenv('XDG_CACHE_HOME=' . $xdg);
            $_ENV['XDG_CACHE_HOME'] = $_SERVER['XDG_CACHE_HOME'] = $xdg;
            $this->files = new ProjectFiles(AbsolutePath::fromString($this->base . '/project'), null);
        } finally {
            putenv($old === false ? 'XDG_CACHE_HOME' : 'XDG_CACHE_HOME=' . $old);
            unset($_ENV['XDG_CACHE_HOME'], $_SERVER['XDG_CACHE_HOME']);
            if ($env !== null) {
                $_ENV['XDG_CACHE_HOME'] = $env;
            }
            if ($server !== null) {
                $_SERVER['XDG_CACHE_HOME'] = $server;
            }
        }
        $this->files->beginImage()->discard();
        self::assertDirectoryExists($xdg . '/qmx/snapshots/' . $this->files->projectKey());
        self::assertSame(hash('sha256', $this->base . '/project'), $this->files->projectKey());
    }

    #[Test]
    public function itRejectsAReplacementBetweenSelectionAndOpen(): void
    {
        $this->publish(self::suffix());
        $catalog = Catalog::scan(AbsolutePath::fromString($this->directory), self::ID);
        $path = $this->directory . '/1-' . self::suffix();
        rename($path, $path . '.previous');
        file_put_contents($path, "other\n");
        $this->expectException(RuntimeException::class);
        $catalog->openImage();
    }

    #[Test]
    public function itRejectsAnUnrecognisedSuffixBeforeLockCreation(): void
    {
        try {
            $this->publish('../' . self::suffix());
            self::fail('Accepted a non-literal name');
        } catch (RuntimeException) {
            self::assertSame(['.', '..'], scandir($this->directory));
        }
    }

    #[Test]
    public function itHoldsTheSelectedInodeWithoutHoldingTheLockDuringConsumption(): void
    {
        $large = str_repeat('x', 65_535) . "\n";
        $pending = $this->stage();
        try {
            $pending->publish(["one\n", "two\n", $large, "three\n", "four\n"], self::suffix(), static function (): void {});
        } finally {
            $pending->discard();
        }
        $path = $this->directory . '/1-' . self::suffix();
        self::assertSame(0600, fileperms($path) & 0777);
        self::assertSame(0700, fileperms($this->directory) & 0777);
        $held = $this->files->hold(self::ID);
        $lock = fopen($this->directory . '/.lock', 'r');
        self::assertIsResource($lock);
        self::assertTrue(flock($lock, \LOCK_EX | \LOCK_NB));
        fclose($lock);
        unlink($path);
        file_put_contents($path, "other\n");
        $streams = array_filter(get_resources('stream'), static fn($stream): bool => (stream_get_meta_data($stream)['uri'] ?? null) === $path);
        self::assertCount(1, $streams);
        $handle = reset($streams);
        self::assertIsResource($handle);
        self::assertSame("one\ntwo\n" . $large . "three\nfour\n", stream_get_contents($handle));
        unset($held);
        self::assertFalse(\is_resource($handle));
    }

    #[Test]
    public function itOrdersAtPublicationAndRejectsDuplicateIdsAcrossCategories(): void
    {
        $first = $this->stage();
        $second = self::suffix() . '.foreign';
        file_put_contents($this->directory . '/999-' . $second, '');
        try {
            $this->publish(self::suffix());
            $inode = fileinode($this->directory . '/.lock');
            $other = substr(self::suffix(), 0, -5) . '0.qmx';
            $first->publish([], $other, static function (): void {});
            self::assertFileExists($this->directory . '/2-' . $other);
            self::assertSame($inode, fileinode($this->directory . '/.lock'));
        } finally {
            $first->discard();
        }
        try {
            $this->publish(str_replace('Explicit', 'Pin', self::suffix()));
            self::fail('Duplicate ID published');
        } catch (RuntimeException) {
            self::assertSame("data\n", file_get_contents($this->directory . '/1-' . self::suffix()));
            self::assertCount(6, (array) scandir($this->directory));
        }
    }

    #[Test]
    #[TestWith(['root'])]
    #[TestWith(['lock'])]
    public function itDoesNotCreateStorageOnRead(string $missing): void
    {
        if ($missing === 'lock') {
            mkdir($this->directory, 0700, true);
            file_put_contents($this->directory . '/1-' . self::suffix(), "data\n");
        }
        try {
            $this->files->hold(self::ID);
            self::fail('Read without lock succeeded');
        } catch (RuntimeException) {
            self::assertFileDoesNotExist($this->directory . '/.lock');
            if ($missing === 'root') {
                self::assertDirectoryDoesNotExist($this->base . '/cache');
            }
        }
    }

    #[Test]
    #[RequiresPhpExtension('sqlite3')]
    #[TestWith(['alias/cache', false])]
    #[TestWith(['alias/cache', true])]
    #[TestWith(['alias', true])]
    public function itSharesOneHistoryBetweenALinkedRootAndItsPhysicalSpelling(string $root, bool $exists): void
    {
        $physical = $this->base . '/' . str_replace('alias', 'outside', $root);
        mkdir($exists ? $physical : $this->base . '/outside', 0700, true);
        symlink($this->base . '/outside', $this->base . '/alias');
        $linked = $this->storage($this->base . '/' . $root);
        self::assertSame([], $linked->inventory());
        $linked->beginImage()->discard();
        self::assertSame(['.', '..'], scandir($physical . '/snapshots/' . $linked->projectKey()));
        touch($physical . '/snapshots/' . $linked->projectKey() . '/history');
        foreach ([$linked, $this->storage($physical)] as $files) {
            $protected = 0;
            $files->protect(static function () use (&$protected): void {
                ++$protected;
            });
            self::assertSame(1, $protected);
        }
    }

    #[Test]
    public function itRefusesALinkThatAnotherUserCanPlaceBeforeCreatingTheCacheRoot(): void
    {
        mkdir($this->base . '/outside', 0700);
        mkdir($this->base . '/open');
        chmod($this->base . '/open', 0777);
        symlink($this->base . '/outside', $this->base . '/open/alias');
        try {
            $this->storage($this->base . '/open/alias/cache')->beginImage();
            self::fail('Created cache through an untrusted link');
        } catch (RuntimeException) {
            self::assertDirectoryDoesNotExist($this->base . '/outside/cache');
        }
    }

    #[Test]
    #[TestWith(['cache'])]
    #[TestWith(['project'])]
    #[TestWith(['link'])]
    #[TestWith(['public'])]
    public function itRejectsUnsafeDirectories(string $case): void
    {
        $root = $this->base . '/cache';
        if ($case === 'cache') {
            mkdir($root);
            chmod($root, 0777);
        } elseif ($case === 'project') {
            $root = $this->base . '/project/cache';
        } elseif ($case === 'link') {
            mkdir($root, 0700);
            symlink($this->base . '/project', $root . '/snapshots');
        } else {
            mkdir($this->directory, 0700, true);
            chmod($this->directory, 0755);
        }
        $this->expectException(RuntimeException::class);
        $this->storage($root)->beginImage();
    }

    #[Test]
    #[TestWith(['link'])]
    #[TestWith(['lock'])]
    #[TestWith(['directory'])]
    #[TestWith(['duplicate'])]
    #[TestWith(['order'])]
    #[TestWith(['prefix'])]
    public function itRefusesAmbiguousOrIndirectSelection(string $case): void
    {
        $this->publish(self::suffix());
        $path = $this->directory . '/1-' . self::suffix();
        if ($case === 'link' || $case === 'lock') {
            $entry = $case === 'lock' ? $this->directory . '/.lock' : $path;
            rename($entry, $entry . '.real');
            symlink($entry . '.real', $entry);
        } elseif ($case === 'directory') {
            unlink($path);
            mkdir($path);
        } elseif ($case === 'duplicate') {
            link($path, $this->directory . '/2-' . self::suffix());
        } elseif ($case === 'order') {
            link($path, substr($path, 0, -5) . '0.qmx');
        }
        $this->expectException(RuntimeException::class);
        $this->files->hold($case === 'prefix' ? substr(self::ID, 0, -1) : self::ID);
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function itRejectsOverflowBeforeLink(bool $beyondMaximum): void
    {
        mkdir($this->directory, 0700, true);
        $order = \PHP_INT_MAX . ($beyondMaximum ? '0' : '');
        file_put_contents($this->directory . '/' . $order . '-' . self::suffix(), '');
        $this->expectException(RuntimeException::class);
        $this->publish(substr(self::suffix(), 0, -5) . '0.qmx');
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function itWithholdsOversizedAndUnterminatedTerminals(bool $oversized): void
    {
        $this->publish(self::suffix());
        file_put_contents($this->directory . '/1-' . self::suffix(), $oversized ? str_repeat('a', 65_536) . "\n" : 'end');
        self::assertNull($this->files->inventory()[1]['terminal']);
    }

    #[Test]
    public function itRefusesAnInventoryOverTheAggregateTerminalBudget(): void
    {
        $this->publish(self::suffix());
        $first = $this->directory . '/1-' . self::suffix();
        file_put_contents($first, str_repeat('x', 65_535) . "\n");
        for ($order = 2; $order <= 256; ++$order) {
            link($first, $this->directory . '/' . $order . '-' . substr(self::suffix(), 0, -8) . \sprintf('%04x.qmx', $order));
        }
        self::assertCount(256, $this->files->inventory());

        $this->publish(substr(self::suffix(), 0, -8) . '0000.qmx');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('16 MiB snapshot inventory');
        $this->files->inventory();
    }

    #[Test]
    public function itDiscardsOnCancellationAndNeverDeletesACommittedName(): void
    {
        $failure = new RuntimeException('cancel');
        $pending = $this->stage();
        try {
            $pending->publish([], self::suffix(), static fn() => throw $failure);
            self::fail('Cancellation ignored');
        } catch (RuntimeException $error) {
            self::assertSame($failure, $error);
        } finally {
            $pending->discard();
        }
        self::assertSame('pending', $pending->publicationState());
        self::assertSame(['.', '..', '.lock'], scandir($this->directory));
        $pending = $this->stage();
        try {
            $pending->publish(["data\n"], self::suffix(), function (): void {
                unlink($this->directory . '/.lock');
            });
            self::fail('Lost lock went unnoticed');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('lock', $error->getMessage());
        } finally {
            $pending->discard();
        }
        self::assertSame('committed', $pending->publicationState());
        self::assertSame("data\n", file_get_contents($this->directory . '/1-' . self::suffix()));
    }

    private function stage(): PendingFile
    {
        $directory = new ProjectDirectory(AbsolutePath::fromString($this->base . '/project'), AbsolutePath::fromString($this->base . '/cache'));
        $directory->check(true);

        return new PendingFile($directory, StagedReplacement::create($directory->path));
    }

    private function storage(string $cache): ProjectFiles
    {
        return new ProjectFiles(AbsolutePath::fromString($this->base . '/project'), AbsolutePath::fromString($cache));
    }

    private static function suffix(): string
    {
        return str_repeat('a', 64) . '-' . str_repeat('b', 64) . '-Explicit-' . self::ID . '.qmx';
    }

    private function publish(string $suffix): void
    {
        $pending = $this->stage();
        try {
            $pending->publish(["data\n"], $suffix, static function (): void {});
        } finally {
            $pending->discard();
        }
    }
}
