<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Snapshot\Integration;

use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ExternalClassSpellingInterface;
use Qualimetrix\Analysis\Policy\Architecture\ArchitecturePolicy;
use Qualimetrix\Analysis\Policy\Architecture\Contract\LayerPolicyPreparationInterface;
use Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\Records\AssignmentStream;
use Qualimetrix\Analysis\Run\Contract\Collection\CollectionMode;
use Qualimetrix\Analysis\Run\Contract\Collection\CollectionOrchestratorInterface;
use Qualimetrix\Analysis\Run\Contract\Collection\FileProcessingResult;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceOutcome;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceRequest;
use Qualimetrix\Analysis\Run\Contract\Collection\Strategy\ExecutionStrategyInterface;
use Qualimetrix\Analysis\Run\Contract\Collection\Strategy\StrategySelectorInterface;
use Qualimetrix\Analysis\Run\Contract\Pipeline\MetricRequirement;
use Qualimetrix\Analysis\Run\Preparation\RunPreparation;
use Qualimetrix\Analysis\Snapshot\Capture\ClosedInstall;
use Qualimetrix\Analysis\Snapshot\Capture\ObservationAssembler;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\AnalysisObservation;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\CaptureRefusal;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallLimits;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\Recording;
use Qualimetrix\Analysis\Snapshot\Format\ObservationReader;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Infrastructure\Cache\Snapshot\ProjectFiles;
use Qualimetrix\Infrastructure\Composer\Declaration\DeclaredSupertypeReader;
use Qualimetrix\Infrastructure\Composer\Declaration\InstalledExternalClassSpelling;
use Qualimetrix\Infrastructure\Composer\Observation\InstallObservation;
use Qualimetrix\Infrastructure\Console\Snapshot\CaptureInvocation;
use Qualimetrix\Infrastructure\Console\Snapshot\SnapshotAnalysis;
use Qualimetrix\Infrastructure\Parallel\Strategy\AmphpParallelStrategy;
use Qualimetrix\Infrastructure\Parallel\WorkerPool;
use Qualimetrix\Infrastructure\Parallel\WorkerStartFailure;
use Qualimetrix\Tests\Infrastructure\Console\Support\PreparedAnalysis;
use Qualimetrix\Tests\TestSupport\Logging\Support\RecordingLogger;
use RuntimeException;
use SplFileInfo;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Filesystem\Filesystem;
use WeakReference;

#[CoversClass(ObservationAssembler::class)]
#[CoversClass(ClosedInstall::class)]
#[CoversClass(CaptureInvocation::class)]
final class ObservationTest extends TestCase
{
    private string $root;
    private CaptureInvocation $invocation;
    private PreparedAnalysis $fixture;
    /** @var list<list<SourceOutcome>> */
    private array $deliveries = [];

    /** @param list<SourceOutcome> $outcomes */
    private function recordOutcomes(array $outcomes): void
    {
        $this->deliveries[] = $outcomes;
    }

    protected function setUp(): void
    {
        $this->root = realpath(sys_get_temp_dir()) . '/qmx-observation-' . bin2hex(random_bytes(8));
        mkdir($this->root . '/src', 0o700, true);
        mkdir($this->root . '/lib');
        file_put_contents($this->root . '/composer.json', '{"autoload":{"psr-4":{"Lib\\\\":"lib/"}}}');
        file_put_contents($this->root . '/lib/Base.php', '<?php namespace Lib; class Base extends Ancestor {}');
        file_put_contents($this->root . '/lib/Ancestor.php', '<?php namespace Lib; class Ancestor {}');
        file_put_contents($this->root . '/src/A.php', "<?php\nclass A extends Lib\\Base { public Missing \$missing; }\nclass B {}");
    }

    protected function tearDown(): void
    {
        if (isset($this->invocation)) {
            $this->invocation->close();
        }
        if (isset($this->fixture)) {
            $this->fixture->close();
        }
        (new Filesystem())->remove([$this->root, $this->root . '-cache']);
    }

    #[Test]
    #[TestWith([MetricRequirement::Required])]
    #[TestWith([MetricRequirement::Optional])]
    public function itDetachesOneMeasuredRunBeforeReporting(MetricRequirement $requirement): void
    {
        $this->prepare();
        $run = $this->fixture->prepared()->runConfiguration;
        $pair = $this->invocation->analyze($run, $requirement);
        self::assertIsArray($pair);
        [$analysis, $observation] = $pair;
        self::assertInstanceOf(AnalysisObservation::class, $observation);
        self::assertTrue($observation->hasReuseProof());
        self::assertSame($analysis->measured->projectScope, $observation->scope->measurement);
        self::assertSame([2, 3], array_values($observation->roster->declarationLines));
        self::assertSame('external', $observation->graph->statusByFold['lib\base']);
        self::assertSame('unresolved', $observation->graph->statusByFold['missing']);
        self::assertSame('declared', $observation->graph->statusByFold['a']);
        self::assertArrayHasKey('Lib\Ancestor', $observation->install->answers);
        self::assertArrayHasKey('Missing', $observation->install->answers);
        $repository = WeakReference::create($analysis->measured->repository);
        $policy = $this->fixture->container()->get(LayerPolicyPreparationInterface::class);
        self::assertInstanceOf(ArchitecturePolicy::class, $policy);
        self::assertNull($policy->getPreparedConfiguration());
        unset($analysis, $pair);
        gc_collect_cycles();
        self::assertNull($repository->get());
        $assignments = $observation->assignments;
        $rows = iterator_to_array($assignments->assignments(), false);
        $why = $assignments->explain('A', 'default', 0);
        self::assertNotEmpty($rows);
        self::assertNotEmpty($why);
        (new Filesystem())->remove($this->root);
        self::assertSame($rows, iterator_to_array($assignments->assignments(), false));
        self::assertSame($why, $assignments->explain('A', 'default', 0));
        self::assertCount(2, $observation->graph->graph()->getAllDependencies());
        $this->expectException(LogicException::class);
        $this->invocation->analyze($run, $requirement);
    }

    #[Test]
    public function itPublishesOneMeasuredGraphAndRestoresItWithoutTheCheckoutInputs(): void
    {
        $this->prepare();
        $run = $this->fixture->prepared()->runConfiguration;
        $cache = AbsolutePath::fromString($this->root . '-cache');
        $build = hash('sha256', 'test-build');
        $recording = new Recording(new ProjectFiles($run->projectRoot, $cache), $build, new AssignmentStream());
        try {
            $pair = $this->invocation->analyze($run, MetricRequirement::Required, $recording->sources(...));
            self::assertIsArray($pair);
            $live = $pair[1];
            self::assertInstanceOf(AnalysisObservation::class, $live);
            $id = $recording->publish($live, 'before', static function (): void {});
        } finally {
            $recording->discard();
        }
        $this->fixture->close();
        (new Filesystem())->remove([$this->root . '/src', $this->root . '/lib', $this->root . '/composer.json']);
        $reader = new ObservationReader(new InstallLimits(100_000, 10_000_000, 1_000_000), $build, new AssignmentStream());
        $saved = $reader->fixed(new ProjectFiles($run->projectRoot, $cache), $id);
        self::assertSame('before', $saved->publication->pin);
        self::assertEquals($live->roster->evidence['outcomes'], $saved->roster['outcomes']);
        self::assertSame($live->roster->declarationLines, $saved->roster['declarationLines']);
        self::assertEquals($live->install, $saved->install);
        self::assertEquals($live->graph->input, $saved->graph->input);
        self::assertSame($live->graph->statusByFold, $saved->graph->statusByFold);
        self::assertTrue($live->assignments->equivalentTo($saved->assignments));
        self::assertSame($live->assignments->explain('A', 'default', 0), $saved->assignments->explain('A', 'default', 0));
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function itDeliversTheFinalRosterOnceBeforeRules(bool $empty): void
    {
        if ($empty) {
            unlink($this->root . '/src/A.php');
        }
        $logger = new RecordingLogger();
        $this->prepare(preparationLogger: $logger);
        $pair = $this->invocation->analyze(
            $this->fixture->prepared()->runConfiguration,
            MetricRequirement::Required,
            function (array $outcomes) use ($logger): void {
                $logger->debug('Received outcomes');
                $this->recordOutcomes($outcomes);
            },
        );
        self::assertIsArray($pair);
        self::assertInstanceOf(AnalysisObservation::class, $pair[1]);
        self::assertSame([$pair[1]->roster->evidence['outcomes']], $this->deliveries);
        self::assertCount($empty ? 0 : 1, $this->deliveries[0]);
        $events = ['Received outcomes', 'Starting analysis phase'];
        self::assertSame($events, array_values(array_intersect(array_column($logger->records, 'message'), $events)));
    }

    #[Test]
    public function itReleasesPreparationAndPropagatesConsumerExceptions(): void
    {
        $this->prepare();
        $failure = new RuntimeException('stop capture');
        try {
            $this->invocation->analyze(
                $this->fixture->prepared()->runConfiguration,
                MetricRequirement::Required,
                static fn(array $outcomes) => throw $failure,
            );
            self::fail('Expected consumer failure.');
        } catch (RuntimeException $caught) {
            self::assertSame($failure, $caught);
        }
        $policy = $this->fixture->container()->get(LayerPolicyPreparationInterface::class);
        self::assertInstanceOf(ArchitecturePolicy::class, $policy);
        self::assertNull($policy->getPreparedConfiguration());
    }

    #[Test]
    #[TestWith(['issuer'])]
    #[TestWith(['graph'])]
    #[TestWith(['policy'])]
    #[TestWith(['builder'])]
    public function itRefusesASeparateReaderEvenWithoutLookups(string $foreign): void
    {
        file_put_contents($this->root . '/src/A.php', '<?php function f() {}');
        $this->prepare($foreign);
        $pair = $this->invocation->analyze($this->fixture->prepared()->runConfiguration, MetricRequirement::Required, $this->recordOutcomes(...));
        if ($foreign === 'builder') {
            self::assertSame([], $this->deliveries);
            self::assertSame(CaptureRefusal::Binding, $pair);

            return;
        }
        self::assertIsArray($pair);
        self::assertSame(CaptureRefusal::Binding, $pair[1]);
    }

    #[Test]
    public function itReleasesTheAcceptedGenerationWhenLatePublicationThrows(): void
    {
        $failure = new RuntimeException('late log failure');
        $logger = self::createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with('Analysis complete', self::isArray())->willThrowException($failure);
        $this->prepare(logger: $logger);
        try {
            $this->invocation->analyze($this->fixture->prepared()->runConfiguration, MetricRequirement::Required);
            self::fail('Expected publication failure.');
        } catch (RuntimeException $caught) {
            self::assertSame($failure, $caught);
        }
        $policy = $this->fixture->container()->get(LayerPolicyPreparationInterface::class);
        self::assertInstanceOf(ArchitecturePolicy::class, $policy);
        self::assertNull($policy->getPreparedConfiguration());
    }

    #[Test]
    public function itDistinguishesPreflightExhaustionFromAnUnrelatedGraphBuilder(): void
    {
        file_put_contents($this->root . '/composer.json', str_repeat(' ', 1_000_000), \FILE_APPEND);
        $this->prepare(bytes: 1_000_000);
        $outcome = $this->invocation->analyze($this->fixture->prepared()->runConfiguration, MetricRequirement::Required);
        self::assertSame(CaptureRefusal::InstallationLimit, $outcome);
    }

    #[Test]
    public function itDeclinesTheDocumentFirstWhenBothPreflightAllowancesAreExhausted(): void
    {
        $this->prepare(entries: 1);
        $outcome = $this->invocation->analyze($this->fixture->prepared()->runConfiguration, MetricRequirement::Required);
        self::assertSame(CaptureRefusal::Observation, $outcome);
    }

    #[Test]
    public function itKeepsTheFinalAnalysisWhenTheRosterDoesNotFit(): void
    {
        $classes = array_map(static fn(int $i): string => "class Example$i {}", range(1, 150));
        file_put_contents($this->root . '/src/A.php', '<?php ' . implode("\n", $classes));
        $this->prepare(entries: 200);
        $pair = $this->invocation->analyze($this->fixture->prepared()->runConfiguration, MetricRequirement::Required);
        self::assertIsArray($pair);
        self::assertSame(CaptureRefusal::Observation, $pair[1]);
        self::assertTrue($pair[0]->measured->isComplete());
        $policy = $this->fixture->container()->get(LayerPolicyPreparationInterface::class);
        self::assertInstanceOf(ArchitecturePolicy::class, $policy);
        self::assertNull($policy->getPreparedConfiguration());
    }

    #[Test]
    public function itCapturesOnlySurvivorsAfterTraitRetryWithoutClaimingReuse(): void
    {
        file_put_contents($this->root . '/src/Broken.php', '<?php trait T {} enum Broken { use T { x as y; } public function f(Absent $p) {} }');
        $this->prepare();
        $pair = $this->invocation->analyze($this->fixture->prepared()->runConfiguration, MetricRequirement::Required, $this->recordOutcomes(...));
        self::assertIsArray($pair);
        self::assertInstanceOf(AnalysisObservation::class, $pair[1]);
        self::assertSame([$pair[1]->roster->evidence['outcomes']], $this->deliveries);
        self::assertFalse($pair[1]->hasReuseProof());
        self::assertSame(['src/Broken.php'], $pair[1]->roster->evidence['removedPaths']);
        self::assertArrayNotHasKey('broken', $pair[1]->graph->statusByFold);
        self::assertArrayNotHasKey('Absent', $pair[1]->install->answers);
        self::assertCount(2, $pair[1]->roster->declarationLines);
    }

    #[Test]
    public function itRetainsProvedParseFailuresAlongsideSuccessfulDeclarations(): void
    {
        file_put_contents($this->root . '/src/Invalid.php', '<?php class Invalid {');
        $this->prepare();
        $pair = $this->invocation->analyze($this->fixture->prepared()->runConfiguration, MetricRequirement::Required);
        self::assertIsArray($pair);
        self::assertFalse($pair[0]->measured->isComplete());
        self::assertInstanceOf(AnalysisObservation::class, $pair[1]);
        self::assertTrue($pair[1]->hasReuseProof());
        self::assertCount(2, $pair[1]->roster->evidence['outcomes']);
        self::assertCount(2, $pair[1]->roster->declarationLines);
    }

    #[Test]
    public function itCapturesTheWorkerRosterWithCacheEnabled(): void
    {
        if (WorkerPool::unavailableCapability() !== null) {
            self::markTestSkipped('Parallel worker transport is unavailable.');
        }
        for ($i = 1; $i <= 100; ++$i) {
            file_put_contents($this->root . "/src/C$i.php", "<?php class C$i {}");
        }
        $workers = new RecordingLogger();
        $this->prepare(workers: $workers);
        $pair = $this->invocation->analyze($this->fixture->prepared()->runConfiguration, MetricRequirement::Optional);
        self::assertIsArray($pair);
        self::assertInstanceOf(AnalysisObservation::class, $pair[1]);
        self::assertCount(101, $pair[1]->roster->evidence['outcomes']);
        self::assertCount(102, $pair[1]->roster->declarationLines);
        $this->assertWorkerRun($workers, 101, []);
        self::assertTrue($pair[0]->measured->isComplete());
        self::assertCount(101, $pair[0]->measured->coverage->analyzedFiles);
        self::assertTrue($pair[1]->hasReuseProof());
    }

    #[Test]
    #[TestWith(['0'])]
    #[TestWith(['1'])]
    public function itDetachesWorkerAndFallbackResultsTogether(string $ignore): void
    {
        if (WorkerPool::unavailableCapability() !== null) {
            self::markTestSkipped('Parallel worker transport is unavailable.');
        }
        file_put_contents($this->root . '/src/Caller.php', '<?php class Caller extends A {}');
        $workers = new RecordingLogger();
        $this->prepareInterruptedBatch($workers);
        $previous = ini_set('zend.exception_ignore_args', $ignore);
        self::assertNotFalse($previous);
        try {
            $pair = $this->invocation->analyze($this->fixture->prepared()->runConfiguration, MetricRequirement::Optional, $this->recordOutcomes(...));
        } finally {
            ini_set('zend.exception_ignore_args', $previous);
        }
        $this->assertWorkerRun($workers, 2, ['Parallel worker replacement failed; processing 1 remaining files sequentially: interrupted submission']);
        self::assertIsArray($pair);
        [$analysis, $observation] = $pair;
        self::assertInstanceOf(AnalysisObservation::class, $observation);
        self::assertSame([$observation->roster->evidence['outcomes']], $this->deliveries);
        self::assertTrue($analysis->measured->isComplete());
        $paths = [RelativePath::fromString('src/A.php'), RelativePath::fromString('src/Caller.php')];
        self::assertEquals($paths, $analysis->measured->coverage->analyzedFiles);
        $repository = WeakReference::create($analysis->measured->repository);
        unset($analysis, $pair);
        gc_collect_cycles();
        self::assertNull($repository->get());
        (new Filesystem())->remove($this->root);
        self::assertTrue($observation->hasReuseProof());
        self::assertEquals($paths, $observation->roster->coverage['analyzedFiles']);
        self::assertSame([], $observation->roster->coverage['failures']);
        self::assertCount(2, $observation->roster->evidence['outcomes']);
        foreach ($observation->roster->evidence['outcomes'] as $index => $outcome) {
            self::assertSame($index, $outcome->slot->ordinal);
            self::assertEquals($paths[$index], $outcome->slot->publishedPath);
            self::assertNotNull($outcome->proof);
        }
        self::assertCount(3, $observation->roster->declarationLines);
        self::assertSame('declared', $observation->graph->statusByFold['caller']);
        self::assertSame('external', $observation->graph->statusByFold['lib\base']);
        self::assertArrayHasKey('Lib\Ancestor', $observation->install->answers);
        self::assertNotEmpty($observation->assignments->explain('Caller', 'default', 0));
    }

    private function prepareInterruptedBatch(RecordingLogger $workers): void
    {
        $selector = self::createStub(StrategySelectorInterface::class);
        $this->prepare(workers: $workers, selector: $selector);
        $actual = $this->fixture->container()->get(StrategySelectorInterface::class);
        self::assertInstanceOf(StrategySelectorInterface::class, $actual);
        $selector->method('select')->willReturnCallback(static function (AbsolutePath $root, CollectionMode $mode) use ($actual): ExecutionStrategyInterface {
            $parallel = $actual->select($root, $mode);
            self::assertInstanceOf(AmphpParallelStrategy::class, $parallel);
            $parallel->setMinFilesForParallel(2);
            $strategy = self::createStub(ExecutionStrategyInterface::class);
            $strategy->method('execute')->willReturnCallback(static function (array $files, callable $processor, callable $resolve) use ($parallel): array {
                self::assertIsList($files);
                self::assertContainsOnlyInstancesOf(SplFileInfo::class, $files);
                $local = [];
                $record = static function (SplFileInfo $file) use ($processor, &$local): FileProcessingResult {
                    $local[] = $file->getFilename();

                    return $processor($file);
                };
                // Interrupt submission after the first real worker task, before resolving the second slot.
                $results = $parallel->execute($files, $record, static function (string $name, RelativePath $path) use ($resolve): ?SourceRequest {
                    if ($path->value() === 'src/Caller.php') {
                        throw new WorkerStartFailure('interrupted submission');
                    }

                    return $resolve($name, $path);
                });
                self::assertSame(['Caller.php'], $local);

                return $results;
            });

            return $strategy;
        });
    }

    /** @param list<string> $warnings */
    private function assertWorkerRun(RecordingLogger $workers, int $files, array $warnings): void
    {
        $connected = false;
        $starts = [];
        $actualWarnings = [];
        foreach ($workers->records as $record) {
            if ($record['level'] === 'warning') {
                $actualWarnings[] = $record['message'];
            }
            if ($record['message'] === 'Worker process connected') {
                $pid = $record['context']['pid'];
                self::assertIsInt($pid);
                self::assertGreaterThan(0, $pid);
                self::assertNotSame(getmypid(), $pid);
                $connected = true;
            }
            if ($record['message'] === 'AmphpParallelStrategy: starting parallel processing') {
                self::assertTrue($connected);
                $starts[] = $record['context']['files_count'];
            }
        }
        self::assertSame([$files], $starts);
        self::assertSame($warnings, $actualWarnings);
    }

    private function prepare(?string $foreign = null, ?LoggerInterface $logger = null, int $entries = 100_000, ?RecordingLogger $workers = null, ?StrategySelectorInterface $selector = null, int $bytes = 10_000_000, ?LoggerInterface $preparationLogger = null): void
    {
        $this->fixture = PreparedAnalysis::start(
            AbsolutePath::fromString($this->root),
            [AbsolutePath::fromString($this->root . '/src')],
            [
                'only_rules' => ['architecture.layer-violation'],
                'architecture' => ['layers' => [
                    ['name' => 'api', 'extends' => ['Lib\Ancestor']],
                    ['name' => 'rest', 'patterns' => ['**']],
                ]],
            ],
            static function (ContainerBuilder $container) use ($foreign, $logger, $workers, $selector, $preparationLogger): void {
                $container->getDefinition(SnapshotAnalysis::class)->setPublic(true);
                if ($preparationLogger !== null) {
                    $container->getDefinition(RunPreparation::class)->setArgument(10, $preparationLogger);
                }
                if ($selector !== null) {
                    $container->getAlias(StrategySelectorInterface::class)->setPublic(true);
                    $container->findDefinition(CollectionOrchestratorInterface::class)->setArgument(1, $selector);
                }
                if ($workers !== null) {
                    $container->getDefinition(AmphpParallelStrategy::class)->setArgument('$logger', $workers);
                }
                if ($logger !== null) {
                    $container->getDefinition('qmx.run.analysis_pipeline')->setArgument(5, $logger);
                }
                if ($foreign === null) {
                    return;
                }
                $container->register('other.reader', DeclaredSupertypeReader::class)->setAutowired(true);
                $reader = new Reference('other.reader');
                match ($foreign) {
                    default => self::fail('Unexpected binding'),
                    'issuer' => $container->getDefinition(InstallObservation::class)->setArgument('$reader', $reader),
                    'graph' => $container->findDefinition(ExternalClassSpellingInterface::class)->setArgument('$declarations', $reader),
                    'policy' => $container->findDefinition(LayerPolicyPreparationInterface::class)->setArgument('$install', $reader),
                    'builder' => $container->getDefinition('dependency_model.graph_builder')->setArgument(
                        '$externalClassSpelling',
                        $container->register('other.spelling', InstalledExternalClassSpelling::class)->setArgument('$declarations', $reader),
                    ),
                };
            },
            function (ContainerBuilder $container, ArrayInput $input) use ($entries, $bytes): void {
                $capture = $container->get(SnapshotAnalysis::class);
                self::assertInstanceOf(SnapshotAnalysis::class, $capture);
                $invocation = $capture->open($input, new InstallLimits($entries, $bytes, 1_000_000));
                self::assertNotNull($invocation);
                $this->invocation = $invocation;
            },
            $workers === null ? [] : ['--workers' => '2', '--no-cache' => false, '--cache-dir' => $this->root . '-cache'],
        );
    }
}
