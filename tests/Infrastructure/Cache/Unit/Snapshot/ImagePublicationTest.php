<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Cache\Unit\Snapshot;

use Closure;
use Generator;
use IteratorAggregate;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\ImageEnvelope;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\ImageSessionInterface;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\ImageWriteFailure;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\PendingImageInterface;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\SnapshotHistory;
use Qualimetrix\Analysis\Snapshot\Format\Publication;
use Qualimetrix\Analysis\Snapshot\Retention\HistoryCategory;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Cache\Contract\SnapshotLocation;
use Qualimetrix\Infrastructure\Cache\Snapshot\HeldImage;
use Qualimetrix\Infrastructure\Cache\Snapshot\ImageSession;
use Qualimetrix\Infrastructure\Cache\Snapshot\PendingImage;
use Qualimetrix\Infrastructure\Cache\Snapshot\ProjectFiles;
use Qualimetrix\Infrastructure\Cache\Snapshot\SQLite\DatabaseFailure;
use Qualimetrix\Infrastructure\Cache\Snapshot\SQLite\ImageDatabase;
use Qualimetrix\Infrastructure\Cache\Snapshot\SQLite\LinkedWorkspace;
use Qualimetrix\Infrastructure\Console\Exhaustion\OutOfMemoryHint;
use Qualimetrix\Subprocess\ChildProcess;
use ReflectionProperty;
use RuntimeException;
use SQLite3;
use SQLite3Exception;
use UnexpectedValueException;
use WeakReference;

require_once \dirname(__DIR__, 5) . '/scripts/subprocess/ChildProcess.php';

#[CoversClass(ProjectFiles::class)]
#[CoversClass(PendingImage::class)]
#[CoversClass(HeldImage::class)]
#[CoversClass(ImageSession::class)]
#[CoversClass(LinkedWorkspace::class)]
#[RequiresPhpExtension('sqlite3')]
final class ImagePublicationTest extends TestCase
{
    private string $base;
    private string $directory;
    private ProjectFiles $files;

    protected function setUp(): void
    {
        $this->base = \constant('QMX_TEST_PROCESS_ROOT') . '/publication-' . bin2hex(random_bytes(8));
        mkdir($this->base . '/project', 0700, true);
        $this->files = self::storage($this->base);
        $this->directory = $this->base . '/cache/snapshots/' . $this->files->projectKey();
    }

    #[Test]
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function itDiscardsAnInterruptedStageBeforeTheDatabaseIsOpened(): void
    {
        $script = <<<'PHP'
            namespace Qualimetrix\Core\FileTarget;
            use Qualimetrix\Core\Path\AbsolutePath;
            use Qualimetrix\Infrastructure\Cache\Snapshot\ProjectFiles;
            function fopen($path, $mode, ...$args) {
                $handle = \fopen($path, $mode, ...$args);
                if ($handle && str_contains($path, '/snapshots/') && TemporarySibling::ownsName(basename($path))) {
                    echo 'opened;';
                    posix_kill(getmypid(), SIGTERM);
                }
                return $handle;
            }
            require $argv[1];
            $files = new ProjectFiles(AbsolutePath::fromString($argv[2] . '/project'), AbsolutePath::fromString($argv[2] . '/cache'));
            pcntl_signal(SIGTERM, static fn() => throw new \RuntimeException('interrupted'));
            pcntl_async_signals(true);
            try {
                $files->beginImage();
            } catch (\RuntimeException $error) {
                echo $error->getMessage();
            }
            echo ';', count(glob($argv[2] . '/cache/snapshots/*/.qmx-*'));
            PHP;
        $result = ChildProcess::run([
            \PHP_BINARY, '-d', 'zend.exception_ignore_args=0', '-r', $script, \dirname(__DIR__, 5) . '/vendor/autoload.php', $this->base,
        ]);
        self::assertSame(0, $result['exitCode'], $result['stderr']);
        self::assertSame('opened;interrupted;0', $result['stdout']);
    }

    #[Test]
    #[TestWith([11, 1])]
    #[TestWith([523, 2])]
    #[TestWith([26, 2])]
    public function itReportsDamageDuringInsertionAsAWriteFailure(int $code, int $row): void
    {
        $candidate = $this->files->beginImage();
        try {
            $writer = new ReflectionProperty(PendingImage::class, 'writer')->getValue($candidate);
            self::assertInstanceOf(ImageDatabase::class, $writer);
            $db = new ReflectionProperty(ImageDatabase::class, 'db')->getValue($writer);
            self::assertInstanceOf(SQLite3::class, $db);
            $db->createFunction('fail_insert', static fn() => throw new SQLite3Exception('private text', $code), 0);
            $db->exec('CREATE TEMP TRIGGER fault BEFORE INSERT ON records WHEN NEW.id = ' . $row . ' BEGIN SELECT fail_insert(); END');
            $candidate->append('sources', ['first', 'last']);
            self::fail('Accepted a failed insert.');
        } catch (ImageWriteFailure $failure) {
            self::assertInstanceOf(DatabaseFailure::class, $failure->getPrevious());
            self::assertSame($code & 0xff, $failure->getPrevious()->getCode());
            self::assertStringNotContainsString('private text', $failure->getMessage());
        } finally {
            $candidate->discard();
        }
        self::assertSame([], $this->files->inventory());
    }

    #[Test]
    public function itPreservesProducerRefusalsDuringSourceTransfer(): void
    {
        $failure = new UnexpectedValueException('producer');
        $records = static function () use ($failure): Generator {
            yield 'first';
            throw $failure;
        };
        $candidate = $this->files->beginImage();
        try {
            $candidate->append('sources', $records());
            self::fail('Ignored a producer failure.');
        } catch (RuntimeException $error) {
            self::assertSame($failure, $error);
        } finally {
            $candidate->discard();
        }
    }

    #[Test]
    public function itHoldsOnlyTheLatestCompatibleImageUntilConsumption(): void
    {
        SnapshotLocation::requireSQLite();
        $older = $this->publish('1');
        $latest = $this->publish('2', 'pinned');
        self::assertSame('missing', $this->files->latest('other', $latest->build));
        self::assertSame('incompatible', $this->files->latest($latest->scope, 'other'));
        $selected = $this->files->latest($older->scope, $older->build);
        self::assertIsArray($selected);
        self::assertSame($latest->id, $selected[0]);
        unlink($this->directory . '/2-' . $latest->suffix());
        self::assertSame(['2'], iterator_to_array($selected[1]($latest->build)->records('measurement')));
    }

    #[Test]
    public function itRefusesARechecksummedBadHeaderWithoutSelectingAnOlderImage(): void
    {
        $this->publish('1');
        $latest = $this->publish('2');
        $bytes = str_repeat("\0", 8192);
        $receipt = ImageEnvelope::seal($latest->suffix(), \strlen($bytes), [$bytes], $latest->terminal(...));
        file_put_contents($this->directory . '/2-' . $latest->suffix(), implode('', iterator_to_array($receipt->publish([$bytes]))));
        $selected = $this->files->latest($latest->scope, $latest->build);
        self::assertIsArray($selected);
        self::assertSame($latest->id, $selected[0]);
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('image header');
        $selected[1]($latest->build);
    }

    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function itFixesBothReadCeilingsBeforeEitherExtraction(bool $same): void
    {
        $left = $this->publish('1');
        $right = $same ? $left : $this->publish('2');
        $limit = ini_set('memory_limit', (string) (memory_get_usage(true) + 32 * 1024 * 1024));
        self::assertIsString($limit);
        try {
            $pair = $this->files->holdPair($left->id, $right->id);
            ini_set('memory_limit', '-1');
            $sessions = [$pair[0]($left->build), $pair[1]($right->build)];
            foreach ($sessions as $session) {
                $session->checkpoint(1);
                try {
                    $session->checkpoint(25 * 1024 * 1024);
                    self::fail('Recomputed the original read ceiling.');
                } catch (RuntimeException $error) {
                    self::assertNotInstanceOf(UnexpectedValueException::class, $error);
                    self::assertStringContainsString('memory_limit', $error->getMessage());
                }
            }
        } finally {
            ini_set('memory_limit', $limit);
        }
    }

    #[Test]
    #[TestWith(['0'])]
    #[TestWith(['1'])]
    public function itUnwindsOnlyTheFailedTraversalEvenWithRetainedTraceArguments(string $ignore): void
    {
        $publication = $this->publish('1');
        $session = $this->files->hold($publication->id)($publication->build);
        $lease = WeakReference::create($session);
        $records = $session->records('sources');
        self::assertInstanceOf(IteratorAggregate::class, $records);
        $failed = $records->getIterator();
        $other = $records->getIterator();
        self::assertInstanceOf(Generator::class, $failed);
        self::assertInstanceOf(Generator::class, $other);
        self::assertSame('first-source', $other->current());
        self::assertSame('first-source', $failed->current());
        $previous = ini_set('zend.exception_ignore_args', $ignore);
        self::assertIsString($previous);
        try {
            $error = self::decoderFailure($failed);
            try {
                $failed->throw($error);
                self::fail('Decoder failure was swallowed.');
            } catch (RuntimeException $caught) {
                self::assertSame($error, $caught);
            }
        } finally {
            ini_set('zend.exception_ignore_args', $previous);
        }
        self::assertFalse($failed->valid());
        self::assertSame(self::sources(), iterator_to_array($records));
        unset($records, $session);
        self::assertSame(self::sources(), iterator_to_array($other));
        self::assertNull($lease->get());
        self::assertSame('decoder failed', $error->getMessage());
    }

    /** @param Generator<int, string> $cursor */
    private static function decoderFailure(Generator $cursor): RuntimeException
    {
        $cursor->next();

        return new RuntimeException('decoder failed');
    }

    /** @param list<array{int,int,int,int,null,int}> $rows */
    private function publishMeasurements(array $rows): ImageSessionInterface
    {
        $publication = self::publication($this->files);
        $candidate = $this->files->beginImage();
        try {
            $candidate->appendMeasurements('definitions', [[1, 'class', 'complexity.wmc', 'definition']]);
            $candidate->appendMeasurements('subjects', [[1, 'A', 'class', null, 'data'], [2, 'B', 'class', null, 'data']]);
            $candidate->appendMeasurements('values', $rows);
            $receipt = $candidate->seal(
                $publication->suffix(),
                $publication->terminal(...),
                static function (ImageSessionInterface $session) use ($rows): void {
                    self::assertSame($rows, iterator_to_array($session->measurements('values')));
                },
                static function (): void {},
            );
            $candidate->publish($receipt, static function (): void {});
        } finally {
            $candidate->discard();
        }

        return $this->files->hold($publication->id)($publication->build);
    }

    #[Test]
    public function itHoldsMeasurementCursorsAcrossPublicationAndSessionReleaseByTheCaller(): void
    {
        $rows = [[1, 1, 0, 2, null, 0]];
        $session = $this->publishMeasurements($rows);
        $lease = WeakReference::create($session);
        $cursor = $session->measurements('values');
        unset($session);
        foreach ($cursor as $row) {
            self::assertSame($rows[0], $row);
            self::assertSame($rows, iterator_to_array($cursor));
        }
        self::assertSame($rows, iterator_to_array($cursor));
        unset($cursor);
        self::assertNull($lease->get());
    }

    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function itInvalidatesSuspendedLookupsOnSessionRelease(bool $bySubject): void
    {
        $session = $this->publishMeasurements([[1, 1, 0, 2, null, 0]]);
        $stream = $bySubject ? $session->valuesForSubject(1) : $session->valuesForDefinition(1);
        foreach ($stream as $row) {
            self::assertSame(2, $row[3]);
            $session->release();
            $this->expectException(DatabaseFailure::class);
        }
        self::fail('Continued after session release.');
    }

    #[Test]
    public function itUnwindsOneLookupWhileAnotherRetainsTheImage(): void
    {
        $first = [1, 1, 0, 2, null, 0];
        $second = [2, 1, 0, 3, null, 1];
        $session = $this->publishMeasurements([$first, $second]);
        $lease = WeakReference::create($session);
        $subject = $session->valuesForSubject(1);
        $ranking = $session->valuesForDefinition(1);
        self::assertInstanceOf(IteratorAggregate::class, $subject);
        self::assertInstanceOf(IteratorAggregate::class, $ranking);
        $failed = $subject->getIterator();
        $other = $ranking->getIterator();
        self::assertInstanceOf(Generator::class, $failed);
        self::assertInstanceOf(Generator::class, $other);
        self::assertSame($second, $other->current());
        self::assertSame($first, $failed->current());
        self::assertSame([$second, $first], iterator_to_array($ranking));
        $error = new RuntimeException('decoder failed');
        try {
            $failed->throw($error);
            self::fail('Decoder failure was swallowed.');
        } catch (RuntimeException $caught) {
            self::assertSame($error, $caught);
        }
        self::assertFalse($failed->valid());
        self::assertSame([$first], iterator_to_array($subject));
        unset($session, $subject, $ranking);
        self::assertNotNull($lease->get());
        self::assertSame([$second, $first], iterator_to_array($other));
        self::assertNull($lease->get());
    }

    #[Test]
    #[TestWith(['write'])]
    #[TestWith(['validate'])]
    #[TestWith(['query'])]
    public function itCleansFrameLocalScratchAfterRealExhaustion(string $phase): void
    {
        $scratch = $this->base . '/scratch';
        mkdir($scratch, 0700);
        $result = ChildProcess::run([
            \PHP_BINARY, '-d', 'sys_temp_dir=' . $scratch, '-d', 'memory_limit=64M', '-r',
            'require $argv[1]; $argv[2]::exhaustInFrame($argv[3], $argv[4]);',
            \dirname(__DIR__, 5) . '/vendor/autoload.php', self::class, $this->base, $phase,
        ]);
        self::assertSame(4, $result['exitCode'], $result['stderr']);
        self::assertSame($phase, $result['stdout']);
        self::assertStringContainsString('Qualimetrix ran out of memory', $result['stderr']);
        self::assertSame(['.', '..'], scandir($scratch));
    }

    /** Keep the candidate off the global symbol table during fatal shutdown. */
    public static function exhaustInFrame(string $base, string $phase): void
    {
        $files = new ProjectFiles(
            AbsolutePath::fromString($base . '/project'),
            AbsolutePath::fromString($base . '/cache'),
            registerExhaustion: OutOfMemoryHint::register()->onExhaustion(...),
        );
        $candidate = $files->beginImage();
        $exhaust = static function () use ($phase): void {
            echo $phase;
            echo \strlen(str_repeat('x', 128 * 1024 * 1024));
        };
        if ($phase !== 'query') {
            $candidate->append('sources', self::sources());
        }
        if ($phase === 'write') {
            $exhaust();
        }
        $publication = self::publication($files);
        if ($phase === 'query') {
            $candidate->publish(self::seal($candidate, $publication, '1'), static function (): void {});
            $candidate->discard();
            $session = $files->holdForQuery($publication->id)($publication->build);
            $exhaust();
            $session->release();

            return;
        }
        $candidate->seal($publication->suffix(), $publication->terminal(...), $exhaust, static function (): void {});
    }

    #[Test]
    public function itOpensBothHeldImagesAfterAgeRemovalAndKeepsThePin(): void
    {
        $left = $this->publish('17');
        $right = $this->publish('0');
        $pin = $this->publish('23', 'release');
        $single = $this->files->hold($left->id);
        [$first, $second] = $this->files->holdPair($left->id, $right->id);

        $history = new SnapshotHistory($this->files);
        $now = $left->created + 31 * 86400;
        self::assertSame(['removed' => 2, 'temporary' => 0, 'skipped' => 0], $history->age($now));
        self::assertSame(0, $history->clear($now)['removed']);
        self::assertSame(['.', '..', '.lock', '3-' . $pin->suffix()], scandir($this->directory));
        self::assertSame(['23'], iterator_to_array($this->files->hold($pin->id)($pin->build)->records('measurement')));

        $a = $first($left->build);
        $b = $second($right->build);
        self::assertSame(['17'], iterator_to_array($a->records('measurement')));
        self::assertSame(['0'], iterator_to_array($b->records('measurement')));
        $session = $single($left->build);
        $lease = WeakReference::create($session);
        $records = $session->records('sources');
        unset($session);
        self::assertNotNull($lease->get());
        self::assertSame(self::sources(), iterator_to_array($records));
        unset($records);
        self::assertNull($lease->get());
        $this->expectException(LogicException::class);
        $single($left->build);
    }

    #[Test]
    public function itRequiresTheCandidatesOwnUnusedReceiptEvenForIdenticalImages(): void
    {
        $publication = self::publication($this->files);
        $first = $this->files->beginImage();
        $second = $this->files->beginImage();
        try {
            $receipt = self::seal($first, $publication, '1');
            $other = self::seal($second, $publication, '1');
            self::assertSame($receipt->terminal, $other->terminal);
            try {
                $second->publish($receipt, static function (): void {});
                self::fail('Accepted a receipt from another candidate.');
            } catch (LogicException) {
                self::assertSame([], $this->files->inventory());
            }
            $first->publish($receipt, static function (): void {});
            $this->expectException(LogicException::class);
            $first->publish($receipt, static function (): void {});
        } finally {
            $first->discard();
            $second->discard();
        }
    }

    #[Test]
    public function itRejectsADuplicateIdWithoutReplacingThePublishedImage(): void
    {
        $publication = $this->publish('1');
        $before = $this->files->inventory();
        $candidate = $this->files->beginImage();
        try {
            $receipt = self::seal($candidate, $publication, '2');
            try {
                $candidate->publish($receipt, static function (): void {});
                self::fail('Published a duplicate ID.');
            } catch (RuntimeException $error) {
                self::assertStringContainsString('already exists', $error->getMessage());
            }
        } finally {
            $candidate->discard();
        }
        self::assertSame('pending', $candidate->publicationState());
        self::assertSame($before, $this->files->inventory());
        $reader = $this->files->hold($publication->id)($publication->build);
        self::assertSame(['1'], iterator_to_array($reader->records('measurement')));
    }

    #[Test]
    public function itDiscardsARejectedValidationWithoutCreatingHistory(): void
    {
        $publication = self::publication($this->files);
        $candidate = $this->files->beginImage();
        $borrowed = null;
        try {
            $candidate->seal($publication->suffix(), $publication->terminal(...), static function (ImageSessionInterface $session) use (&$borrowed): void {
                $borrowed = $session;
                throw new RuntimeException('Unexpected roster.');
            }, static function (): void {});
            self::fail('Ignored validation refusal.');
        } catch (RuntimeException $caught) {
            self::assertSame('Unexpected roster.', $caught->getMessage());
        } finally {
            $candidate->discard();
        }
        self::assertSame('pending', $candidate->publicationState());
        self::assertSame(['.', '..'], scandir($this->directory));
        self::assertInstanceOf(ImageSessionInterface::class, $borrowed);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('not readable');
        $borrowed->verify();
    }

    #[Test]
    public function itHonoursInterruptionUnderThePublicationLockBeforeLinking(): void
    {
        $candidate = $this->files->beginImage();
        $cancelled = new RuntimeException('Interrupted.');
        try {
            $receipt = self::seal($candidate, self::publication($this->files), '7');
            $candidate->publish($receipt, function () use ($cancelled): void {
                if (is_file($this->directory . '/.lock')) {
                    throw $cancelled;
                }
            });
            self::fail('Ignored cancellation before linking.');
        } catch (RuntimeException $caught) {
            self::assertSame($cancelled, $caught);
        } finally {
            $candidate->discard();
        }
        self::assertSame('pending', $candidate->publicationState());
        self::assertSame(['.', '..', '.lock'], scandir($this->directory));
    }

    #[Test]
    public function itSkipsThePayloadDigestOnlyForFixedQuestions(): void
    {
        $publication = $this->publish('1');
        $path = $this->directory . '/1-' . $publication->suffix();
        $bytes = file_get_contents($path);
        self::assertIsString($bytes);
        $changed = str_replace('first-source', 'other-source', $bytes, $count);
        self::assertSame(1, $count);
        file_put_contents($path, $changed);
        self::assertSame(1, (new SnapshotHistory($this->files))->listing(1)['total']);
        $session = $this->files->holdForQuery($publication->id)($publication->build);
        self::assertSame(['1'], iterator_to_array($session->records('measurement')));
        self::assertSame('other-source', iterator_to_array($session->records('sources'))[0]);
        $session->release();

        $latest = $this->files->latest($publication->scope, $publication->build);
        self::assertIsArray($latest);
        $pair = $this->files->holdPair($publication->id, $publication->id);
        foreach ([$this->files->hold($publication->id), $latest[1], ...$pair] as $open) {
            try {
                $open($publication->build);
                self::fail('Accepted a changed payload on a strict read.');
            } catch (UnexpectedValueException $failure) {
                self::assertStringContainsString('payload digest', $failure->getMessage());
            }
        }
    }

    #[Test]
    public function itHoldsAPrivateReadOnlyLinkAcrossHistoryClearAndReplacement(): void
    {
        $publication = $this->publish('17');
        $path = $this->directory . '/1-' . $publication->suffix();
        $fallback = $this->files->holdForQuery($publication->id);
        foreach (['-journal', '-shm', '-wal'] as $sidecar) {
            file_put_contents($path . $sidecar, 'untouched');
        }
        chmod($path, 0400);
        chmod($this->directory, 0500);
        try {
            $session = $this->files->holdForQuery($publication->id)($publication->build);
            self::assertLinks($path, 2);
            self::assertSame(0400, fileperms($path) & 0777);
        } finally {
            chmod($this->directory, 0700);
        }
        self::assertSame(1, (new SnapshotHistory($this->files))->clear($publication->created)['removed']);
        self::assertFileDoesNotExist($path);
        $copy = $fallback($publication->build);
        file_put_contents($path, 'replacement');
        self::assertSame(self::sources(), iterator_to_array($session->records('sources')));
        self::assertSame(['summary:17'], iterator_to_array($session->records('summary')));
        self::assertSame(iterator_to_array($copy->records('summary')), iterator_to_array($session->records('summary')));
        self::assertSame(iterator_to_array($copy->records('measurement')), iterator_to_array($session->records('measurement')));
        $copy->release();
        $session->release();
        self::assertSame('replacement', file_get_contents($path));
        foreach (['-journal', '-shm', '-wal'] as $sidecar) {
            self::assertSame('untouched', file_get_contents($path . $sidecar));
        }
    }

    #[Test]
    #[TestWith(['replacement'])]
    #[TestWith(['-wal'])]
    public function itRefusesChangedPrivateNamesWithoutRemovingForeignFiles(string $change): void
    {
        $publication = $this->publish('17');
        $path = $this->directory . '/1-' . $publication->suffix();
        $session = $this->files->holdForQuery($publication->id)($publication->build);
        $workspace = new ReflectionProperty(ImageSession::class, 'workspace')->getValue($session);
        self::assertInstanceOf(LinkedWorkspace::class, $workspace);
        $link = $workspace->path();
        $foreign = $link . $change;
        if ($change === 'replacement') {
            unlink($link);
            $foreign = $link;
        }
        file_put_contents($foreign, 'foreign');
        try {
            try {
                iterator_to_array($session->records('summary'));
                self::fail('Read from a changed workspace.');
            } catch (RuntimeException $error) {
                self::assertStringContainsString($change === 'replacement' ? 'image changed' : 'workspace contents', $error->getMessage());
            }
            $session->release();
            self::assertSame('foreign', file_get_contents($foreign));
            self::assertLinks($path, 1);
        } finally {
            unlink($foreign);
            rmdir(\dirname($link));
        }
    }

    #[Test]
    #[TestWith(['disabled'])]
    #[TestWith(['refused'])]
    #[TestWith(['race'])]
    #[TestWith(['interrupt'])]
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function itCleansFailedAndInterruptedQueryLinks(string $fault): void
    {
        $publication = $this->publish('17');
        $path = $this->directory . '/1-' . $publication->suffix();
        $scratch = $this->base . '/scratch';
        mkdir($scratch, 0700);
        $script = <<<'PHP'
            namespace Qualimetrix\Infrastructure\Cache\Snapshot\SQLite;
            function link($source, $destination) {
                echo 'attempt;';
                if ($GLOBALS['fault'] === 'refused') {
                    return false;
                }
                if ($GLOBALS['fault'] === 'race') {
                    rename($source, $source . '.old');
                    file_put_contents($source, 'replacement');
                }
                $ok = \link($source, $destination);
                if ($GLOBALS['fault'] === 'interrupt') {
                    posix_kill(getmypid(), SIGTERM);
                }
                return $ok;
            }
            require $argv[1];
            $fault = $argv[5];
            pcntl_async_signals(true);
            pcntl_signal(SIGTERM, static fn() => throw new \RuntimeException('interrupted'));
            try {
                $argv[2]::readQuery($argv[3], $argv[4], $argv[6]);
            } catch (\RuntimeException $error) {
                echo $error->getMessage();
            }
            PHP;
        $result = ChildProcess::run([
            \PHP_BINARY, '-d', 'sys_temp_dir=' . $scratch, '-d', 'disable_functions=' . ($fault === 'disabled' ? 'link' : ''),
            '-r', $script, \dirname(__DIR__, 5) . '/vendor/autoload.php', self::class, $this->base, $publication->id, $fault, $publication->build,
        ]);
        self::assertSame(0, $result['exitCode'], $result['stderr']);
        self::assertSame('', $result['stderr']);
        self::assertSame(($fault === 'disabled' ? '' : 'attempt;') . ($fault === 'interrupt' ? 'interrupted' : '17'), $result['stdout']);
        self::assertSame(['.', '..'], scandir($scratch));
        self::assertLinks($path, 1);
        if ($fault === 'race') {
            self::assertSame('replacement', file_get_contents($path));
        }
    }

    private static function assertLinks(string $path, int $expected): void
    {
        clearstatcache();
        $stat = stat($path);
        self::assertIsArray($stat);
        self::assertSame($expected, $stat['nlink']);
    }

    public static function readQuery(string $base, string $id, string $build): void
    {
        $session = self::storage($base)->holdForQuery($id)($build);
        echo implode('', iterator_to_array($session->records('measurement')));
        $session->release();
    }

    #[Test]
    #[TestWith([18, "\x02\x02"])]
    #[TestWith([28, "\x00\x00\x00\x01"])]
    #[TestWith([92, "\xff\xff\xff\xff"])]
    #[TestWith([100, "\x05"])]
    #[TestWith([110, "\x00\x00"])]
    #[TestWith([-1, '!'])]
    public function itRefusesDamagedNativeQueriesAndDropsTheLink(int $offset, string $damage): void
    {
        $publication = $this->publish('17');
        $path = $this->directory . '/1-' . $publication->suffix();
        $bytes = file_get_contents($path);
        self::assertIsString($bytes);
        file_put_contents($path, substr_replace($bytes, $damage, $offset, \strlen($damage)));
        try {
            $this->files->holdForQuery($publication->id)($publication->build);
            self::fail('Accepted damaged native snapshot.');
        } catch (UnexpectedValueException) {
            self::assertLinks($path, 1);
            self::assertFileDoesNotExist($path . '-wal');
            self::assertFileDoesNotExist($path . '-shm');
        }
    }

    #[Test]
    public function itKeepsOldPinsButRejectsTheBuildBeforeParsingTheBody(): void
    {
        $pin = $this->publish('17', 'old');
        $path = $this->directory . '/1-' . $pin->suffix();
        $body = "QMX-SQLITE\x03" . pack('N', 3) . "old\n";
        file_put_contents($path, $body . $pin->terminal(hash('sha256', $body)));
        $history = new SnapshotHistory($this->files);
        self::assertSame('old', $history->listing(1)['snapshots'][0]['pin']);
        self::assertSame(0, $history->clear($pin->created)['removed']);
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Incompatible snapshot');
        $this->files->holdForQuery($pin->id)('new');
    }

    #[Test]
    public function itReadsTheHeldQueryImageAfterPathReplacementAndInvalidatesItOnRelease(): void
    {
        $publication = $this->publish('17');
        $held = $this->files->holdForQuery($publication->id);
        $path = $this->directory . '/1-' . $publication->suffix();
        rename($path, $this->base . '/original');
        file_put_contents($path, 'replacement');
        $session = $held($publication->build);
        self::assertSame(['17'], iterator_to_array($session->records('measurement')));
        $session->release();
        self::assertSame('replacement', file_get_contents($path));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Closed or incomplete snapshot workspace');
        iterator_to_array($session->records('measurement'));
    }

    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function itClosesTheHeldInputBeforeIterationOnBuildRefusal(bool $query): void
    {
        $publication = $this->publish('0');
        $path = $this->directory . '/1-' . $publication->suffix();
        $matching = static fn(): array => array_filter(get_resources('stream'), static fn($stream): bool => (stream_get_meta_data($stream)['uri'] ?? null) === $path);
        $held = $query ? $this->files->holdForQuery($publication->id) : $this->files->hold($publication->id);
        self::assertCount(1, $matching());
        try {
            $held('other');
            self::fail('Accepted an incompatible build.');
        } catch (UnexpectedValueException $failure) {
            self::assertStringContainsString('Incompatible snapshot', $failure->getMessage());
            self::assertCount(0, $matching(), $failure->getMessage());
        }
    }

    #[Test]
    public function itReleasesRefusedReadsWhileTheExceptionStillHoldsArguments(): void
    {
        $scratch = $this->base . '/scratch';
        mkdir($scratch, 0700);
        $result = ChildProcess::run([
            \PHP_BINARY, '-d', 'zend.exception_ignore_args=0', '-d', 'sys_temp_dir=' . $scratch, '-r',
            'require $argv[1]; echo $argv[2]::refuseRead($argv[3]) ? "verified" : "scratch retained";',
            \dirname(__DIR__, 5) . '/vendor/autoload.php', self::class, $this->base,
        ]);
        self::assertSame(0, $result['exitCode'], $result['stderr'] . $result['stdout']);
        self::assertSame('', $result['stderr']);
        self::assertSame('verified', $result['stdout']);
    }

    public static function refuseRead(string $base): bool
    {
        $publication = self::publication(self::storage($base));
        $receipt = ImageEnvelope::seal($publication->suffix(), 1, ['a'], $publication->terminal(...));
        $bytes = implode('', iterator_to_array($receipt->publish(['a'])));
        $handle = fopen('php://memory', 'w+b');
        self::assertIsResource($handle);
        fwrite($handle, substr($bytes, 0, -1));
        rewind($handle);
        $input = new HeldImage(
            [$publication->suffix(), $handle, $base . '/missing'],
            $base . '/project',
            $publication->id,
            static fn(): Closure => static fn() => throw new RuntimeException('Cleanup failed.'),
        );
        try {
            $input->open($publication->build);
            self::fail('Accepted a truncated terminal.');
        } catch (UnexpectedValueException $failure) {
            return !\is_resource($handle) && scandir(sys_get_temp_dir()) === ['.', '..'] && $failure->getMessage() !== '';
        }
    }

    #[Test]
    public function itRefusesAReplacedSealedImageAndPreservesTheReplacement(): void
    {
        $scratch = $this->base . '/scratch';
        mkdir($scratch, 0700);
        $result = ChildProcess::run([
            \PHP_BINARY, '-d', 'sys_temp_dir=' . $scratch, '-r',
            <<<'PHP'
                namespace Qualimetrix\Infrastructure\Cache\Snapshot;
                function filesize($path) {
                    throw new \LogicException('Must measure the held image.');
                }
                require $argv[1];
                $argv[2]::replaceSealedImage($argv[3]);
                echo "verified";
                PHP,
            \dirname(__DIR__, 5) . '/vendor/autoload.php', self::class, $this->base,
        ]);
        self::assertSame(0, $result['exitCode'], $result['stderr'] . $result['stdout']);
        self::assertSame('', $result['stderr']);
        self::assertSame('verified', $result['stdout']);
        self::assertSame(['.', '..'], scandir($this->directory));
    }

    /** Runs with a dedicated sys_temp_dir so no other writer can be selected. */
    public static function replaceSealedImage(string $base): void
    {
        self::assertSame($base . '/scratch', sys_get_temp_dir());
        $files = self::storage($base);
        $candidate = $files->beginImage();
        $receipt = self::seal($candidate, self::publication($files), '9');
        $path = self::onlyEntry(self::onlyEntry(sys_get_temp_dir()));
        rename($path, $base . '/original');
        copy($base . '/original', $path);
        chmod($path, 0600);
        try {
            $candidate->publish($receipt, static function (): void {});
            self::fail('Published from a different inode.');
        } catch (RuntimeException) {
            self::assertSame('pending', $candidate->publicationState());
        }
        try {
            $candidate->discard();
        } catch (RuntimeException) {
            // Cleanup can report the same identity change.
        }
        self::assertFileEquals($base . '/original', $path);
    }

    private static function onlyEntry(string $directory): string
    {
        $names = scandir($directory);
        self::assertIsArray($names);
        $entries = array_values(array_diff($names, ['.', '..']));
        self::assertCount(1, $entries);

        return $directory . '/' . $entries[0];
    }

    private static function storage(string $base): ProjectFiles
    {
        return new ProjectFiles(AbsolutePath::fromString($base . '/project'), AbsolutePath::fromString($base . '/cache'));
    }

    private static function publication(ProjectFiles $files, ?string $pin = null): Publication
    {
        $scope = hash('sha256', 'scope');
        $created = 1_700_000_000;

        return new Publication(
            $files->projectKey(),
            $scope,
            hash('sha256', 'build'),
            Publication::newId($created, $scope, 'roster'),
            $created,
            $pin === null ? HistoryCategory::Explicit : HistoryCategory::Pin,
            $pin,
        );
    }

    /** @return list<string> */
    private static function sources(): array
    {
        return ['first-source', str_repeat("\0\n", 32_768), 'last-source'];
    }

    private static function seal(PendingImageInterface $candidate, Publication $publication, string $scalar): ImageEnvelope
    {
        $candidate->append('sources', self::sources());
        $candidate->append('summary', ['summary:' . $scalar]);
        $candidate->append('measurement', [$scalar]);

        return $candidate->seal(
            $publication->suffix(),
            $publication->terminal(...),
            static function (ImageSessionInterface $session) use ($scalar): void {
                self::assertSame([$scalar], iterator_to_array($session->records('measurement')));
            },
            static function (): void {},
        );
    }

    private function publish(string $scalar, ?string $pin = null): Publication
    {
        $publication = self::publication($this->files, $pin);
        $candidate = $this->files->beginImage();
        try {
            $receipt = self::seal($candidate, $publication, $scalar);
            $candidate->publish($receipt, static function (): void {});
        } finally {
            $candidate->discard();
        }
        self::assertSame('committed', $candidate->publicationState());

        return $publication;
    }
}
