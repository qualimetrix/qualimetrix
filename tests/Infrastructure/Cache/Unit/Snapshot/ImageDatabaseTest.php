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
use Qualimetrix\Analysis\Snapshot\Contract\Storage\SnapshotReadFailure;
use Qualimetrix\Infrastructure\Cache\Snapshot\ImageSession;
use Qualimetrix\Infrastructure\Cache\Snapshot\SQLite\DatabaseFailure;
use Qualimetrix\Infrastructure\Cache\Snapshot\SQLite\DatabaseRecords;
use Qualimetrix\Infrastructure\Cache\Snapshot\SQLite\DatabaseSchema;
use Qualimetrix\Infrastructure\Cache\Snapshot\SQLite\DatabaseSection;
use Qualimetrix\Infrastructure\Cache\Snapshot\SQLite\ImageBudget;
use Qualimetrix\Infrastructure\Cache\Snapshot\SQLite\ImageDatabase;
use Qualimetrix\Infrastructure\Cache\Snapshot\SQLite\ImageWorkspace;
use Qualimetrix\Infrastructure\Cache\Snapshot\SQLite\Measurements\Relation;
use Qualimetrix\Infrastructure\Cache\Snapshot\SQLite\Measurements\Scalar;
use Qualimetrix\Infrastructure\Cache\Snapshot\SQLite\Measurements\Sequence;
use Qualimetrix\Infrastructure\Cache\Snapshot\SQLite\Measurements\ValueLookup;
use Qualimetrix\Subprocess\ChildProcess;
use ReflectionProperty;
use SQLite3;
use SQLite3Exception;
use UnexpectedValueException;
use WeakReference;

require_once \dirname(__DIR__, 5) . '/scripts/subprocess/ChildProcess.php';

#[CoversClass(ImageDatabase::class)]
#[CoversClass(ImageBudget::class)]
#[CoversClass(DatabaseFailure::class)]
#[CoversClass(DatabaseRecords::class)]
#[CoversClass(DatabaseSchema::class)]
#[CoversClass(DatabaseSection::class)]
#[CoversClass(Relation::class)]
#[CoversClass(Scalar::class)]
#[CoversClass(Sequence::class)]
#[CoversClass(ValueLookup::class)]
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
    public function itReadsExactRangesAndSparseClassSubjects(): void
    {
        $writer = ImageDatabase::create($this->image);
        $writer->append('owners', ['one', 'two', 'three']);
        $writer->append('outgoing', ['other']);
        $logical = [1, "X\0", 'logical', null, 'x'];
        $class = [3, "X\0c", 'class', 1, 'c'];
        $writer->appendMeasurements('subjects', [$logical, [2, 'file', 'file', null, 'f'], $class]);
        $writer->seal();
        $reader = ImageDatabase::open($this->image);
        self::assertSame(['two', 'three'], iterator_to_array($reader->cursor('owners', 2, 2)));
        self::assertSame([$logical, $class], iterator_to_array($reader->subjects(null)));
        self::assertSame([$class], iterator_to_array($reader->subjects("X\0c")));
        self::assertSame([$logical], iterator_to_array($reader->subjects(1)));
        self::assertSame([], iterator_to_array($reader->subjects('X')));
        $reader->verify();
    }

    #[Test]
    public function itRefusesASecondIdentityHitAndNonClassRowsInTheClassScan(): void
    {
        $lookup = DatabaseRecords::subjectDecoder('X');
        $first = [3, 'X', 'class', 1, 'data'];
        self::assertSame($first, $lookup($first));
        try {
            $lookup([4, 'X', 'class', 1, 'data']);
            self::fail('Accepted a duplicate canonical subject.');
        } catch (UnexpectedValueException $failure) {
            self::assertSame('Invalid snapshot subject lookup.', $failure->getMessage());
        }
        $this->expectException(UnexpectedValueException::class);
        DatabaseRecords::subjectDecoder(null)([1, 'file', 'file', null, 'data']);
    }

    #[Test]
    #[TestWith([0, 1])]
    #[TestWith([1, 0])]
    #[TestWith([1, 2])]
    #[TestWith([64_000_000, 2])]
    #[TestWith([\PHP_INT_MAX, \PHP_INT_MAX])]
    public function itRejectsShortOrInvalidRanges(int $first, int $count): void
    {
        $writer = ImageDatabase::create($this->image);
        $writer->append('graph', ['one']);
        $writer->seal();
        $reader = ImageDatabase::open($this->image);
        $this->expectException(UnexpectedValueException::class);
        iterator_to_array($reader->cursor('graph', $first, $count));
    }

    #[Test]
    public function itReadsOneClassAndItsWmc(): void
    {
        $relations = [
            'definitions' => [[1, 'class', 'complexity.wmc', 'definition']],
            'subjects' => [[1, 'class:Example', 'class', null, 'declaration']],
            'values' => [[1, 1, 0, 2, null, 0]],
        ];
        $writer = ImageDatabase::create($this->image);
        foreach ($relations as $relation => $rows) {
            $writer->appendMeasurements($relation, $rows);
        }
        $writer->seal();
        $reader = ImageDatabase::open($this->image);
        $reader->verify();
        foreach ($relations as $relation => $rows) {
            self::assertSame($rows, iterator_to_array($reader->measurements($relation)));
        }
    }

    #[Test]
    public function itPreservesBytesNumericExtremesAndOrderAcrossBatches(): void
    {
        $writer = ImageDatabase::create($this->image);
        $bytes = str_repeat("\xff\0", 32_768);
        $subjects = [[1, "X\0", 'logical', null, $bytes], [2, "x\0", 'class', 1, 'data']];
        $writer->appendMeasurements('subjects', $subjects);
        $values = [
            [1, 1, 0, \PHP_INT_MIN, null, 0],
            [1, 2, 0, \PHP_INT_MAX, null, 1],
            [1, 3, 1, 2.0, pack('E', 2.0), 2],
            [1, 4, 1, -0.0, pack('E', -0.0), 3],
            [1, 5, 1, \PHP_FLOAT_MAX, pack('E', \PHP_FLOAT_MAX), 0],
            [1, 6, 1, 5.0e-324, pack('E', 5.0e-324), 0],
            [2, 1, 2, null, null, 0],
            [2, 2, 3, null, null, 0],
            [2, 3, 4, null, null, 0],
        ];
        for ($i = 1; $i <= 6; ++$i) {
            $writer->appendMeasurements('definitions', [[$i, 'class', "k\0$i", $bytes]]);
        }
        foreach (array_chunk($values, 2) as $batch) {
            $writer->appendMeasurements('values', $batch);
        }
        $writer->append('summary', ['summary']);
        $writer->seal();
        $db = new SQLite3($this->image);
        self::assertTrue($db->exec('UPDATE measurements SET number=0.0 WHERE definition=4'));
        $db->close();
        $reader = ImageDatabase::open($this->image);
        $reader->verify();
        self::assertSame($subjects, iterator_to_array($reader->measurements('subjects')));
        self::assertSame(['summary'], iterator_to_array($reader->records('summary')));
        $read = iterator_to_array($reader->measurements('values'));
        self::assertSame($values, $read);
        self::assertSame(pack('E', -0.0), pack('E', $read[3][3]));
        $subject = iterator_to_array($reader->values(ValueLookup::Subject, 1));
        self::assertSame(\array_slice($values, 0, 6), $subject);
        self::assertSame(pack('E', -0.0), pack('E', $subject[3][3]));
        $definition = iterator_to_array($reader->values(ValueLookup::Definition, 4));
        self::assertSame(pack('E', -0.0), pack('E', $definition[0][3]));
    }

    #[Test]
    public function itSeeksSparseValuesInPrimaryAndRankingOrder(): void
    {
        $writer = $this->measurements();
        $writer->appendMeasurements('definitions', [[3, 'class', 'dit', 'data']]);
        for ($i = 2; $i <= 5; ++$i) {
            $writer->appendMeasurements('subjects', [[$i, "C$i", 'class', null, 'data']]);
        }
        $first = [1, 3, 0, 7, null, 1];
        $second = [2, 3, 3, null, null, 0];
        $third = [3, 3, 1, 7.0, pack('E', 7.0), 2];
        $last = [5, 3, 0, \PHP_INT_MAX, null, 0];
        $writer->appendMeasurements('values', [$first, [2, 1, 0, 1, null, 0], $second, $third, $last]);
        $writer->seal();
        $db = new SQLite3($this->image);
        self::assertTrue($db->exec('UPDATE measurements SET quality=4 WHERE subject=2 AND definition=1'));
        $db->close();
        $reader = ImageDatabase::open($this->image);
        self::assertSame([[1, 1, 0, 0, null, 0], $first], iterator_to_array($reader->values(ValueLookup::Subject, 1)));
        self::assertSame([], iterator_to_array($reader->values(ValueLookup::Subject, 4)));
        self::assertSame([], iterator_to_array($reader->values(ValueLookup::Definition, 2)));
        self::assertSame([$last, $first, $third, $second], iterator_to_array($reader->values(ValueLookup::Definition, 3)));
        $this->expectException(UnexpectedValueException::class);
        iterator_to_array($reader->measurements('values'));
    }

    #[Test]
    #[TestWith([ValueLookup::Subject, 0])]
    #[TestWith([ValueLookup::Definition, -1])]
    public function itRejectsNonPositiveLookupIds(ValueLookup $lookup, int $id): void
    {
        $this->measurements()->seal();
        $reader = ImageDatabase::open($this->image);
        $this->expectException(DatabaseFailure::class);
        iterator_to_array($reader->values($lookup, $id));
    }

    #[Test]
    public function itChecksBoundIdsAndSparseDefinitionOrder(): void
    {
        $sequence = new Sequence();
        $row = [2, 4, 0, 0, null, 0];
        self::assertNull($sequence->value($row, ValueLookup::Subject, 1));
        self::assertNull($sequence->value($row, ValueLookup::Definition, 1));
        self::assertSame($row, $sequence->value($row, ValueLookup::Subject, 2));
        self::assertNull($sequence->value($row, ValueLookup::Subject, 2));
        self::assertNull($sequence->value([2, 3, 0, 0, null, 0], ValueLookup::Subject, 2));
        self::assertNull($sequence->value([0, 4, 0, 0, null, 0], ValueLookup::Definition, 4));
    }

    private function measurements(): ImageDatabase
    {
        $writer = ImageDatabase::create($this->image);
        $writer->appendMeasurements('definitions', [[1, 'class', 'wmc', 'data'], [2, 'class', 'cbo', 'data']]);
        $writer->appendMeasurements('subjects', [[1, 'C', 'class', null, 'data']]);
        $writer->appendMeasurements('values', [[1, 1, 0, 0, null, 0]]);

        return $writer;
    }

    /** @param list<mixed> $row */
    #[Test]
    #[TestWith(['unknown', []])]
    #[TestWith(['definitions', [3, 'class', 'wmc', 'data']])]
    #[TestWith(['definitions', [4, 'class', 'dit', 'data']])]
    #[TestWith(['subjects', [2, 'C', 'class', null, 'data']])]
    #[TestWith(['subjects', [2, 'D', 'class', 2, 'data']])]
    #[TestWith(['subjects', [2, 'D', 'class', 0, 'data']])]
    #[TestWith(['values', [1, 1, 0, 2, null, 0]])]
    #[TestWith(['values', [2, 1, 0, 2, null, 0]])]
    #[TestWith(['values', [1, 3, 0, 2, null, 0]])]
    #[TestWith(['values', [1, 2, 0, 2.0, null, 0]])]
    #[TestWith(['values', [1, 2, 1, 2.0, null, 0]])]
    #[TestWith(['values', [1, 2, 1, 2.0, '12345678', 0]])]
    #[TestWith(['values', [1, 2, 1, \INF, "\x7f\xf0\0\0\0\0\0\0", 0]])]
    #[TestWith(['values', [1, 2, 2, 0, null, 0]])]
    #[TestWith(['values', [1, 2, 5, null, null, 0]])]
    #[TestWith(['values', [1, 2, 0, 2, null, 4]])]
    #[TestWith(['values', [1, 2, 0, 2, null, -1]])]
    #[TestWith(['values', [1, 2, 0, 2, null, 0, 0]])]
    public function itPoisonsTheWholeCandidateOnInvalidMeasurementInput(string $relation, array $row): void
    {
        $writer = $this->measurements();
        try {
            $writer->appendMeasurements($relation, [$row]);
            self::fail('Accepted invalid input.');
        } catch (DatabaseFailure) {
            $this->expectException(DatabaseFailure::class);
            $writer->seal();
        } finally {
            $writer->close();
        }
    }

    #[Test]
    #[TestWith(['definitions', "UPDATE definitions SET key='text' WHERE id=1"])]
    #[TestWith(['definitions', 'UPDATE definitions SET payload=zeroblob(8388608)'])]
    #[TestWith(['definitions', 'UPDATE definitions SET id=3 WHERE id=2'])]
    #[TestWith(['subjects', 'UPDATE subjects SET logical_id=1'])]
    #[TestWith(['subjects', 'UPDATE subjects SET canonical=zeroblob(8388608)'])]
    #[TestWith(['values', 'UPDATE measurements SET quality=4'])]
    #[TestWith(['values', 'UPDATE measurements SET number=zeroblob(8388608)'])]
    #[TestWith(['values', 'UPDATE measurements SET number=0.0'])]
    #[TestWith(['values', 'UPDATE measurements SET type=1, number=1.0, bits=zeroblob(8)'])]
    #[TestWith(['values', 'UPDATE measurements SET bits=zeroblob(8388608)'])]
    public function itBoundsMeasurementFieldsBeforeDelivery(string $relation, string $change): void
    {
        $this->measurements()->seal();
        $db = new SQLite3($this->image);
        self::assertTrue($db->exec($change));
        $db->close();
        $reader = ImageDatabase::open($this->image);
        $streams = [$reader->measurements($relation)];
        if ($relation === 'values') {
            $streams[] = $reader->values(ValueLookup::Subject, 1);
            $streams[] = $reader->values(ValueLookup::Definition, 1);
        }
        foreach ($streams as $stream) {
            $start = memory_get_usage();
            memory_reset_peak_usage();
            try {
                iterator_to_array($stream);
                self::fail('Invalid measurement accepted.');
            } catch (UnexpectedValueException) {
                self::assertLessThan(1_048_576, memory_get_peak_usage() - $start);
            }
        }
    }

    #[Test]
    public function itRejectsDecreasingPairsEvenWhenTheKeysAreUnique(): void
    {
        $writer = $this->measurements();
        $writer->appendMeasurements('subjects', [[2, 'D', 'class', null, 'data']]);
        $writer->appendMeasurements('values', [[2, 1, 0, 0, null, 0]]);
        try {
            $this->expectException(DatabaseFailure::class);
            $writer->appendMeasurements('values', [[1, 2, 0, 0, null, 0]]);
        } finally {
            $writer->close();
        }
    }

    #[Test]
    public function itRejectsAnOversizedMeasurementPayloadBeforeBinding(): void
    {
        $writer = ImageDatabase::create($this->image);
        try {
            $this->expectException(DatabaseFailure::class);
            $writer->appendMeasurements('definitions', [[1, 'class', 'wmc', str_repeat('x', 65_537)]]);
        } finally {
            $writer->close();
        }
    }

    #[Test]
    public function itRejectsChangedIndexBytesBeforeSqliteParsesTheCatalog(): void
    {
        $this->measurements()->seal();
        $image = file_get_contents($this->image);
        self::assertIsString($image);
        $changed = str_replace('number DESC', 'number ASC ', $image, $count);
        self::assertSame(1, $count);
        file_put_contents($this->image, $changed);
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('schema cell');
        ImageDatabase::open($this->image);
    }

    #[Test]
    public function itChecksForeignKeysOnSealedMeasurements(): void
    {
        $this->measurements()->seal();
        $db = new SQLite3($this->image);
        self::assertTrue($db->exec('PRAGMA foreign_keys=OFF; DELETE FROM subjects'));
        $db->close();
        $this->expectException(UnexpectedValueException::class);
        ImageDatabase::open($this->image)->verify();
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
        $pages = $connection->querySingle('PRAGMA page_count');
        self::assertIsInt($pages);
        self::assertSame($pages, $connection->querySingle('PRAGMA max_page_count=' . $pages));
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
    #[TestWith(['DROP INDEX ranking'])]
    #[TestWith(['DROP INDEX ranking; CREATE INDEX ranking ON measurements(subject, definition, number)'])]
    #[TestWith(['CREATE INDEX extra ON records(payload)'])]
    #[TestWith(['CREATE VIEW extra AS SELECT 1'])]
    #[TestWith(['ALTER TABLE records ADD COLUMN extra'])]
    #[TestWith(['CREATE TRIGGER extra AFTER INSERT ON records BEGIN SELECT 1; END'])]
    public function itRequiresTheExactSchema(string $change): void
    {
        $this->modify($change);
        $this->expectException(UnexpectedValueException::class);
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
        } catch (UnexpectedValueException) {
            self::assertLessThan(1_048_576, memory_get_peak_usage() - $start);
        }
        $this->expectException(UnexpectedValueException::class);
        $reader->verify();
    }

    #[Test]
    public function itRejectsUnknownRanges(): void
    {
        $this->modify('UPDATE records SET id=-1');
        $reader = ImageDatabase::open($this->image);
        $this->expectException(UnexpectedValueException::class);
        $reader->verify();
    }

    #[Test]
    #[TestWith([11, true])]
    #[TestWith([523, true])]
    #[TestWith([26, true])]
    #[TestWith([10, false])]
    #[TestWith([7, false])]
    #[TestWith([6, false])]
    #[TestWith([1, false])]
    public function itOnlyTreatsConfirmedEngineDamageAsCorruption(int $code, bool $damage): void
    {
        try {
            DatabaseFailure::checked(static fn() => throw new SQLite3Exception('private diagnostic', $code));
        } catch (DatabaseFailure|UnexpectedValueException|SnapshotReadFailure $failure) {
            self::assertSame($damage, $failure instanceof UnexpectedValueException);
            self::assertSame(($code & 0xff) === 7, $failure instanceof SnapshotReadFailure);
            self::assertSame($code & 0xff, $failure->getCode());
            self::assertStringNotContainsString('private diagnostic', $failure->getMessage());
            self::assertNull($failure->getPrevious());
        }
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
        } catch (UnexpectedValueException $failure) {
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
