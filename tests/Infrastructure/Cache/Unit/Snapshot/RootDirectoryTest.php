<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Cache\Unit\Snapshot;

use Closure;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\DirectoryAuthority;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\DirectoryInventory;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootDirectory;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootFailure;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootRefusal;
use Qualimetrix\Subprocess\ChildProcess;

require_once \dirname(__DIR__, 5) . '/scripts/subprocess/ChildProcess.php';

#[CoversClass(RootDirectory::class)]
#[CoversClass(DirectoryAuthority::class)]
#[CoversClass(DirectoryInventory::class)]
final class RootDirectoryTest extends TestCase
{
    private string $base;
    private string $parent;
    private AbsolutePath $working;

    protected function setUp(): void
    {
        if (!\function_exists('posix_geteuid')) {
            self::markTestSkipped('Native POSIX effective uid required.');
        }
        $this->base = realpath(sys_get_temp_dir()) . '/directory-' . bin2hex(random_bytes(12));
        $this->parent = $this->base . '/cache';
        mkdir($this->parent, 0700, true);
        $cwd = getcwd();
        self::assertIsString($cwd);
        $this->working = AbsolutePath::fromString($cwd);
    }

    protected function tearDown(): void
    {
        if (isset($this->base)) {
            self::remove($this->base);
        }
    }

    #[Test]
    public function itElectsOnlyTheCreatorAndBindsBothDirectories(): void
    {
        $first = $this->inspect();
        $other = $this->inspect();
        self::assertNull($first->identity);
        self::assertSame($this->parent . '/qmx-history-v1', $first->path->value());
        $winner = $first->create(static function (): void {});
        $path = $winner->path->value();
        self::assertSame(0700, fileperms($path) & 07777);
        self::assertSame(fileinode($path), $winner->identity?->inode);
        self::assertSame([], $winner->entries());
        self::refuses(RootRefusal::Busy, static fn() => $other->create(static fn() => self::fail()));
        self::refuses(RootRefusal::Busy, static fn() => $winner->create(static fn() => self::fail()));
        rename($path, $this->base . '/saved');
        mkdir($path, 0700);
        self::refuses(RootRefusal::Unsafe, $winner->verify(...));
        $replacement = $this->inspect();
        rename($this->parent, $this->base . '/previous');
        mkdir($this->parent, 0700);
        rename($this->base . '/previous/qmx-history-v1', $path);
        self::refuses(RootRefusal::Unsafe, $replacement->verify(...));
    }

    #[Test]
    public function itDoesNotAdoptTheDirectoryThatAppearsAtTheElection(): void
    {
        $absent = $this->inspect();
        $path = $absent->path->value();
        self::refuses(RootRefusal::Busy, static fn() => $absent->create(static function () use ($path): void {
            mkdir($path, 0700);
            touch($path . '/other');
        }));
        self::assertSame(['other'], $this->inspect()->entries());
    }

    #[Test]
    public function itChecksPermissionsAndCancellationBeforeElection(): void
    {
        $directory = $this->inspect();
        $mask = umask(0100);
        try {
            self::refuses(RootRefusal::Unsafe, static fn() => $directory->create(static fn() => self::fail()));
        } finally {
            umask($mask);
        }
        // Darwin may silently clear setgid on a directory at chmod time.
        foreach (\PHP_OS_FAMILY === 'Linux' ? [02700, 0777] : [0777] as $mode) {
            chmod($this->parent, $mode);
            clearstatcache(true);
            self::assertSame($mode, fileperms($this->parent) & 07777);
            self::refuses(RootRefusal::Unsafe, static fn() => $directory->create(static fn() => self::fail()));
        }
        chmod($this->parent, 0700);
        self::refuses(RootRefusal::Cancelled, static fn() => $directory->create(static fn() => throw new RootFailure(RootRefusal::Cancelled)));
        self::assertDirectoryDoesNotExist($directory->path->value());
        $created = $directory->create(static function (): void {});
        chmod($created->path->value(), 0755);
        self::refuses(RootRefusal::Unsafe, $created->verify(...));
        self::assertSame(0755, fileperms($created->path->value()) & 07777);
    }

    #[Test]
    public function itRejectsAliasesLegacyNamesAndManagedAncestorsAtComponentBoundaries(): void
    {
        foreach (['ast-v1', 'AST-V12', '.clearing-0123456789abcdef', 'qmx-history-v1', 'qmx-snapshots'] as $name) {
            $nested = $this->base . '/' . $name . '/nested';
            mkdir($nested, 0700, true);
            self::refuses(RootRefusal::Unsafe, fn() => $this->inspect($nested));
            rename(\dirname($nested), \dirname($nested) . '-other');
            self::assertNull($this->inspect(\dirname($nested) . '-other/nested')->identity);
        }
        foreach (['QmX-History-V1', 'qmx-snapshots', 'QMX-SNAPSHOTS'] as $name) {
            touch($this->parent . '/' . $name);
            self::refuses(RootRefusal::Unsafe, fn() => $this->inspect());
            unlink($this->parent . '/' . $name);
        }
        symlink($this->parent, $this->base . '/alias');
        self::refuses(RootRefusal::Unsafe, fn() => $this->inspect($this->base . '/alias'));
        symlink($this->base . '/missing', $this->parent . '/qmx-history-v1');
        self::refuses(RootRefusal::Unsafe, fn() => $this->inspect());
    }

    #[Test]
    public function itDoesNotInventoryTheAncestorsOfTheCacheParent(): void
    {
        for ($i = 0; $i < 10_001; ++$i) {
            touch($this->base . '/unrelated-' . $i);
        }
        $names = scandir($this->base);
        self::assertIsArray($names);
        self::assertCount(10_004, $names);
        $observed = $this->inspect();
        self::assertNull($observed->identity);
        $winner = $observed->create(static function (): void {});
        self::assertEquals($winner->identity, $this->inspect()->identity);
        chmod($this->base, 0100);
        try {
            self::assertSame([], $winner->entries());
            self::assertEquals($winner->identity, $this->inspect()->identity);
        } finally {
            chmod($this->base, 0700);
        }
    }

    #[Test]
    public function itCannotPlaceTheCacheInsideTheProjectThroughACaseAlias(): void
    {
        $project = $this->base . '/project';
        mkdir($project . '/cache', 0700, true);
        chdir($project);
        try {
            $alias = AbsolutePath::fromString($this->base . '/PROJECT/cache');
            self::refuses(RootRefusal::Unsafe, static fn() => RootDirectory::inspect($alias, AbsolutePath::fromString($project)));
            self::assertNull(RootDirectory::inspect(AbsolutePath::fromString($this->parent), AbsolutePath::fromString($project))->identity);
        } finally {
            chdir($this->working->value());
        }
    }

    #[Test]
    public function itRejectsUnknownLocationsAndAChangedWorkingDirectory(): void
    {
        self::refuses(RootRefusal::Unsafe, fn() => $this->inspect($this->working->value()));
        self::refuses(RootRefusal::Unsafe, fn() => $this->inspect($this->parent . "\0suffix"));
        self::refuses(RootRefusal::Limit, fn() => $this->inspect('/' . str_repeat('a', \PHP_MAXPATHLEN - 33)));
        $observed = $this->inspect();
        chdir($this->base);
        try {
            self::refuses(RootRefusal::Unsafe, $observed->verify(...));
            self::refuses(RootRefusal::Unsafe, fn() => $this->inspect());
        } finally {
            chdir($this->working->value());
        }
    }

    #[Test]
    public function itCountsHiddenAndNumericNamesAndReturnsByteOrder(): void
    {
        $root = $this->inspect()->create(static function (): void {});
        $path = $root->path->value();
        foreach (['2', '10', '02', '.hidden', 'ledger'] as $file) {
            touch($path . '/' . $file);
        }
        self::assertSame(['.hidden', '02', '10', '2', 'ledger'], $root->entries());
        touch($path . '/.overflow');
        self::refuses(RootRefusal::Limit, $root->entries(...));
    }

    #[Test]
    public function itRechecksNativeOwnerTypeDeviceAndElectionResult(): void
    {
        $script = <<<'PHP'
            namespace Qualimetrix\Infrastructure\Cache\Snapshot\Root;
            use Qualimetrix\Core\Path\AbsolutePath;
            require $argv[1];
            $parent = AbsolutePath::fromString($argv[2]);
            $working = AbsolutePath::fromString(getcwd());
            function lstat($path) {
                global $mode, $parent;
                $stat = \lstat($path);
                if ($path === $parent->value()) {
                    if ($mode === 'setgid') {
                        $stat['mode'] |= 02000;
                    }
                    return $stat;
                }
                switch ($mode) {
                    case 'owner': ++$stat['uid']; break;
                    case 'device': ++$stat['dev']; break;
                    case 'inode': $stat['ino'] = 0; break;
                    case 'type': $stat['mode'] = 0100700; break;
                    case 'special': $stat['mode'] |= 01000; break;
                }
                return $stat;
            }
            $mode = 'normal';
            $absent = RootDirectory::inspect($parent, $working);
            foreach (['setgid', 'owner', 'device', 'inode', 'type', 'special'] as $mode) {
                try {
                    if ($mode === 'setgid' || $mode === 'owner') {
                        $absent->create(static function (): void {});
                    } else {
                        RootDirectory::inspect($parent, $working);
                    }
                    exit(10);
                } catch (RootFailure $failure) {
                    if ($failure->reason !== RootRefusal::Unsafe || is_dir($absent->path->value()) !== ($mode !== 'setgid')) {
                        exit(11);
                    }
                }
            }
            $mode = 'normal';
            echo json_encode(RootDirectory::inspect($parent, $working)->entries(), JSON_THROW_ON_ERROR);
            PHP;
        $result = ChildProcess::run([\PHP_BINARY, '-r', $script, \dirname(__DIR__, 5) . '/vendor/autoload.php', $this->parent]);
        self::assertSame(0, $result['exitCode'], $result['stderr']);
        self::assertSame('[]', $result['stdout']);
    }

    #[Test]
    public function itBoundsBothPassesAndRetriesOnlyUnrelatedParentChanges(): void
    {
        $script = <<<'PHP'
            namespace Qualimetrix\Infrastructure\Cache\Snapshot\Root;
            require $argv[1];
            $path = $argv[2];
            function opendir($name) {
                ++$GLOBALS['opens'];
                $GLOBALS['index'] = 0;
                return \opendir($name);
            }
            function readdir($handle) {
                global $mode, $index, $opens;
                $i = $index++;
                if ($mode === 'warning') {
                    trigger_error('read failed');
                    return false;
                }
                return match ($mode) {
                    'dots' => '.',
                    'duplicate' => '0',
                    'bytes' => str_repeat('x', 1021),
                    'short' => $opens === 1 ? false : \readdir($handle),
                    'reserved' => $opens === 2 && $i === 0 ? 'qmx-history-v1' : \readdir($handle),
                    'churn' => $i === 0 ? "ast-v$opens" : false,
                    'full', 'existing', 'excess', 'room' => match (true) {
                        $i === 0 && $mode === 'existing' => 'qmx-history-v1',
                        $i < ['full' => 10000, 'existing' => 10000, 'excess' => 10001, 'room' => 9999][$mode] => (string) $i,
                        default => false,
                    },
                    default => \readdir($handle),
                };
            }
            function closedir($handle) {
                global $mode, $opens, $path;
                \closedir($handle);
                if ($mode === 'close') {
                    trigger_error('close failed');
                }
                if ($mode === 'rename' && $opens === 1) {
                    rename("$path/ast-v1", "$path/.clearing-0123456789abcdef");
                }
            }
            mkdir("$path/ast-v1");
            foreach (['warning', 'close', 'dots', 'duplicate', 'bytes', 'short', 'reserved', 'churn', 'full', 'existing', 'excess', 'room', 'rename'] as $mode) {
                $opens = 0;
                $verify = static function (): void {};
                try {
                    if (in_array($mode, ['warning', 'close', 'dots', 'duplicate', 'bytes', 'short'], true)) {
                        DirectoryInventory::controls($path, $verify);
                    } else {
                        $child = $mode === 'existing' ? new \Qualimetrix\Core\FileTarget\FileIdentity(1, 2, 0040000) : null;
                        DirectoryInventory::parent($path, $child, $verify);
                    }
                    $reason = 'ok';
                } catch (RootFailure $failure) {
                    $reason = $failure->reason->name;
                }
                echo "$mode:$reason:$opens\n";
            }
            PHP;
        $result = ChildProcess::run([\PHP_BINARY, '-r', $script, \dirname(__DIR__, 5) . '/vendor/autoload.php', $this->parent]);
        self::assertSame(0, $result['exitCode'], $result['stderr']);
        self::assertSame([
            'warning:Unavailable:1', 'close:Unavailable:1', 'dots:Limit:1', 'duplicate:Unsafe:1',
            'bytes:Limit:1', 'short:Unstable:2', 'reserved:Busy:2', 'churn:Unstable:4',
            'full:Limit:1', 'existing:ok:2', 'excess:Limit:1', 'room:ok:2', 'rename:ok:4',
        ], explode("\n", trim($result['stdout'])));
        self::assertDirectoryExists($this->parent . '/.clearing-0123456789abcdef');
    }

    private function inspect(?string $parent = null): RootDirectory
    {
        return RootDirectory::inspect(AbsolutePath::fromString($parent ?? $this->parent), $this->working);
    }

    /** @param Closure(): mixed $action */
    private static function refuses(RootRefusal $reason, Closure $action): void
    {
        try {
            $action();
            self::fail('Expected directory refusal');
        } catch (RootFailure $failure) {
            self::assertSame($reason, $failure->reason);
        }
    }

    private static function remove(string $path): void
    {
        if (is_link($path) || !is_dir($path)) {
            unlink($path);

            return;
        }
        $names = scandir($path);
        self::assertIsArray($names);
        foreach ($names as $name) {
            if ($name !== '.' && $name !== '..') {
                self::remove($path . '/' . $name);
            }
        }
        rmdir($path);
    }
}
