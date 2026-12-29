<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Snapshot\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\SnapshotHistory;
use Qualimetrix\Analysis\Snapshot\Format\Publication;
use Qualimetrix\Analysis\Snapshot\Retention\HistoryCategory;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Cache\Snapshot\ProjectFiles;
use Qualimetrix\Infrastructure\Cache\Snapshot\TemporarySweep;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(SnapshotHistory::class)]
#[CoversClass(TemporarySweep::class)]
final class SnapshotHistoryTest extends TestCase
{
    private const int NOW = 1_800_000_000;
    private const int MONTH = 30 * 86400;
    private string $root;
    private string $directory;
    private ProjectFiles $files;
    private SnapshotHistory $history;

    protected function setUp(): void
    {
        $this->root = realpath(sys_get_temp_dir()) . '/qmx-history-' . bin2hex(random_bytes(12));
        mkdir($this->root . '/project', 0700, true);
        $this->files = new ProjectFiles(AbsolutePath::fromString($this->root . '/project'), AbsolutePath::fromString($this->root . '/cache'));
        $this->directory = $this->root . '/cache/snapshots/' . $this->files->projectKey();
        $this->history = new SnapshotHistory($this->files);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    #[Test]
    public function itSelectsByOrderAcrossPinsButNeverFallsBackFromCorruptNewest(): void
    {
        $scope = hash('sha256', 'scope');
        $build = hash('sha256', 'build');
        self::assertSame('missing', $this->files->latest($scope, $build));
        self::assertSame([], $this->files->inventory());
        self::assertDirectoryDoesNotExist($this->directory);
        $this->publish(build: 'other');
        self::assertSame('incompatible', $this->files->latest($scope, $build));
        $old = $this->publish();
        $pin = $this->publish(HistoryCategory::Pin, created: self::NOW - 60);
        $this->publish(build: 'other');
        $this->publish(scope: 'other');
        $latest = $this->files->latest($scope, $build);
        self::assertIsArray($latest);
        self::assertSame($pin->id, $latest[0]);
        self::assertEquals($pin, Publication::read($latest[1]($build)->terminal(), null));
        $current = $this->publish();
        file_put_contents($this->directory . '/6-' . $current->suffix(), 'truncated');
        $latest = $this->files->latest($scope, $build);
        self::assertIsArray($latest);
        self::assertSame($current->id, $latest[0]);
        self::assertNotSame($old->id, $current->id);
        $this->expectException(RuntimeException::class);
        $latest[1]($build);
    }

    #[Test]
    public function itOpensBothOperandsBeforeReleasingTheLockAndSurvivesClear(): void
    {
        $left = $this->publish();
        $right = $this->publish(HistoryCategory::Explicit);
        $lock = fileinode($this->directory . '/.lock');
        [$a, $b] = $this->files->holdPair($left->id, $right->id);
        [$first, $again] = $this->files->holdPair($left->id, $left->id);
        self::assertSame(2, $this->history->clear(self::NOW)['removed']);
        self::assertSame($lock, fileinode($this->directory . '/.lock'));
        foreach ([[$left, $a], [$right, $b], [$left, $first], [$left, $again]] as [$publication, $open]) {
            $session = $open($publication->build);
            self::assertEquals($publication, Publication::read($session->terminal(), null));
            self::assertSame(["[1]\n"], iterator_to_array($session->records('sources'), false));
        }
        $this->expectException(RuntimeException::class);
        $this->files->holdPair($left->id, $right->id);
    }

    #[Test]
    public function itCountsPublicationsAcrossBuildsAndIgnoresLaterBodyDamage(): void
    {
        $pin = $this->publish(HistoryCategory::Pin, 'old');
        $this->publish(HistoryCategory::Explicit, 'old');
        $this->publish(scope: 'another');
        for ($i = 0; $i < 6; ++$i) {
            $this->publish(build: $i % 2 === 0 ? 'old' : 'new');
        }
        $rows = $this->files->inventory();
        file_put_contents($this->directory . '/9-' . $rows[9]['suffix'], str_repeat('x', 100_000) . "\n" . $rows[9]['terminal']);
        self::assertSame(['removed' => 1, 'temporary' => 0, 'skipped' => 0], $this->history->trim());
        self::assertSame([1, 2, 3, 5, 6, 7, 8, 9], array_keys($this->files->inventory()));
        self::assertSame(1, $this->history->prune()['removed']);
        self::assertSame([1, 3, 5, 6, 7, 8, 9], array_keys($this->files->inventory()));
        self::assertSame(6, $this->history->clear(self::NOW)['removed']);
        self::assertSame($pin->suffix(), $this->files->inventory()[1]['suffix']);
    }

    #[Test]
    public function itPreservesUnknownOrUncertainDescriptorsAndRejectsRenamedPins(): void
    {
        $pin = $this->publish(HistoryCategory::Pin);
        $changed = $this->publish();
        $unknown = $this->publish();
        $foreign = $this->publish();
        $this->publish();
        $directory = $this->directory . '/';
        rename($directory . '1-' . $pin->suffix(), $directory . '1-' . str_replace('-Pin-', '-Automatic-', $pin->suffix()));
        file_put_contents($directory . '2-' . $changed->suffix(), "body\n" . str_replace('Automatic', 'Explicit', $changed->terminal(hash('sha256', ''))));
        file_put_contents($directory . '3-' . $unknown->suffix(), "body\n[\"future\"]\n");
        $moved = new Publication(hash('sha256', 'other'), $foreign->scope, $foreign->build, $foreign->id, $foreign->created, $foreign->category, null);
        file_put_contents($directory . '4-' . $foreign->suffix(), "body\n" . $moved->terminal(hash('sha256', '')));
        file_put_contents($directory . 'foreign.qmx', 'unknown');
        self::assertSame(['removed' => 1, 'temporary' => 0, 'skipped' => 4], $this->history->clear(self::NOW));
        self::assertSame([1, 2, 3, 4], array_keys($this->files->inventory()));
        self::assertSame('unknown', file_get_contents($directory . 'foreign.qmx'));
    }

    #[Test]
    public function itRechecksIdentityAndTerminalBeforeUnlinking(): void
    {
        $a = $this->publish();
        $b = $this->publish();
        $c = $this->publish();
        $rows = $this->files->inventory();
        $path = $this->directory . '/1-' . $a->suffix();
        rename($path, $path . '.saved');
        copy($path . '.saved', $path);
        file_put_contents($this->directory . '/2-' . $b->suffix(), "changed\n", \FILE_APPEND);
        $linked = $this->directory . '/3-' . $c->suffix();
        unlink($linked);
        symlink($path, $linked);
        self::assertSame(0, $this->files->remove($rows));
        self::assertFileExists($path);
        self::assertFileExists($this->directory . '/2-' . $b->suffix());
        self::assertTrue(is_link($linked));
    }

    #[Test]
    #[TestWith(['age'])]
    #[TestWith(['clear'])]
    public function itSweepsOnlyOldOwnedTemporaryNamesAndKeepsThePinnedHardLink(string $action): void
    {
        $pin = $this->publish(HistoryCategory::Pin, 'old', created: self::NOW - self::MONTH - 1);
        $this->publish(created: self::NOW - self::MONTH);
        $this->publish(created: self::NOW - self::MONTH - 1);
        $prefix = $this->directory . '/.qmx-';
        $final = $this->directory . '/1-' . $pin->suffix();
        link($final, $prefix . '123456789abc');
        touch($prefix . '123456789abc', self::NOW - self::MONTH - 1);
        touch($prefix . '123456789abd', self::NOW - self::MONTH);
        touch($prefix . 'other', 1);
        symlink($final, $prefix . '123456789abe');
        self::assertSame(0, $this->history->age(0)['removed']);
        $result = $action === 'age' ? $this->history->age(self::NOW) : $this->history->clear(self::NOW);
        self::assertSame($action === 'age' ? 1 : 2, $result['removed']);
        self::assertSame(1, $result['temporary']);
        self::assertFileExists($final);
        self::assertFileDoesNotExist($prefix . '123456789abc');
        self::assertFileExists($prefix . '123456789abd');
        self::assertFileExists($prefix . 'other');
        self::assertTrue(is_link($prefix . '123456789abe'));
    }

    #[Test]
    public function itSweepsAnAbandonedFirstStageWithoutPublishing(): void
    {
        mkdir($this->directory, 0700, true);
        touch($this->directory . '/.qmx-123456abcdef', 1);
        self::assertSame(['removed' => 0, 'temporary' => 1, 'skipped' => 0], $this->history->age(self::NOW));
        self::assertSame(['.', '..', '.lock'], scandir($this->directory));
    }

    private function publish(HistoryCategory $category = HistoryCategory::Automatic, string $build = 'build', string $scope = 'scope', int $created = self::NOW): Publication
    {
        $scope = hash('sha256', $scope);
        $publication = new Publication(
            $this->files->projectKey(),
            $scope,
            hash('sha256', $build),
            Publication::newId($created, $scope, 'roster'),
            $created,
            $category,
            $category === HistoryCategory::Pin ? 'keep' : null,
        );
        $pending = $this->files->beginImage();
        $noop = static function (): void {};
        try {
            $pending->append('sources', ["[1]\n"]);
            $receipt = $pending->seal($publication->suffix(), $publication->terminal(...), $noop, $noop);
            $pending->publish($receipt, $noop);
        } finally {
            $pending->discard();
        }

        return $publication;
    }
}
