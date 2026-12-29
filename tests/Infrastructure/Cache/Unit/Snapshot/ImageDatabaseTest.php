<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Cache\Unit\Snapshot;

use Error;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Infrastructure\Cache\Snapshot\ImageSession;
use Qualimetrix\Infrastructure\Cache\Snapshot\SQLite\DatabaseFailure;
use Qualimetrix\Infrastructure\Cache\Snapshot\SQLite\DatabaseRecords;
use Qualimetrix\Infrastructure\Cache\Snapshot\SQLite\DatabaseSchema;
use Qualimetrix\Infrastructure\Cache\Snapshot\SQLite\DatabaseSection;
use Qualimetrix\Infrastructure\Cache\Snapshot\SQLite\ImageBudget;
use Qualimetrix\Infrastructure\Cache\Snapshot\SQLite\ImageDatabase;
use Qualimetrix\Infrastructure\Cache\Snapshot\SQLite\ImageWorkspace;
use Qualimetrix\Subprocess\ChildProcess;
use ReflectionProperty;
use SQLite3;
use WeakReference;

require_once \dirname(__DIR__, 5) . '/scripts/subprocess/ChildProcess.php';

#[CoversClass(ImageDatabase::class)]
#[CoversClass(ImageBudget::class)]
#[CoversClass(DatabaseFailure::class)]
#[CoversClass(DatabaseRecords::class)]
#[CoversClass(DatabaseSchema::class)]
#[CoversClass(DatabaseSection::class)]
#[RequiresPhpExtension('sqlite3')]
final class ImageDatabaseTest extends TestCase
{
    private string $image;

    protected function setUp(): void
    {
        $image = tempnam(sys_get_temp_dir(), 'qmx-image-');
        self::assertIsString($image);
        $this->image = $image;
    }

    protected function tearDown(): void
    {
        unlink($this->image);
    }

    #[Test]
    #[TestWith(['create'])]
    #[TestWith(['open'])]
    public function itClosesAConnectionWhenItsOwnerCannotAcceptIt(string $mode): void
    {
        if ($mode === 'open') {
            ImageDatabase::create($this->image)->seal();
        }
        $connection = null;
        $failure = new LogicException('Owner declined.');
        $decline = static function (SQLite3 $db) use (&$connection, $failure): never {
            $connection = $db;
            throw $failure;
        };
        try {
            if ($mode === 'open') {
                DatabaseSchema::open($this->image, $decline);
            } else {
                DatabaseSchema::create($this->image, $decline);
            }
        } catch (LogicException $caught) {
            self::assertSame($failure, $caught);
        }
        self::assertFileDoesNotExist($this->image . '-journal');
        self::assertInstanceOf(SQLite3::class, $connection);
        $this->expectException(Error::class);
        $connection->querySingle('SELECT 1');
    }

    #[Test]
    public function itCarriesTheWorkspaceCeilingIntoTheSessionAndReservesOneHeapChunk(): void
    {
        $workspace = ImageWorkspace::create(__DIR__);
        ImageDatabase::create($workspace->path())->seal();
        $workspace->startValidation();
        $ceiling = $workspace->ceiling;
        // Grow the heap between the two acquisitions to distinguish a fresh allowance.
        $held = str_repeat('x', 4_194_304);
        $session = ImageSession::extracted($workspace, 'terminal');
        try {
            $session->checkpoint(0);
            $this->expectException(DatabaseFailure::class);
            $session->checkpoint($ceiling - memory_get_usage(true));
        } finally {
            $session->release();
            unset($held);
        }
    }

    #[Test]
    public function itLeavesRoomForTheNextHeapChunkEvenForSmallRecords(): void
    {
        $this->expectException(DatabaseFailure::class);
        ImageBudget::check(memory_get_usage(true) + 1_048_576, 128);
    }

    #[Test]
    public function itKeepsTheOriginalReadCeilingWhenReservingWorkAfterTheLastRow(): void
    {
        $writer = ImageDatabase::create($this->image);
        $writer->append('graph', ['row']);
        $writer->seal();
        $ceiling = memory_get_usage(true) + 16_777_216;
        $reader = ImageDatabase::open($this->image, $ceiling);
        self::assertSame(['row'], iterator_to_array($reader->records('graph')));
        $reader->checkpoint(1_048_576);
        $this->expectException(DatabaseFailure::class);
        $this->expectExceptionMessage('memory_limit');
        $reader->checkpoint($ceiling - memory_get_usage());
    }

    #[Test]
    public function itKeepsOrderedOpaqueRecordsAcrossBatchesAndIndependentCursors(): void
    {
        $writer = ImageDatabase::create($this->image);
        $bytes = str_repeat("\0\xff", 32_768);
        $writer->append('sources', [$bytes, 'same']);
        $writer->append('measurement', ['0']);
        $writer->append('sources', ['same', 'last']);
        $writer->seal();
        $writer->close();
        self::assertFileDoesNotExist($this->image . '-journal');
        $digest = hash_file('sha256', $this->image);
        $reader = ImageDatabase::open($this->image);
        $reader->verify();
        self::assertSame(['0'], iterator_to_array($reader->records('measurement')));
        self::assertSame([], iterator_to_array($reader->records('views')));
        $records = $reader->records('sources');
        $lease = WeakReference::create($reader);
        unset($reader);
        foreach ($records as $record) {
            self::assertSame($bytes, $record);
            self::assertSame([$bytes, 'same', 'same', 'last'], iterator_to_array($records));
            break;
        }
        self::assertSame([$bytes, 'same', 'same', 'last'], iterator_to_array($records));
        unset($records);
        self::assertNull($lease->get());
        self::assertSame($digest, hash_file('sha256', $this->image));
    }

    #[Test]
    public function itRollsBackOnCloseWithoutTranslatingProducerFailures(): void
    {
        $writer = ImageDatabase::create($this->image);
        $failure = new LogicException('cancel');
        $producer = static function () use ($failure): iterable {
            yield 'first';
            throw $failure;
        };
        try {
            $writer->append('sources', $producer());
            self::fail('Lost producer exception.');
        } catch (LogicException $caught) {
            self::assertSame($failure, $caught);
        }
        try {
            $writer->seal();
            self::fail('Committed partial batch.');
        } catch (DatabaseFailure) {
            $writer->close();
            $writer->close();
        }
        clearstatcache(true, $this->image);
        self::assertSame(0, filesize($this->image));
        self::assertFileDoesNotExist($this->image . '-journal');
    }

    #[Test]
    #[TestWith([0])]
    #[TestWith([2])]
    public function itReportsThePageLimitOnTheFirstOrLastInsert(int $preceding): void
    {
        $writer = ImageDatabase::create($this->image);
        $connection = new ReflectionProperty(ImageDatabase::class, 'db')->getValue($writer);
        self::assertInstanceOf(SQLite3::class, $connection);
        self::assertSame(2, $connection->querySingle('PRAGMA max_page_count=2'));
        $rows = array_fill(0, $preceding, 'small');
        $rows[] = str_repeat('x', 65_536);
        try {
            $writer->append('sources', $rows);
            self::fail('SQLite page limit ignored.');
        } catch (DatabaseFailure $failure) {
            self::assertSame($preceding, $connection->querySingle('SELECT total_changes()'));
            self::assertSame(13, $failure->getCode());
            self::assertStringContainsString('size limit', $failure->getMessage());
            self::assertStringContainsString('disk space', $failure->getMessage());
            self::assertStringNotContainsString($this->image, $failure->getMessage());
            self::assertNull($failure->getPrevious());
        } finally {
            $writer->close();
        }
        clearstatcache(true, $this->image);
        self::assertSame(0, filesize($this->image));
        self::assertFileDoesNotExist($this->image . '-journal');
    }

    #[Test]
    public function itRollsBackAfterAnExclusiveCommitLockIsRefused(): void
    {
        $writer = ImageDatabase::create($this->image);
        $writer->append('measurement', ['1']);
        $other = new SQLite3($this->image, \SQLITE3_OPEN_READONLY);
        self::assertTrue($other->exec('BEGIN; SELECT * FROM sqlite_master'));
        try {
            $writer->seal();
            self::fail('Committed despite an active reader.');
        } catch (DatabaseFailure $failure) {
            self::assertSame(5, $failure->getCode());
            self::assertNull($failure->getPrevious());
        } finally {
            $other->close();
            $writer->close();
        }
        clearstatcache(true, $this->image);
        self::assertSame(0, filesize($this->image));
        self::assertFileDoesNotExist($this->image . '-journal');
    }

    #[Test]
    #[TestWith(['unknown', 1])]
    #[TestWith(['graph', 0])]
    #[TestWith(['scope', 65_537])]
    public function itRefusesInvalidInserts(string $section, int $length): void
    {
        $writer = ImageDatabase::create($this->image);
        $this->expectException(DatabaseFailure::class);
        try {
            $writer->append($section, [str_repeat('x', $length)]);
        } finally {
            $writer->close();
        }
    }

    #[Test]
    #[TestWith(['PRAGMA user_version=9'])]
    #[TestWith(['CREATE INDEX extra ON records(payload)'])]
    #[TestWith(['CREATE VIEW extra AS SELECT 1'])]
    #[TestWith(['ALTER TABLE records ADD COLUMN extra'])]
    #[TestWith(['CREATE TRIGGER extra AFTER INSERT ON records BEGIN SELECT 1; END'])]
    public function itRequiresTheExactSchema(string $change): void
    {
        $this->modify($change);
        $this->expectException(DatabaseFailure::class);
        ImageDatabase::open($this->image);
    }

    #[Test]
    #[TestWith(['UPDATE records SET payload=zeroblob(0)'])]
    #[TestWith(['UPDATE records SET payload=zeroblob(8388608)'])]
    #[TestWith(["UPDATE records SET payload='text'"])]
    #[TestWith(['UPDATE records SET id=2'])]
    public function itChecksRowsBeforeDeliveryAndDuringVerification(string $change): void
    {
        $this->modify($change);
        $reader = ImageDatabase::open($this->image);
        $start = memory_get_usage();
        memory_reset_peak_usage();
        try {
            iterator_to_array($reader->records('sources'));
            self::fail('Accepted malformed row.');
        } catch (DatabaseFailure) {
            self::assertLessThan(1_048_576, memory_get_peak_usage() - $start);
        }
        $this->expectException(DatabaseFailure::class);
        $reader->verify();
    }

    #[Test]
    public function itRejectsUnknownRanges(): void
    {
        $this->modify('UPDATE records SET id=-1');
        $reader = ImageDatabase::open($this->image);
        $this->expectException(DatabaseFailure::class);
        $reader->verify();
    }

    #[Test]
    public function itRejectsDamageToTheRecordsPageWithoutLeakingDiagnostics(): void
    {
        ImageDatabase::create($this->image)->seal();
        $file = fopen($this->image, 'r+b');
        self::assertIsResource($file);
        fseek($file, 4096);
        fwrite($file, "\0");
        fclose($file);
        try {
            ImageDatabase::open($this->image)->verify();
            self::fail('Damaged page accepted.');
        } catch (DatabaseFailure $failure) {
            self::assertSame(11, $failure->getCode());
            self::assertStringContainsString('Damaged', $failure->getMessage());
            self::assertNull($failure->getPrevious());
            self::assertStringNotContainsString($this->image, $failure->getMessage());
        }
    }

    #[Test]
    public function itRejectsResumingAReleasedReader(): void
    {
        $writer = ImageDatabase::create($this->image);
        $writer->append('schedule', ['first', 'second']);
        $writer->seal();
        $reader = ImageDatabase::open($this->image);
        $this->expectException(DatabaseFailure::class);
        foreach ($reader->records('schedule') as $record) {
            self::assertSame('first', $record);
            $reader->close();
        }
    }

    #[Test]
    public function itRefusesReuseAndWritesOnReaders(): void
    {
        $writer = ImageDatabase::create($this->image);
        $writer->seal();
        $reader = ImageDatabase::open($this->image);
        foreach ([$writer->seal(...), fn() => ImageDatabase::create($this->image), $reader->seal(...)] as $operation) {
            try {
                $operation();
                self::fail('Unexpected state transition.');
            } catch (DatabaseFailure $failure) {
                self::assertStringNotContainsString($this->image, $failure->getMessage());
            }
        }
        $this->expectException(DatabaseFailure::class);
        $reader->append('scope', ['illegal']);
    }

    #[Test]
    public function itRedactsNativeWarnings(): void
    {
        try {
            ImageDatabase::open($this->image . '-missing');
            self::fail('Missing input accepted.');
        } catch (DatabaseFailure $failure) {
            self::assertStringNotContainsString($this->image, $failure->getMessage());
            self::assertNull($failure->getPrevious());
        }
    }

    #[Test]
    #[TestWith(['before', '32M', 'refused:0'])]
    #[TestWith(['during', '32M', 'refused:1'])]
    #[TestWith(['analysis', '64M', 'committed:1'])]
    #[TestWith(['later', '64M', 'refused:0'])]
    #[TestWith(['commit', '64M', 'refused:1'])]
    public function itReservesMemoryAcrossProducerStepsAndCommit(string $phase, string $limit, string $expected): void
    {
        $script = <<<'PHP'
            use Qualimetrix\Infrastructure\Cache\Snapshot\SQLite\DatabaseFailure;
            use Qualimetrix\Infrastructure\Cache\Snapshot\SQLite\ImageDatabase;
            require $argv[1];
            $writer = ImageDatabase::create($argv[2]);
            $phase = $argv[3];
            $steps = 0;
            $producer = static function () use (&$steps, $phase): iterable {
                ++$steps;
                if ($phase === 'during') {
                    $buffer = str_repeat('x', 21 * 1024 * 1024);
                }
                yield 'row';
                if ($phase === 'during') {
                    ++$steps;
                    yield 'next';
                }
            };
            try {
                if ($phase === 'before' || $phase === 'during') {
                    if ($phase === 'before') {
                        $buffer = str_repeat('x', 21 * 1024 * 1024);
                    }
                    $writer->append('sources', $producer());
                } else {
                    $writer->append('sources', ['source']);
                    if ($phase !== 'analysis') {
                        $writer->append('scope', ['scope']);
                    }
                    if ($phase === 'commit') {
                        $writer->append('schedule', $producer());
                    }
                    // Above the initial quarter-reserve ceiling, with >8 MiB still free.
                    $buffer = str_repeat('x', 50 * 1024 * 1024 - memory_get_usage(true));
                    if ($phase !== 'commit') {
                        $writer->append('schedule', $producer());
                    }
                }
                $writer->seal();
                echo 'committed:', $steps;
            } catch (DatabaseFailure $failure) {
                if (!str_contains($failure->getMessage(), 'Insufficient memory')) {
                    throw $failure;
                }
                echo 'refused:', $steps;
            } finally {
                $writer->close();
            }
            PHP;
        $result = ChildProcess::run([
            \PHP_BINARY, '-d', 'memory_limit=' . $limit, '-r', $script,
            \dirname(__DIR__, 5) . '/vendor/autoload.php', $this->image, $phase,
        ]);
        self::assertSame(0, $result['exitCode'], $result['stderr']);
        self::assertSame('', $result['stderr']);
        self::assertSame($expected, $result['stdout']);
    }

    #[Test]
    public function itStreamsMoreThanTheCacheBudget(): void
    {
        $writer = ImageDatabase::create($this->image);
        $producer = static function (): iterable {
            for ($i = 0; $i < 256; ++$i) {
                yield str_repeat('x', 65_536);
            }
        };
        $start = memory_get_usage();
        memory_reset_peak_usage();
        $writer->append('graph', $producer());
        $writer->seal();
        $reader = ImageDatabase::open($this->image);
        $reader->verify();
        self::assertSame(256, iterator_count($reader->records('graph')));
        self::assertLessThan(2_097_152, memory_get_peak_usage() - $start);
    }

    private function modify(string $sql): void
    {
        $writer = ImageDatabase::create($this->image);
        $writer->append('sources', ['one']);
        $writer->seal();
        $db = new SQLite3($this->image);
        self::assertTrue($db->exec($sql));
        $db->close();
    }
}
