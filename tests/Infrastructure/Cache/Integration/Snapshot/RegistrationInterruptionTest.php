<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Cache\Integration\Snapshot;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\LedgerHeader;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\LedgerInventory;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\PublicationClaim;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\ReservationProgress;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\LedgerCodec;
use Qualimetrix\Infrastructure\Cache\Snapshot\Registration\RegistrationSession;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootFailure;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootRefusal;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\SnapshotRoot;
use Qualimetrix\Subprocess\ChildProcess;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

require_once \dirname(__DIR__, 5) . '/scripts/subprocess/ChildProcess.php';

#[CoversClass(RegistrationSession::class)]
final class RegistrationInterruptionTest extends TestCase
{
    private const string SLOT = '.qmx-000000000000';
    private const string STAGE = '.qmx-000000000001';

    private string $parent;

    protected function setUp(): void
    {
        if (!\function_exists('pcntl_fork') || !\function_exists('pcntl_alarm') || !\function_exists('posix_kill') || !\function_exists('posix_geteuid')) {
            self::markTestSkipped('Requires POSIX processes.');
        }
        $this->parent = realpath(sys_get_temp_dir()) . '/qmx-interruption-' . bin2hex(random_bytes(12));
        mkdir($this->parent, 0700);
    }

    protected function tearDown(): void
    {
        if (isset($this->parent)) {
            $entries = new RecursiveDirectoryIterator($this->parent, FilesystemIterator::SKIP_DOTS);
            foreach (new RecursiveIteratorIterator($entries, RecursiveIteratorIterator::CHILD_FIRST) as $path => $_) {
                if (is_dir($path) && !is_link($path)) {
                    rmdir($path);
                } else {
                    unlink($path);
                }
            }
            rmdir($this->parent);
        }
    }

    /** @return iterable<string, array{string, int, bool}> */
    public static function cuts(): iterable
    {
        foreach ([1 => 'reserve', 2 => 'bind directory', 3 => 'bind stage', 4 => 'abort'] as $number => $step) {
            foreach (['open', 'write', 'seal', 'before rename', 'after rename'] as $event) {
                yield "$step: $event" => [$event, $number, false];
            }
        }
        yield 'project created' => ['mkdir', 1, false];
        yield 'payload opened' => ['stage', 2, false];
        yield 'payload removed' => ['unlink', 3, false];
        yield 'OOM during transfer' => ['write', 1, true];
        yield 'OOM during sealed readback' => ['read', 1, true];
    }

    #[Test]
    #[DataProvider('cuts')]
    public function itPreservesTheLastPublishedImageAndNeverResumesAnInterruptedRegistration(string $event, int $number, bool $oom): void
    {
        $parent = AbsolutePath::fromString($this->parent);
        $working = AbsolutePath::fromString((string) getcwd());
        $generation = SnapshotRoot::pending($parent, $working)->initialize(0)->generation;
        $claim = new PublicationClaim(str_repeat('a', 64), 'automatic', null);
        $before = $this->image();
        $opened = $this->interrupt($event, $number, $oom, $claim->project);
        $after = $this->image();

        $scratch = \in_array($event, ['open', 'write', 'seal', 'read', 'before rename'], true);
        $revision = $scratch ? $number - 1 : $number;
        $expected = $before;
        $images = [new LedgerInventory(new LedgerHeader($generation, 0, 0, 0), [], [], [])];
        $images[] = ReservationProgress::reserve($images[0], $claim, 100);
        if ($number >= 2 || $event === 'mkdir') {
            $expected[$claim->project] = [$opened['directory'], null];
            $images[] = ReservationProgress::bindDirectory($images[1], 1, $opened['directory']);
            if ($number >= 3 || $event === 'stage') {
                $images[] = ReservationProgress::bindStage($images[2], 1, $opened['stage']);
                if ($number === 4) {
                    $images[] = ReservationProgress::confirmAbort($images[3], 1);
                } elseif ($event !== 'unlink') {
                    $expected[$claim->project . '/' . self::STAGE] = [$opened['stage'], ''];
                }
            }
        }
        $expected['ledger'] = [
            $revision === 0 ? $before['ledger'][0] : $opened["slot$revision"],
            self::bytes($images[$revision]),
        ];
        if ($scratch) {
            $expected[self::SLOT] = [$opened["slot$number"], match ($event) {
                'open' => '',
                'write' => '[',
                default => self::bytes($images[$number]),
            }];
        }
        ksort($expected);
        self::assertSame($expected, $after);

        $next = RegistrationSession::pending($parent, $working);
        try {
            if ($revision === 4) {
                self::assertSame(2, $next->begin($claim, 100, 0));
                $next->abort();

                return;
            }
            try {
                $next->begin($claim, 100, 0);
                self::fail('A fresh registration bypassed interrupted work.');
            } catch (RootFailure $failure) {
                self::assertNotSame(RootRefusal::Busy, $failure->reason);
            }
        } finally {
            $next->release();
        }
        self::assertSame($after, $this->image());
    }

    private static function bytes(LedgerInventory $inventory): string
    {
        return implode('', iterator_to_array(LedgerCodec::encode($inventory), false));
    }

    /** @return array<string, array{int, string|null}> */
    private function image(): array
    {
        clearstatcache(true);
        $root = $this->parent . '/qmx-history-v1';
        $entries = new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS);
        $image = [];
        foreach (new RecursiveIteratorIterator($entries, RecursiveIteratorIterator::SELF_FIRST) as $path => $_) {
            $stat = lstat($path);
            self::assertIsArray($stat);
            $directory = is_dir($path);
            self::assertSame($directory ? 040700 : 0100600, $stat['mode']);
            $bytes = null;
            if (!$directory) {
                self::assertSame(1, $stat['nlink']);
                $bytes = file_get_contents($path);
                self::assertIsString($bytes);
            }
            $image[substr($path, \strlen($root) + 1)] = [$stat['ino'], $bytes];
        }
        ksort($image);

        return $image;
    }

    /** @return array<string, int> */
    private function interrupt(string $event, int $number, bool $oom, string $project): array
    {
        $script = <<<'PHP'
namespace Qualimetrix\Core\FileTarget {
    function fopen($path, $mode) {
        $handle = \fopen($path, $mode);
        if ($handle && str_starts_with($mode, 'x')) {
            if ($path === $GLOBALS['slot']) {
                $index = ++$GLOBALS['number'];
                $GLOBALS['opened']["slot$index"] = fstat($handle)['ino'];
                $GLOBALS['writer'] = $handle;
                \cut('open');
            } elseif ($path === $GLOBALS['stage']) {
                $GLOBALS['opened']['stage'] = fstat($handle)['ino'];
                \cut('stage');
            }
        }
        return $handle;
    }
    function fclose($handle) {
        $writer = $handle === ($GLOBALS['writer'] ?? null);
        $closed = \fclose($handle);
        if ($writer && $closed) {
            \cut('seal');
        }
        return $closed;
    }
    function unlink($path) {
        $removed = \unlink($path);
        if ($removed && $path === $GLOBALS['stage']) {
            \cut('unlink');
        }
        return $removed;
    }
}
namespace Qualimetrix\Core\FileTarget\Publication {
    function fwrite($handle, $bytes) {
        if ($handle === ($GLOBALS['writer'] ?? null) && \target('write')) {
            if (\fwrite($handle, $bytes, 1) === 1) {
                \cut('write');
            }
            exit(30);
        }
        return \fwrite($handle, $bytes);
    }
    function rename($source, $destination) {
        if ($source !== $GLOBALS['slot'] || $destination !== $GLOBALS['root'] . '/ledger') {
            exit(31);
        }
        \cut('before rename');
        $renamed = \rename($source, $destination);
        if ($renamed) {
            \cut('after rename');
        }
        return $renamed;
    }
}
namespace Qualimetrix\Infrastructure\Cache\Snapshot\Registration {
    function mkdir($path, ...$args) {
        $created = \mkdir($path, ...$args);
        if ($created && $path === $GLOBALS['directory']) {
            $GLOBALS['opened']['directory'] = fileinode($path);
            \cut('mkdir');
        }
        return $created;
    }
}
namespace Qualimetrix\Infrastructure\Cache\Snapshot\Root {
    function fgets($handle, $length) {
        $line = \fgets($handle, $length);
        if ($line !== false && stream_get_meta_data($handle)['uri'] === $GLOBALS['slot']) {
            \cut('read');
        }
        return $line;
    }
}
namespace {
    use Qualimetrix\Core\Path\AbsolutePath;
    use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\PublicationClaim;
    use Qualimetrix\Infrastructure\Cache\Snapshot\Registration\RegistrationSession;

    function target($event) {
        return $event === $GLOBALS['event'] && $GLOBALS['number'] === (int) $GLOBALS['index'];
    }
    function cut($event) {
        if (!target($event)) {
            return;
        }
        fwrite(STDOUT, json_encode($GLOBALS['opened'], JSON_THROW_ON_ERROR));
        if ($GLOBALS['oom']) {
            $tooLarge = str_repeat('x', 64 * 1024 * 1024);
            exit(32);
        }
        posix_kill(posix_getpid(), SIGKILL);
        exit(33);
    }
    [, $autoload, $parent, $project, $event, $index, $oom] = $argv;
    require $autoload;
    $root = "$parent/qmx-history-v1";
    $slot = "$root/.qmx-000000000000";
    $directory = "$root/$project";
    $stage = "$directory/.qmx-000000000001";
    $number = 0;
    $opened = [];
    pcntl_alarm(10);
    if (!$oom) {
        $pid = pcntl_fork();
        if ($pid < 0) {
            exit(34);
        }
        if ($pid > 0) {
            exit(pcntl_waitpid($pid, $status) === $pid && pcntl_wifsignaled($status) && pcntl_wtermsig($status) === SIGKILL ? 0 : 35);
        }
        pcntl_alarm(5);
    }
    $session = RegistrationSession::pending(AbsolutePath::fromString($parent), AbsolutePath::fromString(getcwd()));
    $session->begin(new PublicationClaim($project, 'automatic', null), 100, 0);
    $session->abort();
    exit(36);
}
PHP;
        $run = ChildProcess::run([
            \PHP_BINARY, '-d', 'memory_limit=64M', '-d', 'display_errors=stderr', '-r', $script,
            \dirname(__DIR__, 5) . '/vendor/autoload.php', $this->parent, $project, $event, (string) $number, (string) (int) $oom,
        ]);
        if ($oom) {
            self::assertNotSame(0, $run['exitCode']);
            self::assertStringContainsString('Allowed memory size', $run['stderr']);
        } else {
            self::assertSame(0, $run['exitCode'], $run['stderr']);
        }
        $opened = json_decode($run['stdout'], true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($opened);

        return $opened;
    }
}
