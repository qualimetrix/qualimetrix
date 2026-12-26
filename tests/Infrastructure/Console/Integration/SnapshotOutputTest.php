<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Console\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Infrastructure\Console\Snapshot\Automatic\SnapshotInputs;
use Qualimetrix\Infrastructure\Console\Snapshot\Export\ExportTarget;
use Qualimetrix\Subprocess\ChildProcess;
use Symfony\Component\Filesystem\Filesystem;

require_once \dirname(__DIR__, 4) . '/scripts/subprocess/ChildProcess.php';

#[CoversClass(SnapshotInputs::class)]
#[CoversClass(ExportTarget::class)]
final class SnapshotOutputTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = realpath(sys_get_temp_dir()) . '/qmx-output-' . bin2hex(random_bytes(12));
        mkdir($this->root . '/xdg-cache', 0o700, true);
        foreach (['one', 'two'] as $project) {
            $path = $this->root . '/' . $project;
            mkdir($path . '/src', 0o700, true);
            file_put_contents($path . '/qmx.yaml', "paths: [src]\n");
            file_put_contents($path . '/src/A.php', '<?php class A {}');
        }
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    #[Test]
    #[TestWith(['snapshot:export', false])]
    #[TestWith(['snapshot:export', true])]
    #[TestWith(['check', false])]
    #[TestWith(['check', true])]
    public function itReservesTheSharedHistoryForBothCacheSpellings(string $command, bool $explicit): void
    {
        $other = $this->invoke('two', 0, 'snapshot:create', '--pin=keep', '--workers=0');
        $pins = glob($this->root . '/xdg-cache/qmx/snapshots/*/*-Pin-*.qmx');
        self::assertIsArray($pins);
        self::assertCount(1, $pins);
        $pin = $pins[0];
        $bytes = file_get_contents($pin);
        self::assertIsString($bytes);
        $args = $command === 'check'
            ? ['check', '--no-snapshot', '--workers=0']
            : ['snapshot:export', $this->invoke('one', 0, 'snapshot:create', '--workers=0')['id']];
        if ($explicit) {
            $args[] = '--cache-dir=../xdg-cache/qmx';
        }
        $new = \dirname($pin) . '/new.json';
        foreach ([$pin, $new] as $target) {
            $this->invoke('one', 3, ...[...$args, '--output=' . $target]);
        }
        self::assertFileDoesNotExist($new);
        self::assertSame($bytes, file_get_contents($pin));
        self::assertSame($other['id'], $this->invoke('two', 0, 'snapshot:show', $other['id'])['id']);
    }

    #[Test]
    public function itChecksPhysicalParentsForNewTargetsAndAllowsASibling(): void
    {
        $cache = $this->root . '/xdg-cache/qmx';
        mkdir($cache . '/snapshots/other', 0o700, true);
        mkdir($cache . '/snapshots-backup', 0o700);
        symlink($cache . '/snapshots/other', $this->root . '/one/alias');
        $args = ['check', '--no-snapshot', '--workers=0'];
        foreach (['--log-file', '--profile', '--output'] as $option) {
            $this->invoke('one', 3, ...[...$args, $option . '=alias/new.json']);
            self::assertFileDoesNotExist($cache . '/snapshots/other/new.json');
        }
        if (is_dir($cache . '/SNAPSHOTS')) {
            $this->invoke('one', 3, ...[...$args, '--output=' . $cache . '/SNAPSHOTS/new.json']);
            self::assertFileDoesNotExist($cache . '/snapshots/new.json');
        }
        $sibling = $cache . '/snapshots/../snapshots-backup/report.json';
        $this->invoke('one', 0, ...[...$args, '--output=' . $sibling]);
        self::assertFileExists($sibling);
    }

    #[Test]
    #[TestWith(['check', '--workers=0'])]
    #[TestWith(['snapshot:create', '--workers=0'])]
    #[TestWith(['snapshot:list', '--limit=1'])]
    public function itAcceptsALinkedCacheWithRegularFileStreams(string $command, string $option): void
    {
        symlink($this->root . '/xdg-cache', $this->root . '/link');
        [$exit, $stdout, $stderr] = $this->redirected([$command, $option, '--cache-dir=../link/new']);
        self::assertSame(0, $exit, $stderr);
        self::assertNotSame('', $stdout);
    }

    /** @param list<string> $arguments */
    #[Test]
    #[TestWith([['check', '--cache-dir=../open'], 'is untrusted'])]
    #[TestWith([['snapshot:create', '--cache-dir=../open'], 'is untrusted'])]
    #[TestWith([['snapshot:list', '--cache-dir=../open', '--unknown'], '"--unknown" option does not exist'])]
    #[TestWith([['check', '--cache-dir='], 'cannot be empty'])]
    #[TestWith([['check', '--working-dir=../missing'], 'Invalid working directory'])]
    public function itExplainsARefusalOnRegularFileStreamsWithoutReadableHistory(array $arguments, string $reason): void
    {
        mkdir($this->root . '/open');
        chmod($this->root . '/open', 0o775);
        [$exit, $stdout, $stderr] = $this->redirected($arguments);
        self::assertSame(3, $exit);
        self::assertSame('', $stdout);
        self::assertStringContainsString($reason, $stderr);
        // A private file stays writable for the whole message if it was empty at the start.
        [$exit, , $stderr] = $this->redirected($arguments, mode: 0o600);
        self::assertSame(3, $exit);
        self::assertStringContainsString($reason, $stderr);
        self::assertStringContainsString('Manual: qmx man', $stderr);
        // An earlier line in a shared log leaves the stream usable.
        [$exit, , $stderr] = $this->redirected($arguments, "earlier\n");
        self::assertSame(3, $exit);
        self::assertStringStartsWith("earlier\n", $stderr);
        self::assertStringContainsString($reason, $stderr);
        [$exit, $stdout] = $this->redirected([...$arguments, '--format=json']);
        self::assertSame(3, $exit);
        self::assertStringContainsString($reason, json_decode($stdout, true, flags: \JSON_THROW_ON_ERROR)['error']);
    }

    #[Test]
    public function itLeavesEveryFileAvailableWhenNoDefaultCacheExists(): void
    {
        $none = ['XDG_CACHE_HOME' => '', 'HOME' => ''];
        [$exit, $stdout, $stderr] = $this->redirected(['check', '--workers=0'], "earlier\n", $none, 0o600);
        self::assertSame(0, $exit, $stderr);
        self::assertNotSame('', $stdout);
        self::assertStringContainsString('AST caching is off', $stderr);
        foreach ([1, 2] as $_) {
            [$exit, , $stderr] = $this->redirected(['check', '--workers=0', '--output=../report'], '', $none);
            self::assertSame(0, $exit, $stderr);
        }
        foreach ([['snapshot:list'], ['check', '--unknown']] as $arguments) {
            [$exit, , $stderr] = $this->redirected($arguments, "earlier\n", $none, 0o600);
            self::assertSame(3, $exit);
            self::assertStringContainsString('error:', $stderr);
        }
    }

    #[Test]
    public function itClearsALinkedCacheWithoutRemovingItsPinsOrTheLink(): void
    {
        symlink($this->root . '/xdg-cache', $this->root . '/link');
        $this->invoke('one', 0, 'snapshot:create', '--pin=keep', '--workers=0', '--cache-dir=../link');
        [$exit, , $stderr] = $this->redirected(['check', '--clear-cache', '--no-snapshot', '--workers=0', '--cache-dir=../link']);
        self::assertSame(0, $exit, $stderr);
        self::assertTrue(is_link($this->root . '/link'));
        self::assertCount(1, (array) glob($this->root . '/xdg-cache/snapshots/*/*-Pin-*.qmx'));
    }

    /**
     * @param list<string> $arguments
     * @param array<string,string> $environment
     *
     * @return array{int, string, string}
     */
    private function redirected(array $arguments, string $log = '', array $environment = [], int $mode = 0o644): array
    {
        file_put_contents($this->root . '/out', '');
        file_put_contents($this->root . '/err', $log);
        chmod($this->root . '/out', $mode);
        chmod($this->root . '/err', $mode);
        $result = ChildProcess::run(
            ['/bin/sh', '-c', 'exec "$@" > ../out 2>> ../err', 'sh', \PHP_BINARY, __DIR__ . '/../../../../bin/qmx', ...$arguments],
            $this->root . '/one',
            environment: $environment + ['XDG_CACHE_HOME' => $this->root . '/xdg-cache'] + getenv(),
        );

        return [$result['exitCode'], (string) file_get_contents($this->root . '/out'), (string) file_get_contents($this->root . '/err')];
    }

    /** @return array<string,mixed> */
    private function invoke(string $project, int $exit, string ...$arguments): array
    {
        $result = ChildProcess::run(
            [\PHP_BINARY, __DIR__ . '/../../../../bin/qmx', '--format=json', ...array_values($arguments)],
            $this->root . '/' . $project,
            environment: ['XDG_CACHE_HOME' => $this->root . '/xdg-cache'] + getenv(),
        );
        self::assertSame($exit, $result['exitCode'], $result['stderr'] . $result['stdout']);
        if ($exit === 3) {
            self::assertStringContainsString('snapshot storage is reserved', $result['stdout'] . $result['stderr']);
        }

        return $result['stdout'] === '' ? [] : json_decode($result['stdout'], true, flags: \JSON_THROW_ON_ERROR);
    }
}
