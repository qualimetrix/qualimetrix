<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Parallel\Unit\Strategy;

use FilesystemIterator;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Qualimetrix\Analysis\Evidence\Cohesion\Runtime\LcomCollectionConfigurationStore;
use Qualimetrix\Analysis\Evidence\DependencyModel\Extraction\DependencyVisitor;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricName;
use Qualimetrix\Analysis\Evidence\Size\LocCollector;
use Qualimetrix\Analysis\Finding\RuleConfiguration\OptionForms\RuleOptionDocumentForms;
use Qualimetrix\Analysis\Run\Contract\Collection\FileProcessingResult;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceRequest;
use Qualimetrix\Analysis\Run\Contract\Collection\SuccessfulFileProcessing;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Infrastructure\Console\Terminal\Diagnostics\ErrorStream;
use Qualimetrix\Infrastructure\Git\Comparison\BlobVersion;
use Qualimetrix\Infrastructure\Parallel\FileProcessingTaskFactory;
use Qualimetrix\Infrastructure\Parallel\Strategy\AmphpParallelStrategy;
use Qualimetrix\Infrastructure\Parallel\WorkerContextFactory;
use Qualimetrix\Infrastructure\Parallel\WorkerNotes;
use Qualimetrix\Infrastructure\Parallel\WorkerPool;
use Qualimetrix\Infrastructure\Parallel\WorkerRequest;
use Qualimetrix\Infrastructure\Parallel\WorkerStartFailure;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionMethod;
use SplFileInfo;
use WeakReference;

#[CoversClass(AmphpParallelStrategy::class)]
final class AmphpParallelStrategyTest extends TestCase
{
    private AmphpParallelStrategy $strategy;
    private string $tempDir;

    protected function setUp(): void
    {
        $this->strategy = $this->createStrategy();
        $this->tempDir = sys_get_temp_dir() . '/qmx-test-' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0755, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tempDir)) {
            $this->removeDirectory($this->tempDir);
        }
    }

    #[Test]
    public function itReleasesVersionDemandEvenWhenSequentialFallbackFails(): void
    {
        $version = new BlobVersion(str_repeat('a', 40));
        $reference = WeakReference::create($version);
        $resolve = static fn(): SourceRequest => new SourceRequest($version);
        $files = $this->createTestFiles(1);
        try {
            $this->strategy->execute($files, static fn(): never => throw new LogicException('failed'), $resolve);
            self::fail('The fallback failure must propagate.');
        } catch (LogicException $failure) {
            self::assertSame('failed', $failure->getMessage());
        }
        // The exception trace can retain execute() arguments when zend.exception_ignore_args=0.
        unset($failure, $resolve, $version);
        gc_collect_cycles();
        self::assertNull($reference->get());
        $results = $this->strategy->execute($files, self::resultFor(...));
        self::assertNull($results[0]->matchedVersion);
        self::assertNull($results[0]->observation);
    }

    #[Test]
    public function itSetsAndGetsWorkerCount(): void
    {
        $this->strategy->setWorkerCount(8);

        self::assertSame(8, $this->strategy->getWorkerCount());
    }

    #[Test]
    public function itEnforcesMinimumWorkerCountOfOne(): void
    {
        $this->strategy->setWorkerCount(0);

        self::assertSame(1, $this->strategy->getWorkerCount());
    }

    #[Test]
    public function itEnforcesMinimumWorkerCountForNegativeValues(): void
    {
        $this->strategy->setWorkerCount(-5);

        self::assertSame(1, $this->strategy->getWorkerCount());
    }

    #[Test]
    public function itSetsMinFilesForParallel(): void
    {
        $this->strategy->setMinFilesForParallel(200);

        // We can't directly read the private property, but we can verify behavior
        // by checking that small file sets fall back to sequential
        $files = $this->createTestFiles(50);
        $processor = fn(SplFileInfo $file): FileProcessingResult => self::resultFor($file);

        // With 50 files and threshold of 200, should fall back to sequential
        $results = $this->strategy->execute($files, $processor);

        self::assertCount(50, $results);
    }

    #[Test]
    public function itForwardsTheDependencyTraversalParticipantClassToEverySerializedTask(): void
    {
        if (WorkerPool::unavailableCapability() !== null) {
            self::markTestSkipped('Parallel worker transport is unavailable.');
        }

        $this->strategy->setMinFilesForParallel(1);
        $this->strategy->setWorkerCount(2);
        $this->strategy->setProjectRoot(AbsolutePath::fromString($this->tempDir));

        $results = $this->strategy->execute(
            $this->createTestFiles(2),
            static fn(): never => throw new LogicException('Parallel execution must not use the fallback.'),
        );

        self::assertCount(2, $results);
        foreach ($results as $result) {
            self::assertTrue($result->isSuccessful());
        }
    }

    #[Test]
    public function itPublishesTheNamedLinkInAWorkerForSuccessAndReadFailure(): void
    {
        if (WorkerPool::unavailableCapability() !== null) {
            self::markTestSkipped('Parallel worker transport is unavailable.');
        }

        $outside = $this->tempDir . '-outside';
        mkdir($this->tempDir . '/src');
        mkdir($outside);
        file_put_contents($outside . '/Actual.php', '<?php class Actual {}');
        symlink($outside . '/Actual.php', $this->tempDir . '/src/Named.php');
        symlink($outside . '/Missing.php', $this->tempDir . '/src/Missing.php');

        try {
            $this->strategy->setProjectRoot(AbsolutePath::fromString($this->tempDir));
            $this->strategy->setMinFilesForParallel(1);
            $this->strategy->setWorkerCount(2);

            $results = $this->strategy->execute(
                [new SplFileInfo('./src/../src/Named.php'), new SplFileInfo($this->tempDir . '/src/Missing.php')],
                static fn(): never => throw new LogicException('Parallel execution must not use the fallback.'),
            );

            self::assertCount(2, $results);
            self::assertTrue($results[0]->isSuccessful());
            self::assertSame('src/Named.php', $results[0]->filePath->value());
            self::assertFalse($results[1]->isSuccessful());
            self::assertSame('src/Missing.php', $results[1]->filePath->value());
        } finally {
            unlink($outside . '/Actual.php');
            rmdir($outside);
        }
    }

    #[Test]
    public function itHandlesEmptyFilesList(): void
    {
        $callCount = 0;
        $processor = function (SplFileInfo $file) use (&$callCount): FileProcessingResult {
            $callCount++;
            return self::resultFor($file);
        };

        $results = $this->strategy->execute([], $processor);

        self::assertSame(0, $callCount);
        self::assertSame([], $results);
    }

    #[Test]
    public function itFallsBackToSequentialWhenFileCountBelowThreshold(): void
    {
        // Default threshold is 100 files
        $files = $this->createTestFiles(50);

        $callCount = 0;
        $processor = function (SplFileInfo $file) use (&$callCount): FileProcessingResult {
            $callCount++;
            return self::resultFor($file);
        };

        $results = $this->strategy->execute($files, $processor);

        self::assertSame(50, $callCount);
        self::assertCount(50, $results);
    }

    #[Test]
    public function itFallsBackToSequentialWhenProjectRootNotSet(): void
    {
        // Set enough files to pass threshold
        $this->strategy->setMinFilesForParallel(10);
        $files = $this->createTestFiles(20);

        // Don't set projectRoot - should cause fallback

        $callCount = 0;
        $processor = function (SplFileInfo $file) use (&$callCount): FileProcessingResult {
            $callCount++;
            return self::resultFor($file);
        };

        $results = $this->strategy->execute($files, $processor);

        // Should fall back to sequential
        self::assertSame(20, $callCount);
        self::assertCount(20, $results);
    }

    #[Test]
    public function itFallsBackToSequentialWhenCollectorClassesEmpty(): void
    {
        $files = $this->createTestFiles(20);

        $this->strategy = $this->createStrategy([]);
        $this->strategy->setMinFilesForParallel(10);
        $this->strategy->setProjectRoot(AbsolutePath::fromString($this->tempDir));

        $callCount = 0;
        $processor = function (SplFileInfo $file) use (&$callCount): FileProcessingResult {
            $callCount++;
            return self::resultFor($file);
        };

        $results = $this->strategy->execute($files, $processor);

        // Should fall back to sequential
        self::assertSame(20, $callCount);
        self::assertCount(20, $results);
    }

    #[Test]
    public function itExecutesSequentialWithMultipleFiles(): void
    {
        $files = $this->createTestFiles(5);

        $processedFiles = [];
        $processor = function (SplFileInfo $file) use (&$processedFiles): FileProcessingResult {
            $processedFiles[] = $file->getPathname();
            return self::resultFor($file);
        };

        $results = $this->strategy->execute($files, $processor);

        self::assertCount(5, $results);
        self::assertCount(5, $processedFiles);

        // Verify all files were processed
        foreach ($files as $index => $file) {
            self::assertSame($file->getPathname(), $results[$index]->error());
            self::assertSame($file->getPathname(), $processedFiles[$index]);
        }
    }

    #[Test]
    public function itUsesLoggerForDebugMessages(): void
    {
        $logger = $this->createMock(LoggerInterface::class);

        // Expect debug message about file count below threshold
        $logger->expects($this->once())
            ->method('debug')
            ->with(
                'AmphpParallelStrategy: file count below threshold, using sequential',
                self::callback(fn(array $context): bool => isset($context['files_count'], $context['threshold'])),
            );

        $strategy = $this->createStrategy(logger: $logger);
        $strategy->setMinFilesForParallel(100);

        $files = $this->createTestFiles(50);
        $processor = fn(SplFileInfo $file): FileProcessingResult => self::resultFor($file);

        $strategy->execute($files, $processor);
    }

    #[Test]
    public function itLogsWarningWhenProjectRootNotSet(): void
    {
        $logger = $this->createMock(LoggerInterface::class);

        // Expect warning message about missing project root
        $logger->expects($this->once())->method('warning')->with('AmphpParallelStrategy: project root not set, using sequential fallback');

        $strategy = $this->createStrategy(logger: $logger);
        $strategy->setMinFilesForParallel(10);

        $files = $this->createTestFiles(20);
        $processor = fn(SplFileInfo $file): FileProcessingResult => self::resultFor($file);

        $strategy->execute($files, $processor);
    }

    #[Test]
    public function itLogsWarningWhenCollectorClassesNotConfigured(): void
    {
        $logger = $this->createMock(LoggerInterface::class);

        // Expect warning message about missing collector classes
        $logger->expects($this->once())
            ->method('warning')
            ->with('AmphpParallelStrategy: collector classes not configured, using sequential fallback');

        $strategy = $this->createStrategy([], $logger);
        $strategy->setMinFilesForParallel(10);
        $strategy->setProjectRoot(AbsolutePath::fromString($this->tempDir));
        // Don't set collector classes

        $files = $this->createTestFiles(20);
        $processor = fn(SplFileInfo $file): FileProcessingResult => self::resultFor($file);

        $strategy->execute($files, $processor);
    }

    #[Test]
    public function itDefaultsToFourWorkers(): void
    {
        $strategy = $this->createStrategy();

        self::assertSame(4, $strategy->getWorkerCount());
    }

    #[Test]
    public function itAcceptsLargeWorkerCount(): void
    {
        $this->strategy->setWorkerCount(32);

        self::assertSame(32, $this->strategy->getWorkerCount());
    }

    #[Test]
    public function itPreservesRichProcessorResultsDuringSequentialFallback(): void
    {
        $files = $this->createTestFiles(3);
        $expected = [];
        foreach ($files as $index => $file) {
            $expected[] = FileProcessingResult::success(
                RelativePath::fromString($file->getFilename()),
                new SuccessfulFileProcessing(
                    MetricBag::fromArray([MetricName::SIZE_LOC => $index + 1])
                        ->withEntry('fixture', ['path' => $file->getFilename(), 'index' => $index]),
                    classLikeDeclarations: [],
                ),
            );
        }

        $processedFiles = [];
        $processor = static function (SplFileInfo $file) use (&$processedFiles, $expected): FileProcessingResult {
            $processedFiles[] = $file->getFilename();

            return $expected[\count($processedFiles) - 1];
        };

        $results = $this->strategy->execute($files, $processor);

        self::assertSame($expected, $results);
        self::assertSame(array_map(static fn(SplFileInfo $file): string => $file->getFilename(), $files), $processedFiles);
        foreach ($results as $index => $result) {
            self::assertSame($files[$index]->getFilename(), $result->filePath->value());
            self::assertSame($index + 1, $result->fileBag()->get(MetricName::SIZE_LOC));
            self::assertSame([['path' => $files[$index]->getFilename(), 'index' => $index]], $result->fileBag()->entries('fixture'));
        }
    }

    #[Test]
    public function itRefusesSwappedSuccessfulWorkerResultsEvenWhenFallbackIsPending(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('warning');
        $strategy = $this->createStrategy(logger: $logger);
        $root = AbsolutePath::fromString($this->tempDir)->canonicalize();
        $a = RelativePath::fromString('A.php');
        $b = RelativePath::fromString('B.php');
        $first = FileProcessingResult::success($a, new SuccessfulFileProcessing(MetricBag::fromArray([]), []));
        $second = FileProcessingResult::success($b, new SuccessfulFileProcessing(MetricBag::fromArray([]), []));
        $executions = [
            ['path' => $root->joinRelative($a), 'expected' => $a, 'request' => null, 'await' => static fn(): FileProcessingResult => $second],
            ['path' => $root->joinRelative($b), 'expected' => $b, 'request' => null, 'await' => static fn(): FileProcessingResult => $first],
        ];
        $notes = new WorkerNotes(new ErrorStream());
        $pool = WorkerPool::open(2, $logger, new WorkerContextFactory(new WorkerRequest(2), $notes, $logger), $notes);
        try {
            $this->expectException(LogicException::class);
            $this->expectExceptionMessage('Worker returned "B.php" for the task submitted for "A.php".');
            (new ReflectionMethod($strategy, 'collectBatch'))->invoke($strategy, $pool, $executions, new WorkerStartFailure('submit failed'));
        } finally {
            $pool->abort();
        }
    }

    #[Test]
    public function itRetriesFailedAwaitsBeforeTheUnsubmittedTailAndKeepsCompletedResultsInPlace(): void
    {
        $warnings = [];
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->exactly(2))->method('warning')->willReturnCallback(
            static function (string $message) use (&$warnings): void {
                $warnings[] = $message;
            },
        );
        $strategy = $this->createStrategy(logger: $logger);
        $root = realpath($this->tempDir);
        self::assertNotFalse($root);
        $projectRoot = AbsolutePath::fromString($root);
        $strategy->setProjectRoot($projectRoot);
        $files = $this->createTestFiles(5);
        $paths = array_map(static fn(SplFileInfo $file): RelativePath => RelativePath::fromString($file->getFilename()), $files);
        $success = FileProcessingResult::success(
            RelativePath::fromString($files[1]->getFilename()),
            new SuccessfulFileProcessing(MetricBag::fromArray([]), []),
        );
        $request = new WorkerRequest(2);
        $notes = new WorkerNotes(new ErrorStream());
        $pool = WorkerPool::open(2, $logger, new WorkerContextFactory($request, $notes, $logger), $notes);
        try {
            // Inject the await outcomes directly so the test does not depend on process timing.
            $executions = [
                ['path' => $projectRoot->joinRelative($paths[0]), 'expected' => $paths[0], 'request' => null, 'await' => static fn(): never => throw new WorkerStartFailure('await failed')],
                ['path' => $projectRoot->joinRelative($paths[1]), 'expected' => $paths[1], 'request' => null, 'await' => static fn(): FileProcessingResult => $success],
                ['path' => $projectRoot->joinRelative($paths[2]), 'expected' => $paths[2], 'request' => null, 'await' => static fn(): never => throw new LogicException('file failed')],
            ];
            [$collected, $failure] = (new ReflectionMethod($strategy, 'collectBatch'))->invoke(
                $strategy,
                $pool,
                $executions,
                new WorkerStartFailure('submit failed'),
            );
        } finally {
            $pool->abort();
        }

        $processed = [];
        $processor = static function (SplFileInfo $file) use (&$processed): FileProcessingResult {
            $processed[] = $file;
            return self::resultFor($file);
        };
        $results = (new ReflectionMethod($strategy, 'finishSequentially'))->invoke($strategy, $files, $collected, $processor, $failure);

        self::assertSame([$files[0], $files[3], $files[4]], $processed);
        self::assertSame(
            array_map(static fn(SplFileInfo $file): string => $file->getFilename(), $files),
            array_map(static fn(FileProcessingResult $result): string => $result->filePath->value(), $results),
        );
        self::assertSame($success, $results[1]);
        self::assertSame('file failed', $results[2]->error());
        self::assertSame([
            'AmphpParallelStrategy: file processing failed',
            'Parallel worker replacement failed; processing 3 remaining files sequentially: submit failed',
        ], $warnings);
    }

    #[Test]
    public function itRefusesAnExplicitRequestWhenProcOpenIsDisabled(): void
    {
        $run = $this->withoutProcOpen(true);
        self::assertSame(3, $run['code']);
        self::assertStringContainsString('proc_open', $run['message']);
        self::assertStringContainsString('--workers=2', $run['message']);
        self::assertStringContainsString('--workers=0', $run['message']);
        self::assertSame([], $run['warnings']);
    }

    #[Test]
    public function itWarnsOnceAndProfilesEachFileForAnUnavailableAutomaticRequest(): void
    {
        $run = $this->withoutProcOpen(false);
        self::assertSame(0, $run['code']);
        self::assertSame(20, $run['processed']);
        self::assertSame(range(0, 19), $run['observed']);
        self::assertCount(1, $run['warnings']);
        self::assertStringContainsString('proc_open', $run['warnings'][0]);
        self::assertSame(20, $run['profile']['collection.file']['count']);
    }

    /** @return array{code: int, message: string, processed: int, observed: list<int>, warnings: list<string>, profile: array<string, array{count: int}>} */
    private function withoutProcOpen(bool $explicit): array
    {
        $script = <<<'PHP'
require $argv[1];
use Qualimetrix\Analysis\Run\Collection\SequentialProcessor;
use Qualimetrix\Analysis\Run\Collection\SourceReader;
use Qualimetrix\Infrastructure\Parallel\Bootstrap\WorkerBootstrap;
use Qualimetrix\Infrastructure\Parallel\Bootstrap\WorkerSettings;
$profiler = new \Qualimetrix\Infrastructure\Profiler\ProfileSession();
$profiler->enable();
$logger = new class extends \Psr\Log\AbstractLogger {
    public array $warnings = [];
    public function log($level, string|\Stringable $message, array $context = []): void {
        if ($level === 'warning') $this->warnings[] = (string) $message;
    }
};
$factory = new \Qualimetrix\Infrastructure\Parallel\FileProcessingTaskFactory(new \Qualimetrix\Analysis\Evidence\Cohesion\Runtime\LcomCollectionConfigurationStore(),new \Qualimetrix\Analysis\Finding\RuleConfiguration\OptionForms\RuleOptionDocumentForms(),\Qualimetrix\Analysis\Evidence\DependencyModel\Extraction\DependencyVisitor::class,[\Qualimetrix\Analysis\Evidence\Size\LocCollector::class]);
$strategy = new \Qualimetrix\Infrastructure\Parallel\Strategy\AmphpParallelStrategy($factory,new \Qualimetrix\Infrastructure\Parallel\Strategy\SequentialStrategy($profiler),$profiler,new \Qualimetrix\Infrastructure\Console\Terminal\Diagnostics\ErrorStream(),$logger);
$strategy->setWorkerRequest(new \Qualimetrix\Infrastructure\Parallel\WorkerRequest(2,$argv[3] === '1' ? '--workers=2' : null));
$root = \Qualimetrix\Core\Path\AbsolutePath::fromString($argv[2])->canonicalize();
$strategy->setProjectRoot($root);
$strategy->setMinFilesForParallel(1);
$files = $slots = $observed = [];
$correlation = random_bytes(16);
foreach (range(0, 19) as $index) {
    $name = $root->value() . "/$index.php";
    file_put_contents($name, '<?php');
    $files[] = $file = new SplFileInfo("./$index.php");
    $slots[$file->getPathname()] = SourceReader::capture($correlation, $index, $file, $root);
}
$processor = WorkerBootstrap::getFileProcessor(new WorkerSettings(
    $root, $factory->composition(), new \Qualimetrix\Analysis\Finding\RuleConfiguration\OptionForms\RuleOptionDocumentForms(),
));
$sequential = new SequentialProcessor($processor, $root, [], $slots);
$processed = 0;
try {
    $results = $strategy->execute($files, static function(SplFileInfo $file) use (&$processed, $sequential) {
        ++$processed;
        return $sequential($file);
    }, $sequential->resolver());
    foreach ($results as $result) {
        if ($result->isSuccessful() && $result->observation?->proof !== null) {
            $observed[] = $result->observation->slot->ordinal;
        }
    }
    $code = 0;$message = '';
} catch (\Qualimetrix\Infrastructure\Parallel\WorkerStartFailure $failure) {
    $code = 3;$message = $failure->getMessage();
}
echo json_encode(['code'=>$code,'message'=>$message,'processed'=>$processed,'observed'=>$observed,'warnings'=>$logger->warnings,'profile'=>$profiler->summary()->spans],JSON_THROW_ON_ERROR);
PHP;
        $process = new \Symfony\Component\Process\Process([\PHP_BINARY, '-d', 'disable_functions=proc_open', '-r', $script, \dirname(__DIR__, 5) . '/vendor/autoload.php', $this->tempDir, $explicit ? '1' : '0']);
        $process->mustRun();
        return json_decode($process->getOutput(), true, flags: \JSON_THROW_ON_ERROR);
    }

    #[Test]
    public function itProcessesFilesInOrderDuringSequentialExecution(): void
    {
        $files = $this->createTestFiles(10);

        $processedOrder = [];
        $processor = function (SplFileInfo $file) use (&$processedOrder): FileProcessingResult {
            $processedOrder[] = $file->getFilename();
            return self::resultFor($file);
        };

        $this->strategy->execute($files, $processor);

        // Verify files were processed in the same order
        self::assertCount(10, $processedOrder);
        foreach ($files as $index => $file) {
            self::assertSame($file->getFilename(), $processedOrder[$index]);
        }
    }

    #[Test]
    public function itHandlesZeroMinFilesForParallelGracefully(): void
    {
        // Setting to 0 should be clamped to 1
        $this->strategy->setMinFilesForParallel(-10);

        // Create 1 file - should still fall back to sequential
        // due to missing configuration (projectRoot, collectors)
        $files = $this->createTestFiles(1);
        $processor = fn(SplFileInfo $file): FileProcessingResult => self::resultFor($file);

        $results = $this->strategy->execute($files, $processor);

        self::assertCount(1, $results);
    }

    private static function resultFor(SplFileInfo $file): FileProcessingResult
    {
        return FileProcessingResult::failure(RelativePath::fromString($file->getFilename()), $file->getPathname());
    }

    /**
     * Creates test files in temp directory.
     *
     * @return list<SplFileInfo>
     */
    private function createTestFiles(int $count): array
    {
        $files = [];

        for ($i = 0; $i < $count; $i++) {
            $filePath = $this->tempDir . "/test_file_{$i}.php";
            file_put_contents($filePath, "<?php\n// Test file {$i}\n");
            $files[] = new SplFileInfo($filePath);
        }

        return $files;
    }

    /**
     * @param list<class-string<\Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricCollectorInterface>> $collectorClasses
     * @param list<class-string<\Qualimetrix\Analysis\Evidence\Measurement\Contract\DerivedCollectorInterface>> $derivedCollectorClasses
     */
    private function createStrategy(
        array $collectorClasses = [LocCollector::class],
        LoggerInterface $logger = new NullLogger(),
        array $derivedCollectorClasses = [],
    ): AmphpParallelStrategy {
        return new AmphpParallelStrategy(
            new FileProcessingTaskFactory(
                new LcomCollectionConfigurationStore(),
                new RuleOptionDocumentForms(),
                DependencyVisitor::class,
                $collectorClasses,
                $derivedCollectorClasses,
            ),
            new \Qualimetrix\Infrastructure\Parallel\Strategy\SequentialStrategy(new \Qualimetrix\Infrastructure\Profiler\ProfileSession()),
            new \Qualimetrix\Infrastructure\Profiler\ProfileSession(),
            new ErrorStream(),
            $logger,
        );
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($items as $item) {
            if ($item->isDir()) {
                rmdir($item->getPathname());
            } else {
                unlink($item->getPathname());
            }
        }

        rmdir($dir);
    }
}
