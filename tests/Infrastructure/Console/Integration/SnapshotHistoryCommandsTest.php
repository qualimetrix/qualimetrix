<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Console\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\SnapshotHistory;
use Qualimetrix\Analysis\Snapshot\Format\Publication;
use Qualimetrix\Analysis\Snapshot\Retention\HistoryCategory;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Cache\Snapshot\ProjectFiles;
use Qualimetrix\Infrastructure\Console\Snapshot\History\SnapshotCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\History\SnapshotListCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\History\SnapshotPresenter;
use Qualimetrix\Infrastructure\Console\Snapshot\History\SnapshotPruneCommand;
use Qualimetrix\Subprocess\ChildProcess;
use Symfony\Component\Filesystem\Filesystem;

require_once \dirname(__DIR__, 4) . '/scripts/subprocess/ChildProcess.php';

#[CoversClass(SnapshotHistory::class)]
#[CoversClass(SnapshotCommand::class)]
#[CoversClass(SnapshotPresenter::class)]
#[CoversClass(SnapshotListCommand::class)]
#[CoversClass(SnapshotPruneCommand::class)]
final class SnapshotHistoryCommandsTest extends TestCase
{
    private string $root;
    private ProjectFiles $files;

    protected function setUp(): void
    {
        $this->root = realpath(sys_get_temp_dir()) . '/qmx-history-cli-' . bin2hex(random_bytes(12));
        mkdir($this->root . '/project', 0o700, true);
        file_put_contents($this->root . '/project/qmx.yaml', 'invalid: [');
        $this->files = new ProjectFiles(AbsolutePath::fromString($this->root . '/project'), AbsolutePath::fromString($this->root . '/cache'));
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    #[Test]
    public function itListsCheckedDescriptorsByPublicationOrderWithoutReadingBodies(): void
    {
        $this->publish();
        $pin = $this->publish(HistoryCategory::Pin, time() + 86400);
        $latest = $this->publish(HistoryCategory::Explicit, 100);
        $this->publishInvalid();
        $list = $this->json('snapshot:list', '--limit=2');
        self::assertArrayHasKey('meta', $list);
        self::assertSame('listed', $list['status']);
        self::assertSame(2, $list['limit']);
        self::assertSame(3, $list['total']);
        self::assertSame(1, $list['skipped']);
        self::assertSame(['snapshots' => 1], $list['omitted']);
        self::assertSame([$latest->id, $pin->id], array_column($list['snapshots'], 'id'));
        self::assertSame('Explicit', $list['snapshots'][0]['category']);
        self::assertSame($latest->scope, $list['snapshots'][0]['scope']);
        self::assertNull($list['snapshots'][0]['pin']);
        self::assertSame($pin->pin, $list['snapshots'][1]['pin']);
        self::assertTrue($list['snapshots'][1]['clockRegression']);
        self::assertSame(0, $list['snapshots'][1]['ageSeconds']);
        $text = $this->invoke(0, 'snapshot:list', '--limit=2');
        self::assertStringContainsString($latest->id, $text);
        self::assertStringContainsString('<info>keep</info>', $text);
        self::assertStringContainsString('clock regression', $text);
        self::assertStringContainsString('Skipped: 1', $text);
        self::assertStringContainsString('Truncated: snapshots omitted: 1.', $text);
    }

    #[Test]
    public function itCancelsBeforeRemovingAnEligibleSnapshotDuringGuardRegistration(): void
    {
        if (!\function_exists('pcntl_signal') || !\function_exists('posix_kill')) {
            self::markTestSkipped('Requires asynchronous signals.');
        }
        $digests = [];
        for ($order = 1; $order <= 6; ++$order) {
            $snapshot = $this->publish();
            $path = $this->root . '/cache/snapshots/' . $this->files->projectKey() . '/' . $order . '-' . $snapshot->suffix();
            $digests[$path] = hash_file('sha256', $path);
        }
        $script = <<<'PHP'
            namespace Qualimetrix\Infrastructure\Console\Publication;
            function pcntl_signal($number, $handler, ...$args) {
                $ok = \pcntl_signal($number, $handler, ...$args);
                if ($ok && $number === SIGTERM && $handler instanceof \Closure) {
                    posix_kill(getmypid(), SIGTERM);
                    file_put_contents('../sent', 'delivered');
                }
                return $ok;
            }
            $_SERVER['argv'] = $argv = array_slice($argv, 1);
            require $argv[0];
            PHP;
        $result = ChildProcess::run([
            \PHP_BINARY, '-r', $script, \dirname(__DIR__, 4) . '/bin/qmx', 'snapshot:prune', '--cache-dir=../cache',
        ], $this->root . '/project');
        self::assertSame(143, $result['exitCode'], $result['stderr']);
        self::assertSame('', $result['stdout']);
        self::assertFileExists($this->root . '/sent');
        self::assertSame('delivered', file_get_contents($this->root . '/sent'));
        self::assertCount(6, $digests);
        foreach ($digests as $path => $digest) {
            self::assertFileExists($path);
            self::assertSame($digest, hash_file('sha256', $path));
        }
        self::assertSame(1, $this->json('snapshot:prune')['removed']);
        $oldest = array_key_first($digests);
        self::assertIsString($oldest);
        self::assertFileDoesNotExist($oldest);
    }

    #[Test]
    public function itPrunesAllScopesAcrossBuildsRegardlessOfDisplayLimitAndKeepsPins(): void
    {
        $pin = $this->publish(HistoryCategory::Pin);
        foreach (['one', 'two'] as $scope) {
            $this->publish(HistoryCategory::Explicit, scope: $scope);
            for ($i = 0; $i < 5; ++$i) {
                $this->publish(scope: $scope);
            }
        }
        $this->publishInvalid();
        $pruned = $this->json('snapshot:prune', '--limit=1');
        self::assertSame('pruned', $pruned['status']);
        self::assertSame(2, $pruned['removed']);
        self::assertSame(1, $pruned['skipped']);
        $list = $this->json('snapshot:list');
        self::assertSame(11, $list['total']);
        self::assertSame(1, $list['skipped']);
        self::assertSame($pin->id, $list['snapshots'][10]['id']);
        $text = $this->invoke(0, 'snapshot:prune');
        self::assertStringContainsString('Removed: 0', $text);
        self::assertStringContainsString('Skipped: 1', $text);
    }

    #[Test]
    public function itReportsEmptyHistoryAndCapsTheDefaultListing(): void
    {
        self::assertSame([], $this->json('snapshot:list')['snapshots']);
        self::assertSame(0, $this->json('snapshot:prune')['removed']);
        self::assertDirectoryDoesNotExist($this->root . '/cache');
        for ($i = 0; $i < 51; ++$i) {
            $this->publish();
        }
        $list = $this->json('snapshot:list');
        self::assertCount(50, $list['snapshots']);
        self::assertSame(1, $list['omitted']['snapshots']);
    }

    #[Test]
    public function itRefusesAnAliasedOutputBeforePruning(): void
    {
        $first = $this->publish();
        for ($i = 0; $i < 5; ++$i) {
            $this->publish();
        }
        $path = $this->root . '/cache/snapshots/' . $this->files->projectKey() . '/1-' . $first->suffix();
        $before = file_get_contents($path);
        self::assertTrue(link($path, $this->root . '/alias'));
        foreach (['snapshot:list', 'snapshot:prune'] as $name) {
            $result = ChildProcess::run([
                '/bin/sh', '-c', 'exec "$@" >> ../alias 2>&1', 'sh',
                \PHP_BINARY, \dirname(__DIR__, 4) . '/bin/qmx', $name, '--cache-dir=../cache', '--format=json',
            ], $this->root . '/project');
            self::assertSame(3, $result['exitCode']);
            self::assertSame($before, file_get_contents($path));
            self::assertCount(6, $this->files->inventory());
        }
    }

    #[Test]
    public function itValidatesOptionsBeforeRemoval(): void
    {
        for ($i = 0; $i < 6; ++$i) {
            $this->publish();
        }
        foreach (['--limit=0', '--limit=' . \PHP_INT_MAX . '0', '--snapshot=other'] as $invalid) {
            $answer = $this->invoke(3, 'snapshot:prune', '--format=json', $invalid);
            self::assertArrayHasKey('error', json_decode($answer, true, flags: \JSON_THROW_ON_ERROR));
        }
        self::assertCount(6, $this->files->inventory());
    }

    private function publishInvalid(): void
    {
        $publication = $this->publish();
        $order = array_key_last($this->files->inventory());
        $path = $this->root . '/cache/snapshots/' . $this->files->projectKey() . '/' . $order . '-' . $publication->suffix();
        file_put_contents($path, "unrecognized\n");
    }

    private function publish(HistoryCategory $category = HistoryCategory::Automatic, int $created = 200, string $scope = 'one'): Publication
    {
        $scope = hash('sha256', $scope);
        $publication = new Publication(
            $this->files->projectKey(),
            $scope,
            hash('sha256', $category->name),
            Publication::newId($created, $scope, 'roster'),
            $created,
            $category,
            $category === HistoryCategory::Pin ? '<info>keep</info>' : null,
        );
        $directory = $this->root . '/cache/snapshots/' . $this->files->projectKey();
        if (!is_dir($directory)) {
            mkdir($directory, 0o700, true);
            touch($directory . '/.lock');
            chmod($directory . '/.lock', 0o600);
        }
        $order = \count($this->files->inventory()) + 1;
        $path = $directory . '/' . $order . '-' . $publication->suffix();
        file_put_contents($path, "invalid body\n" . $publication->terminal(hash('sha256', 'other')));
        chmod($path, 0o600);

        return $publication;
    }

    /** @return array<string, mixed> */
    private function json(string $command, string ...$arguments): array
    {
        return json_decode($this->invoke(0, $command, '--format=json', ...$arguments), true, flags: \JSON_THROW_ON_ERROR);
    }

    private function invoke(int $exit, string ...$arguments): string
    {
        $result = ChildProcess::run([\PHP_BINARY, \dirname(__DIR__, 4) . '/bin/qmx', ...array_values($arguments), '--cache-dir=../cache'], $this->root . '/project');
        self::assertSame($exit, $result['exitCode'], $result['stdout'] . $result['stderr']);

        return $result['stdout'];
    }
}
