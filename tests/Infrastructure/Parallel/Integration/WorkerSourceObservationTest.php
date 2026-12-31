<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Parallel\Integration;

use FilesystemIterator;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Qualimetrix\Analysis\Evidence\Cohesion\LcomCollector;
use Qualimetrix\Analysis\Evidence\Cohesion\Runtime\LcomCollectionConfigurationStore;
use Qualimetrix\Analysis\Evidence\Coupling\Rfc\RfcCollector;
use Qualimetrix\Analysis\Evidence\DependencyModel\Extraction\DependencyVisitor;
use Qualimetrix\Analysis\Evidence\Size\LocCollector;
use Qualimetrix\Analysis\Finding\RuleConfiguration\OptionForms\RuleOptionDocumentForms;
use Qualimetrix\Analysis\Run\Collection\CollectionObservation;
use Qualimetrix\Analysis\Run\Collection\SequentialProcessor;
use Qualimetrix\Analysis\Run\Collection\SourceReader;
use Qualimetrix\Analysis\Run\Contract\Collection\CollectionMode;
use Qualimetrix\Analysis\Run\Contract\Collection\FileProcessingFailureKind;
use Qualimetrix\Analysis\Run\Contract\Collection\FileProcessingResult;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceSlot;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceVersionInterface;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Cache\Contract\CacheOpener;
use Qualimetrix\Infrastructure\Console\Terminal\Diagnostics\ErrorStream;
use Qualimetrix\Infrastructure\Git\Comparison\BlobVersion;
use Qualimetrix\Infrastructure\Parallel\Bootstrap\WorkerBootstrap;
use Qualimetrix\Infrastructure\Parallel\Bootstrap\WorkerSettings;
use Qualimetrix\Infrastructure\Parallel\Contract\ParallelConfiguration;
use Qualimetrix\Infrastructure\Parallel\FileProcessingTaskFactory;
use Qualimetrix\Infrastructure\Parallel\Runtime\ParallelConfigurationStore;
use Qualimetrix\Infrastructure\Parallel\Strategy\AmphpParallelStrategy;
use Qualimetrix\Infrastructure\Parallel\Strategy\SequentialStrategy;
use Qualimetrix\Infrastructure\Parallel\Strategy\StrategySelector;
use Qualimetrix\Infrastructure\Parallel\Strategy\WorkerCountDetector;
use Qualimetrix\Infrastructure\Parallel\WorkerContextFactory;
use Qualimetrix\Infrastructure\Parallel\WorkerNotes;
use Qualimetrix\Infrastructure\Parallel\WorkerPool;
use Qualimetrix\Infrastructure\Parallel\WorkerRequest;
use Qualimetrix\Infrastructure\Parallel\WorkerStartFailure;
use Qualimetrix\Infrastructure\Profiler\ProfileSession;
use ReflectionMethod;
use SplFileInfo;

#[CoversClass(AmphpParallelStrategy::class)]
final class WorkerSourceObservationTest extends TestCase
{
    private const string SOURCE = "<?php\r\n// source fixture\r\n";

    private AbsolutePath $root;
    private FileProcessingTaskFactory $factory;
    private AmphpParallelStrategy $parallel;
    private StrategySelector $selector;
    private ParallelConfigurationStore $configuration;

    protected function setUp(): void
    {
        if (WorkerPool::unavailableCapability() !== null) {
            self::markTestSkipped('Parallel worker transport is unavailable.');
        }
        $directory = sys_get_temp_dir() . '/qmx-worker-observation-' . bin2hex(random_bytes(8));
        mkdir($directory);
        $this->root = AbsolutePath::fromString($directory)->canonicalize();
        $this->factory = new FileProcessingTaskFactory(
            new LcomCollectionConfigurationStore(),
            new RuleOptionDocumentForms(),
            DependencyVisitor::class,
            [LocCollector::class],
            compositionSources: [LcomCollector::class, RfcCollector::class],
        );
        $profiler = new ProfileSession();
        $sequential = new SequentialStrategy($profiler);
        $this->parallel = new AmphpParallelStrategy($this->factory, $sequential, $profiler, new ErrorStream(), new NullLogger());
        $this->configuration = new ParallelConfigurationStore();
        $cache = self::createStub(CacheOpener::class);
        $cache->method('open')->willReturn(null);
        $this->selector = new StrategySelector(
            $this->parallel,
            $sequential,
            $this->configuration,
            $cache,
            new WorkerCountDetector(__DIR__, 'Windows', ['NUMBER_OF_PROCESSORS' => '2']),
            new NullLogger(),
        );
    }

    protected function tearDown(): void
    {
        WorkerBootstrap::reset();
        if (isset($this->root)) {
            foreach (new FilesystemIterator($this->root->value()) as $path => $file) {
                unlink($path);
            }
            rmdir($this->root->value());
        }
    }

    #[Test]
    public function itKeepsLexicalSlotsSeparateFromPublishedVersionsAcrossWorkerInvocations(): void
    {
        $files = $this->files(100);
        $files[0] = new SplFileInfo('./0.php');
        file_put_contents($files[1]->getPathname(), '<?php function');
        unlink($files[2]->getPathname());
        $version = new BlobVersion(sha1('blob ' . \strlen(self::SOURCE) . "\0" . self::SOURCE));
        $versions = ['0.php' => $version, '3.php' => new WorkerProcessVersion(true), '4.php' => new WorkerProcessVersion()];
        $refuseFallback = static fn(): never => throw new LogicException('Expected worker execution');
        foreach ([[null, CollectionMode::Full], [2, CollectionMode::Declarations], [2, CollectionMode::Full]] as $index => [$count, $mode]) {
            $this->configuration->replace(new ParallelConfiguration($count));
            $strategy = $this->selector->select($this->root, $mode);
            $slots = $index === 2 ? [] : $this->slots($files);
            $sequential = $this->sequential($slots, $versions, $mode);
            $results = $strategy->execute($files, $refuseFallback, $sequential->resolver());
            self::assertCount(100, $results);
            $pid = $results[4]->matchedVersion?->key;
            self::assertNotNull($pid);
            self::assertNotSame((string) getmypid(), $pid);
            self::assertSame($version->key(), $results[0]->matchedVersion?->key);
            self::assertSame(FileProcessingFailureKind::Parse, $results[1]->failureKind());
            self::assertSame(FileProcessingFailureKind::UnreadableFile, $results[2]->failureKind());
            self::assertSame(FileProcessingFailureKind::Processing, $results[3]->failureKind());
            self::assertSame('Version check failed in worker', $results[3]->error());
            foreach ($results as $i => $result) {
                self::assertEquals($slots[$files[$i]->getPathname()] ?? null, $result->observation?->slot);
                self::assertSame($slots !== [] && $i !== 2 && $i !== 3, $result->observation?->proof !== null);
                if ($i === 0 || $i > 3) {
                    $result->assertMode($mode);
                }
            }
        }
        $clean = $this->parallel->execute($files, $refuseFallback);
        self::assertTrue($clean[3]->isSuccessful());
        foreach ($clean as $result) {
            self::assertNull($result->matchedVersion);
            self::assertNull($result->observation);
        }
    }

    #[Test]
    public function itWithholdsProofWhenTheLexicalTargetChangesBeforeDispatch(): void
    {
        $files = $this->files(2);
        $alias = $this->root->value() . '/alias.php';
        symlink($files[0]->getPathname(), $alias);
        $inputs = [new SplFileInfo($alias), $files[1]];
        $slots = $this->slots($inputs);
        unlink($alias);
        symlink($files[1]->getPathname(), $alias);

        $this->configuration->replace(new ParallelConfiguration(2));
        $this->parallel->setMinFilesForParallel(1);
        $results = $this->selector->select($this->root)->execute($inputs, static fn(): never => throw new LogicException(), $this->sequential($slots)->resolver());
        self::assertTrue($results[0]->isSuccessful());
        self::assertSame('alias.php', $results[0]->filePath->value());
        self::assertEquals($slots[$alias], $results[0]->observation?->slot);
        self::assertNull($results[0]->observation?->proof);
        self::assertNotNull($results[1]->observation?->proof);
    }

    #[Test]
    public function itPreservesTheCallbackBelowThresholdAndForSequentialSelections(): void
    {
        $files = $this->files(100);
        foreach ([[2, CollectionMode::Full, 99], [0, CollectionMode::Full, 100], [null, CollectionMode::Declarations, 100]] as [$workers, $mode, $length]) {
            $this->configuration->replace(new ParallelConfiguration($workers));
            $strategy = $this->selector->select($this->root, $mode);
            $inputs = \array_slice($files, 0, $length);
            $slots = $this->slots($inputs);
            $sequential = $this->sequential($slots, mode: $mode);
            $results = $strategy->execute($inputs, static function (SplFileInfo $file) use ($sequential): FileProcessingResult {
                self::assertSame(1, \func_num_args());
                return $sequential($file);
            }, $sequential->resolver());
            self::assertSame(array_values($slots), array_column(array_column($results, 'observation'), 'slot'));
            self::assertSame([], $strategy->execute([], static fn(): never => throw new LogicException(), $sequential->resolver()));
        }
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function itRecoversOnlyHolesAndTheUnsubmittedTailOfAnObservedBatch(bool $sparse): void
    {
        $files = $this->files(501);
        $requested = [];
        foreach ([17, 498, 500] as $index) {
            $requested[$files[$index]->getPathname()] = true;
        }
        $capture = new CollectionObservation(!$sparse, $requested);
        $slots = $capture->begin($files, $this->root);
        self::assertNotNull($slots);
        $sequential = $this->sequential($slots);
        $notes = new WorkerNotes(new ErrorStream());
        $logger = new NullLogger();
        $request = new WorkerRequest(2);
        $pool = WorkerPool::open(2, $logger, new WorkerContextFactory($request, $notes, $logger), $notes);
        try {
            $pool->probe($this->factory->probe($this->root, null), $request);
            [$executions, $failure] = (new ReflectionMethod($this->parallel, 'submitBatch'))->invoke(
                $this->parallel,
                $pool,
                $this->root,
                \array_slice($files, 0, 500),
                $sequential->resolver(),
            );
            self::assertNull($failure);
            // Discard two real replies to inject replacement failures without racing worker startup.
            foreach ([1, 498] as $i) {
                self::assertTrue($executions[$i]['await']()->isSuccessful());
                $executions[$i]['await'] = static fn(): never => throw new WorkerStartFailure('replacement failed');
            }
            [$collected, $failure] = (new ReflectionMethod($this->parallel, 'collectBatch'))->invoke($this->parallel, $pool, $executions, null);
            self::assertInstanceOf(WorkerStartFailure::class, $failure);
        } finally {
            $pool->abort();
        }

        $retried = [];
        $fallback = static function (SplFileInfo $file) use ($sequential, &$retried): FileProcessingResult {
            $result = $sequential($file);
            $retried[] = $file->getFilename();
            return $result;
        };
        $results = (new ReflectionMethod($this->parallel, 'finishSequentially'))->invoke($this->parallel, $files, $collected, $fallback, $failure);
        self::assertSame(['1.php', '498.php', '500.php'], $retried);
        $capture->finish($results);
        self::assertSame(array_keys($requested), array_keys($capture->requestedOutcomes));
        foreach ([17, 498, 500] as $index) {
            $reply = $capture->requestedOutcomes[$files[$index]->getPathname()];
            self::assertSame($index, $reply->slot->ordinal);
            self::assertSame(hash('sha256', self::SOURCE), $reply->proof?->sha256);
        }
        if ($sparse) {
            self::assertNull($capture->outcomes);
            self::assertNull($results[1]->observation);
            return;
        }
        self::assertEquals(array_values($slots), array_column(array_column($results, 'observation'), 'slot'));
        foreach ($results as $result) {
            self::assertNotNull($result->observation?->proof);
        }
    }

    /** @return list<SplFileInfo> */
    private function files(int $count): array
    {
        $files = [];
        for ($i = 0; $i < $count; ++$i) {
            $path = $this->root->value() . "/$i.php";
            file_put_contents($path, self::SOURCE);
            $files[] = new SplFileInfo($path);
        }

        return $files;
    }

    /**
     * @param list<SplFileInfo> $files
     *
     * @return array<string, SourceSlot>
     */
    private function slots(array $files): array
    {
        $slots = [];
        $correlation = random_bytes(16);
        foreach ($files as $index => $file) {
            $slots[$file->getPathname()] = SourceReader::capture($correlation, $index, $file, $this->root);
        }

        return $slots;
    }

    /**
     * @param array<string, SourceSlot> $slots
     * @param array<string, SourceVersionInterface> $versions
     */
    private function sequential(array $slots, array $versions = [], CollectionMode $mode = CollectionMode::Full): SequentialProcessor
    {
        $settings = new WorkerSettings($this->root, $this->factory->forMode($mode)->composition(), new RuleOptionDocumentForms());

        return new SequentialProcessor(WorkerBootstrap::getFileProcessor($settings), $this->root, $versions, $slots === [] ? null : $slots);
    }
}
