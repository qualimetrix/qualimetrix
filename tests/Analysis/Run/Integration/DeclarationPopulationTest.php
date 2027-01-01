<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Run\Integration;

use Closure;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\CircularDependency\Contract\CircularDependencyPreparationInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ObservedGraphBuilderInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MeasurementAggregationInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricRepositoryInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\NamespaceTree;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Location;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitectureChannels;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Movement\MovementSelection;
use Qualimetrix\Analysis\Run\Contract\Collection\CollectionMode;
use Qualimetrix\Analysis\Run\Contract\Collection\CollectionOrchestratorInterface;
use Qualimetrix\Analysis\Run\Contract\Collection\FileProcessorInterface;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceVersionInterface;
use Qualimetrix\Analysis\Run\Contract\Movement\BaseSourceInterface;
use Qualimetrix\Analysis\Run\Contract\Movement\ComparisonInstallInterface;
use Qualimetrix\Analysis\Run\Contract\Movement\MovementRequest;
use Qualimetrix\Analysis\Run\Contract\Movement\SourceChange;
use Qualimetrix\Analysis\Run\Contract\Movement\SourceSide;
use Qualimetrix\Analysis\Run\Contract\Progress\ProgressReporterInterface;
use Qualimetrix\Analysis\Run\Measurement\RunMeasurement;
use Qualimetrix\Analysis\Run\Preparation\RunPreparation;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\MetricSubject;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Infrastructure\Git\Comparison\BlobVersion;
use Qualimetrix\Infrastructure\Parallel\Contract\ParallelConfiguration;
use Qualimetrix\Infrastructure\Parallel\Contract\ParallelConfigurationStoreInterface;
use Qualimetrix\Infrastructure\Parallel\Strategy\AmphpParallelStrategy;
use Qualimetrix\Infrastructure\Parallel\WorkerPool;
use Qualimetrix\Reporting\FindingProjection\FindingNamespaces;
use Qualimetrix\Tests\Infrastructure\Console\Support\PreparedAnalysis;
use Qualimetrix\Tests\TestSupport\Logging\Support\RecordingLogger;
use SplFileInfo;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use WeakReference;

#[CoversClass(RunPreparation::class)]
final class DeclarationPopulationTest extends TestCase
{
    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function itPreservesMovementReplayAcrossGeneratedTransitions(bool $include): void
    {
        $directory = sys_get_temp_dir() . '/qmx-replay-' . bin2hex(random_bytes(8));
        mkdir($directory);
        try {
            $plain = '<?php class A extends CurrentBase {}';
            $generated = "<?php\n// @generated\nclass G {}";
            $previous = ['A.php' => $generated, 'G.php' => '<?php class A extends PreviousBase {}'];
            $version = static fn(string $bytes): BlobVersion => new BlobVersion(hash('sha256', 'blob ' . \strlen($bytes) . "\0" . $bytes));
            $versions = $changes = [];
            foreach (['A.php' => $plain, 'G.php' => $generated] as $name => $bytes) {
                file_put_contents($directory . '/' . $name, $bytes);
                $path = RelativePath::fromString($name);
                $versions[$name] = $version($bytes);
                $changes[] = new SourceChange(new SourceSide($path, $version($previous[$name]), true), new SourceSide($path, $versions[$name], true), false);
            }
            $root = AbsolutePath::fromString($directory)->canonicalize();
            $base = $this->createMock(ObservedGraphBuilderInterface::class);
            $base->expects(self::never())->method('buildObserved');
            $fixture = PreparedAnalysis::start($root, [$root], [
                'include_generated' => $include,
                'only_rules' => ['architecture.layer-violation'],
                'architecture' => ['layers' => [['name' => 'all', 'patterns' => ['**']]]],
            ], static function (ContainerBuilder $container) use ($base): void {
                $container->getDefinition('movement.previous_graph_builder')->setPublic(true);
                $container->getDefinition('movement.previous_graph')->setArgument(0, $base);
            });
            $previousBuilder = $fixture->container()->get('movement.previous_graph_builder');
            self::assertInstanceOf(ObservedGraphBuilderInterface::class, $previousBuilder);
            $base->expects(self::exactly(2))->method('build')->willReturnCallback($previousBuilder->build(...));
            $preparation = $fixture->container()->get(RunPreparation::class);
            self::assertInstanceOf(RunPreparation::class, $preparation);
            $source = $this->createMock(BaseSourceInterface::class);
            $source->expects(self::exactly(2))->method('read')->willReturnCallback(static function (array $requested, Closure $accept) use ($previous): void {
                foreach (array_keys($requested) as $name) {
                    $accept($name, $previous[$name]);
                }
            });
            $request = new MovementRequest(MovementSelection::Both, $source, $changes);
            $run = $fixture->prepared()->runConfiguration->withSourceVersions($versions);
            [$ordinary] = $preparation->prepare($run, movement: $request);
            [$observed] = $preparation->prepare($run, movement: $request, shouldObserveSources: true);
            self::assertSame([], $observed->sourceEvidence['movement']?->status->reasons);
            self::assertEquals($ordinary->sourceEvidence, $observed->sourceEvidence);
            self::assertEquals($ordinary->coverage, $observed->coverage);
            self::assertEquals($ordinary->ruleExecution->published, $observed->ruleExecution->published);
            $selection = $observed->observations?->selection;
            self::assertNotNull($selection);
            self::assertNull($selection->problem);
            self::assertSame($include ? [0, 1] : [0], array_values(array_filter($selection->candidates, 'is_int')));
            $input = $observed->observations?->graphInput;
            self::assertNotNull($input);
            self::assertCount($include ? 2 : 1, $input->declarations);
            self::assertSame('A.php', $input->declarations[0]->declaration->file->value());
            self::assertSame('A', $input->declarations[0]->logical->symbolPath->toString());
            self::assertCount(1, $input->dependencies);
            self::assertSame('CurrentBase', $input->dependencies[0]->targetLogical()->toString());
            self::assertSame([['CurrentBase', null]], $input->lookups);
        } finally {
            if (isset($fixture)) {
                $fixture->close();
            }
            unlink($directory . '/A.php');
            unlink($directory . '/G.php');
            rmdir($directory);
        }
    }

    #[Test]
    public function itClosesTheInstallAfterMaskFailureAndSkipsTheMaskForAnEmptyDelta(): void
    {
        $directory = sys_get_temp_dir() . '/qmx-install-' . bin2hex(random_bytes(8));
        mkdir($directory);
        try {
            file_put_contents($directory . '/Live.php', '<?php class Live {}');
            file_put_contents($directory . '/Generated.php', "<?php\n// @generated\nclass Generated {}");
            $root = AbsolutePath::fromString($directory)->canonicalize();
            $install = $this->createMock(ComparisonInstallInterface::class);
            $install->expects(self::exactly(3))->method('begin');
            $install->expects(self::exactly(3))->method('end');
            $install->expects(self::once())->method('mask')->willReturnCallback(
                static function (AbsolutePath $project, array $paths): never {
                    self::assertEqualsCanonicalizing(
                        ['Live.php', 'Generated.php', 'Deleted.php'],
                        array_map(static fn(RelativePath $path): string => $path->value(), $paths),
                    );
                    throw new LogicException('Mask interrupted.');
                },
            );
            $fixture = PreparedAnalysis::start($root, [$root], [
                'only_rules' => ['architecture.layer-violation'],
                'architecture' => ['layers' => [['name' => 'all', 'patterns' => ['**']]]],
            ], static function (ContainerBuilder $container) use ($install): void {
                $container->getDefinition('movement.comparison')->setArgument(0, $install);
            });
            $preparation = $fixture->container()->get(RunPreparation::class);
            self::assertInstanceOf(RunPreparation::class, $preparation);
            $configuration = $fixture->prepared()->runConfiguration;
            $source = self::createStub(BaseSourceInterface::class);
            $deleted = new SourceSide(RelativePath::fromString('Deleted.php'), null, true);
            $request = new MovementRequest(MovementSelection::Both, $source, [new SourceChange($deleted, null, false)]);
            try {
                $preparation->prepare($configuration, movement: $request);
                self::fail('Mask failure was lost.');
            } catch (LogicException $exception) {
                self::assertSame('Mask interrupted.', $exception->getMessage());
            }
            [$ordinary] = $preparation->prepare($configuration);
            self::assertNull($ordinary->sourceEvidence['movement']);
            foreach ([null, []] as $changes) {
                $next = new MovementRequest(MovementSelection::Both, $source, $changes);
                [$run] = $preparation->prepare($configuration, movement: $next);
                self::assertSame($changes === null ? ['git-observation' => 1] : [], $run->sourceEvidence['movement']?->status->reasons);
            }
        } finally {
            if (isset($fixture)) {
                $fixture->close();
            }
            unlink($directory . '/Generated.php');
            unlink($directory . '/Live.php');
            rmdir($directory);
        }
    }

    #[Test]
    public function itReleasesTheRejectedMeasurementBeforeCollectingSurvivors(): void
    {
        // Only traces with arguments expose retention through the caught exception.
        foreach (['0', '1'] as $ignoreArgs) {
            $previous = ini_set('zend.exception_ignore_args', $ignoreArgs);
            self::assertNotFalse($previous);
            try {
                $this->assertRejectedMeasurementReleased();
            } finally {
                ini_set('zend.exception_ignore_args', $previous);
            }
        }
    }

    private function assertRejectedMeasurementReleased(): void
    {
        $directory = sys_get_temp_dir() . '/qmx-retry-' . bin2hex(random_bytes(8));
        mkdir($directory);
        file_put_contents($directory . '/Broken.php', '<?php trait T {} enum Broken { use T { x as y; } }');
        $valid = '<?php class Valid { public Other $value; }';
        $version = new BlobVersion(hash('sha256', 'blob ' . \strlen($valid) . "\0" . $valid));
        try {
            $root = AbsolutePath::fromString($directory);
            foreach ([CollectionMode::Full, CollectionMode::Declarations] as $mode) {
                file_put_contents($directory . '/Valid.php', $valid);
                // A PHPUnit invocation history would itself retain the two arguments.
                $probe = new class implements MeasurementAggregationInterface {
                    public MeasurementAggregationInterface $real;

                    /** @var list<WeakReference<object>> */
                    public array $observed = [];

                    public function aggregate(MetricRepositoryInterface $repository, DependencyGraphInterface $dependencies): NamespaceTree
                    {
                        $this->watch($repository, $dependencies);

                        return $this->real->aggregate($repository, $dependencies);
                    }

                    public function completeDeclarations(MetricRepositoryInterface $repository, DependencyGraphInterface $dependencies): NamespaceTree
                    {
                        $this->watch($repository, $dependencies);

                        return $this->real->completeDeclarations($repository, $dependencies);
                    }

                    private function watch(MetricRepositoryInterface $repository, DependencyGraphInterface $graph): void
                    {
                        $edges = $graph->getAllDependencies();
                        $this->observed = [
                            WeakReference::create($repository),
                            WeakReference::create($graph),
                            WeakReference::create($edges[0]),
                            WeakReference::create($edges[array_key_last($edges)]),
                        ];
                    }
                };
                $attempts = [];
                $progress = self::createStub(ProgressReporterInterface::class);
                $progress->method('start')->willReturnCallback(static function (int $total) use (&$attempts, $probe, $directory): void {
                    $attempts[] = [$total, array_map(static fn(WeakReference $ref): bool => $ref->get() !== null, $probe->observed)];
                    if ($total === 1) {
                        file_put_contents($directory . '/Valid.php', "\n", \FILE_APPEND);
                    }
                    if (\count($attempts) === 4) {
                        throw new LogicException('Retry interrupted before graph preparation.');
                    }
                });
                $fixture = PreparedAnalysis::start($root, [$root], [
                    'only_rules' => ['architecture.layer-violation'],
                    'architecture' => ['layers' => [['name' => 'all', 'patterns' => ['**']]]],
                ], static function (ContainerBuilder $container) use ($probe, $progress): void {
                    $container->getAlias(MeasurementAggregationInterface::class)->setPublic(true);
                    $container->getDefinition(RunMeasurement::class)->setArgument(1, $probe);
                    $container->findDefinition(CollectionOrchestratorInterface::class)->setArgument(3, $progress);
                });
                try {
                    $real = $fixture->container()->get(MeasurementAggregationInterface::class);
                    self::assertInstanceOf(MeasurementAggregationInterface::class, $real);
                    $probe->real = $real;
                    $preparation = $fixture->container()->get(RunPreparation::class);
                    self::assertInstanceOf(RunPreparation::class, $preparation);
                    $configuration = $fixture->prepared()->runConfiguration->withSourceVersions(['Valid.php' => $version]);
                    $request = new MovementRequest(MovementSelection::Both, self::createStub(BaseSourceInterface::class), []);
                    [$run] = $preparation->prepare($configuration, $mode, $request, shouldObserveSources: true);
                    self::assertNotNull($run->observations);
                    $evidence = $run->observations->collection;
                    self::assertNotNull($evidence);
                    self::assertFalse($evidence->hasCompleteProof());
                    self::assertSame(['Broken.php'], $evidence->removedPaths);
                    self::assertSame(hash_file('sha256', $directory . '/Broken.php'), $evidence->outcomes[0]->proof?->sha256);
                    self::assertNull($evidence->outcomes[1]->proof);
                    self::assertNotSame($evidence->outcomes[0]->slot->correlation, $evidence->outcomes[1]->slot->correlation);
                    self::assertSame(['Broken: Unknown trait alias method x'], array_column($run->coverage->failures, 'message'));
                    self::assertSame([2, []], $attempts[0]);
                    self::assertSame([1, [false, false, false]], [$attempts[1][0], \array_slice($attempts[1][1], 0, 3)]);
                    self::assertSame([], $run->sourceEvidence['versions']);
                    self::assertSame(['incomplete-head' => 1], $run->sourceEvidence['movement']?->status->reasons);
                    unset($run);
                    try {
                        $preparation->prepare($configuration, $mode, $request, shouldObserveSources: true);
                        self::fail('The second retry should have been interrupted.');
                    } catch (LogicException $exception) {
                        self::assertSame('Retry interrupted before graph preparation.', $exception->getMessage());
                    }
                    self::assertSame($attempts[1], $attempts[3]);
                    [$ordinary] = $preparation->prepare($configuration, $mode);
                    self::assertNull($ordinary->observations);
                    self::assertNull($ordinary->sourceEvidence['movement']);
                    // The shared visitor may still hold the last file. Observation must add no retention.
                    self::assertSame($attempts[5], $attempts[1]);
                } finally {
                    $fixture->close();
                }
            }
        } finally {
            unlink($directory . '/Broken.php');
            unlink($directory . '/Valid.php');
            rmdir($directory);
        }
    }

    #[Test]
    public function itDoesNotRetainMethodBodyFactsInArchitectureClassBags(): void
    {
        $directory = sys_get_temp_dir() . '/qmx-body-facts-' . bin2hex(random_bytes(8));
        mkdir($directory);
        $root = AbsolutePath::fromString($directory);
        $file = new SplFileInfo($directory . '/Service.php');
        $source = <<<'PHP'
            <?php
            namespace App;
            class Service {
                private int $value = 0;
                private function update(): void {}
                /** @qmx-threshold complexity.ccn warning=5 error=9 */
                public function process(): void {
                    // @qmx-ignore-next-line architecture.layer-violation -- fixture
                    new \Other\Example();
                    %s
                }
            }
            PHP;
        file_put_contents($file->getPathname(), \sprintf($source, ''));
        try {
            $fixture = PreparedAnalysis::start($root, [$root], ['only_rules' => ['architecture.*']], static function (ContainerBuilder $container): void {
                $container->getAlias(FileProcessorInterface::class)->setPublic(true);
            });
            $processor = $fixture->container()->get(FileProcessorInterface::class);
            self::assertInstanceOf(FileProcessorInterface::class, $processor);
            $processor->setProjectRoot($root);
            $full = $processor->process($file);
            $processor->setProjectRoot($root, CollectionMode::Declarations);
            $compact = $processor->process($file);
            self::assertCount(1, $compact->classMetrics());
            self::assertCount(1, $compact->thresholdOverrides());
            self::assertCount(1, $compact->suppressions());
            self::assertEquals($full->thresholdOverrides(), $compact->thresholdOverrides());
            self::assertEquals($full->suppressions(), $compact->suppressions());
            file_put_contents($file->getPathname(), \sprintf($source, '++$this->value; $this->update();'));
            $changed = $processor->process($file);
            self::assertEquals($compact->classMetrics(), $changed->classMetrics());
            self::assertSame([], $changed->callableMetrics());
            $processor->setProjectRoot($root);
            self::assertNotEquals($full->classMetrics(), $processor->process($file)->classMetrics());
        } finally {
            if (isset($fixture)) {
                $fixture->close();
            }
            unlink($file->getPathname());
            rmdir($directory);
        }
    }

    #[Test]
    public function itPreservesCollectionModeAndInlineEvidenceAcrossWorkerRetries(): void
    {
        if (WorkerPool::unavailableCapability() !== null) {
            self::markTestSkipped('Parallel worker transport is unavailable.');
        }

        $directory = sys_get_temp_dir() . '/qmx-worker-mode-' . bin2hex(random_bytes(8));
        mkdir($directory);
        try {
            // Keep the retry at the production parallel threshold after dropping Broken.php.
            for ($i = 0; $i < 93; ++$i) {
                file_put_contents($directory . "/{$i}.php", '<?php');
            }
            $expectedSites = [['Domain\Client', 'Infra\Documented', 5]];
            $versioned = ['Client.php'];
            foreach (['One', 'Two', 'Three', 'Four'] as $name) {
                $versioned[] = $name . '.php';
                $expectedSites[] = ['Domain\\' . $name, 'Infra\\' . $name, 4];
                file_put_contents($directory . "/$name.php", <<<PHP
                    <?php
                    namespace Domain;
                    use Infra\\$name as Item;
                    /** @return Item */
                    class $name {}
                    PHP);
            }
            sort($expectedSites);
            file_put_contents($directory . '/Mixed.php', '<?php namespace Z { enum E {} } namespace A { class C {} } namespace B { trait T {} }');
            file_put_contents($directory . '/Broken.php', '<?php trait T {} enum Broken { use T { x as y; } }');
            file_put_contents($directory . '/Target.php', '<?php namespace Infra; class Target {}');
            file_put_contents($directory . '/Client.php', <<<'PHP'
                <?php
                namespace Domain;
                use Infra\Documented as Item;
                class Client {
                    /** @var list<Item> */
                    private array $items;
                    /** @qmx-threshold complexity.ccn warning=5 error=9 */
                    public function run(): void {
                        // @qmx-ignore-next-line architecture.layer-violation -- fixture
                        new \Infra\Target();
                        new \Infra\Target();
                    }
                }
                PHP);
            $path = realpath($directory);
            self::assertNotFalse($path);
            $root = AbsolutePath::fromString($path);
            $logger = new RecordingLogger();
            $fixture = PreparedAnalysis::start($root, [$root], [
                'only_rules' => ['architecture.layer-violation'],
                'architecture' => ['layers' => [
                    ['name' => 'domain', 'patterns' => ['Domain\**']],
                    ['name' => 'infra', 'patterns' => ['Infra\**']],
                ], 'allow' => ['domain' => [], 'infra' => []]],
            ], static function (ContainerBuilder $container) use ($logger): void {
                $container->getAlias(ParallelConfigurationStoreInterface::class)->setPublic(true);
                $container->getDefinition(AmphpParallelStrategy::class)->setArgument('$logger', $logger);
            });
            $parallel = $fixture->container()->get(ParallelConfigurationStoreInterface::class);
            self::assertInstanceOf(ParallelConfigurationStoreInterface::class, $parallel);
            $parallel->replace(new ParallelConfiguration(2));
            $preparation = $fixture->container()->get(RunPreparation::class);
            self::assertInstanceOf(RunPreparation::class, $preparation);

            $versions = [];
            foreach ([...$versioned, 'Broken.php'] as $name) {
                $bytes = file_get_contents($directory . '/' . $name);
                self::assertNotFalse($bytes);
                $versions[$name] = new BlobVersion(hash('sha256', 'blob ' . \strlen($bytes) . "\0" . $bytes));
            }
            $expected = [];
            foreach ($versioned as $name) {
                $expected[$name] = $versions[$name]->key();
            }
            ksort($expected);
            $versions['Target.php'] = $versions['Client.php'];
            // Serializing the whole coordinator map would send this closure to a worker.
            $unused = self::createStub(SourceVersionInterface::class);
            $unused->method('key')->willReturnCallback(static fn(): never => throw new LogicException('Unselected file'));
            $versions['Absent.php'] = $unused;
            $reference = null;
            $referenceInput = null;
            foreach ([CollectionMode::Full, CollectionMode::Declarations, CollectionMode::Full] as $index => $mode) {
                $logger->records = [];
                $configuration = $fixture->prepared()->runConfiguration->withSourceVersions($index === 2 ? [] : $versions);
                $request = $index === 1 ? null : new MovementRequest(MovementSelection::Both, self::createStub(BaseSourceInterface::class), []);
                [$run] = $preparation->prepare($configuration, $mode, $request, shouldObserveSources: $index !== 0);
                if ($index !== 0) {
                    self::assertNotNull($run->observations);
                    self::assertNotNull($run->observations->collection);
                    self::assertSame(['Broken.php'], $run->observations->collection->removedPaths);
                    self::assertCount(101, $run->observations->collection->outcomes);
                    $input = $run->observations->graphInput;
                    self::assertNotNull($input);
                    self::assertNotEmpty($input->dependencies);
                    self::assertNotEmpty($input->lookups);
                    $referenceInput ??= $input;
                    self::assertEquals($referenceInput, $input);
                }
                self::assertSame($index === 1 ? null : ['incomplete-head' => 1], $run->sourceEvidence['movement']?->status->reasons);
                $observed = $run->sourceEvidence['versions'];
                ksort($observed);
                self::assertSame($index === 2 ? [] : $expected, $observed);
                self::assertParallelRetry($logger);
                $graph = $run->context->dependencyGraph;
                self::assertNotNull($graph);
                $sites = [];
                foreach ($graph->getAllDependencies() as $edge) {
                    if ($edge->type->value === 'docblock') {
                        $sites[] = [$edge->sourceLogical()->toString(), $edge->targetLogical()->toString(), $edge->location->line()];
                    }
                }
                sort($sites);
                self::assertSame($expectedSites, $sites);
                self::assertSame($mode, $run->measurements->mode);
                self::assertMixedFileNamespaces(FileNamespaceIndex::fromRepository($run->context->metrics));
                self::assertCount($mode === CollectionMode::Full ? 1 : 0, iterator_to_array($run->context->metrics->allCallables()));
                self::assertCount(100, $run->coverage->analyzedFiles);
                self::assertSame(['Broken: Unknown trait alias method x'], array_column($run->coverage->failures, 'message'));
                self::assertContains(ArchitectureChannels::PRODUCER_RULE_NAME, array_column($run->ruleExecution->produced, 'ruleName'));
                self::assertCount(1, $run->suppressions);
                self::assertCount(1, $run->thresholdOverrides);
                $reference ??= $run;
                self::assertEquals($reference->coverage, $run->coverage);
                self::assertEquals($reference->suppressions, $run->suppressions);
                self::assertEquals($reference->thresholdOverrides, $run->thresholdOverrides);
                self::assertEquals($reference->ruleExecution->produced, $run->ruleExecution->produced);
                self::assertEquals($reference->ruleExecution->published, $run->ruleExecution->published);
            }
            for ($i = 93; $i < 493; ++$i) {
                file_put_contents($directory . "/{$i}.php", '<?php');
            }
            $logger->records = [];
            [$large] = $preparation->prepare($fixture->prepared()->runConfiguration, CollectionMode::Declarations, shouldObserveSources: true);
            self::assertParallelRetry($logger, 500);
            self::assertNotNull($large->observations);
            self::assertNotNull($large->observations->collection);
            self::assertCount(501, $large->observations->collection->outcomes);
            self::assertEquals($referenceInput, $large->observations->graphInput);
            self::assertSame('incomplete-collection', $large->observations->selection?->problem);
            self::assertSame(['Broken.php'], $large->observations->collection->removedPaths);
            self::assertFalse($large->observations->collection->hasCompleteProof());
            foreach ($large->observations->collection->outcomes as $row) {
                self::assertSame(hash_file('sha256', $row->slot->lexicalPath->value()), $row->proof?->sha256);
            }
            unlink($directory . '/Broken.php');
            [$verified] = $preparation->prepare($fixture->prepared()->runConfiguration, CollectionMode::Declarations, shouldObserveSources: true);
            self::assertSame(range(0, 499), $verified->observations?->selection?->candidates);
            self::assertEquals($referenceInput, $verified->observations->graphInput);
        } finally {
            if (isset($fixture)) {
                $fixture->close();
            }
            $files = glob($directory . '/*.php');
            self::assertNotFalse($files);
            foreach ($files as $file) {
                unlink($file);
            }
            rmdir($directory);
        }
    }

    private static function assertMixedFileNamespaces(FileNamespaceIndex $index): void
    {
        $file = RelativePath::fromString('Mixed.php');
        $path = SymbolPath::forFile($file);
        $finding = new Finding(new Location($file, 1), MetricSubject::aggregate($path), $path, 'test', 'test', 'test', Severity::Warning);
        self::assertEqualsCanonicalizing(['A', 'B', 'Z'], $index->namespacesOf($file));
        self::assertSame(['Z', 'A', 'B'], $index->lexicalNamespacesOf($file));
        self::assertSame(['A', 'B', 'Z'], FindingNamespaces::of($finding, $index));
    }

    private static function assertParallelRetry(RecordingLogger $logger, int $survivors = 100): void
    {
        $starts = [];
        $connections = 0;
        $connected = false;
        foreach ($logger->records as $record) {
            self::assertNotSame('warning', $record['level'], $record['message']);
            if ($record['message'] === 'Worker process connected') {
                ++$connections;
                self::assertGreaterThan(0, $record['context']['pid']);
                $connected = true;
            }
            if ($record['message'] === 'AmphpParallelStrategy: starting parallel processing') {
                self::assertTrue($connected, 'The bootstrap probe must connect a worker before each attempt.');
                $connected = false;
                $starts[] = [$record['context']['files_count'], $record['context']['workers']];
            }
        }
        self::assertSame([[$survivors + 1, 2], [$survivors, 2]], $starts);
        // Five imported aliases on the successful attempt must share a process even
        // if all four connections across both attempts were available to it.
        self::assertLessThanOrEqual(4, $connections);
    }

    /** @return iterable<string, array{string}> */
    public static function populations(): iterable
    {
        yield 'layer policies' => ['Policy/Architecture/Fixtures'];
        yield 'cycles' => ['Evidence/CircularDependency/Fixtures'];
    }

    /** @return iterable<string, array{string}> */
    public static function selections(): iterable
    {
        foreach ([...ArchitectureChannels::GRAPH_ONLY_PRODUCERS, ...CircularDependencyPreparationInterface::GRAPH_ONLY_PRODUCERS, 'architecture.*'] as $name) {
            yield $name => [$name];
        }
    }

    #[Test]
    #[DataProvider('selections')]
    public function itPreservesArchitectureEvidenceWithoutMeasuringBodies(string $selection): void
    {
        $root = AbsolutePath::fromString(\dirname(__DIR__, 2));
        $paths = [];
        foreach (self::populations() as [$directory]) {
            $paths[] = AbsolutePath::fromString($root->value() . '/' . $directory);
        }
        $fixture = PreparedAnalysis::start($root, $paths, [
            'include_generated' => true,
            'only_rules' => [$selection],
            'rules' => [
                'architecture.unassigned-class' => ['mode' => 'warn'],
                ArchitectureChannels::NEW_DECLARATION => ['report_new' => true],
                ArchitectureChannels::UNREACHED_DECLARATION => ['enabled' => $selection === ArchitectureChannels::UNREACHED_DECLARATION],
            ],
            'architecture' => ['coverage' => 'error', 'entry_points' => [['suffix' => 'Rate']],
                'forbid_reach' => [['name' => 'bridge', 'from' => 'group-billing', 'to' => 'group-orders', 'via' => 'unassigned']],
                'layers' => [
                    // This fixture has no closed Composer universe. Match Domain and Infra
                    // by segment width so a missing case variant cannot change either owner.
                    ['name' => 'domain', 'patterns' => [$selection === ArchitectureChannels::DIRECTION_USE ? '*\*\??????\*' : 'Fixtures\AncestryBorderSample\Domain\**']],
                    ['name' => 'infra', 'patterns' => [$selection === ArchitectureChannels::DIRECTION_USE ? '*\*\?????\*' : 'Fixtures\AncestryBorderSample\Infra\**'], 'exposes' => []],
                    [
                        'name' => 'library',
                        'patterns' => ['Fixtures\AncestryBorderSample\Library\**'],
                        'exposes' => ['Fixtures\AncestryBorderSample\Library\Mid'],
                        'encapsulation' => 'signature',
                    ],
                    ['name' => 'missing', 'patterns' => ['Missing\**']],
                    ['name' => 'group-orders', 'patterns' => ['App\Orders\**']],
                    ['name' => 'group-billing', 'patterns' => ['App\Billing\**']],
                ], 'allow' => [
                    'domain' => \in_array($selection, [ArchitectureChannels::INTERNAL_ACCESS, ArchitectureChannels::DIRECTION_USE], true) ? ['infra'] : [],
                    'infra' => [],
                    'missing' => [],
                    'group-*' => ['group-*'],
                ], ...($selection === ArchitectureChannels::DIRECTION_USE ? [
                    'required_roots' => ['Policy/Architecture/Fixtures' => ['domain', 'infra', 'library', 'missing', 'group-orders', 'group-billing']],
                    'require_use' => [
                        'directions' => [['from' => 'domain', 'to' => 'infra', 'roots' => ['Policy/Architecture/Fixtures']]],
                        'reserves' => [['category' => 'directions', 'from' => 'domain', 'to' => 'infra', 'reason' => 'Extension point']],
                    ],
                ] : [])],
        ]);
        try {
            $preparation = $fixture->container()->get(RunPreparation::class);
            self::assertInstanceOf(RunPreparation::class, $preparation);
            $configuration = $fixture->prepared()->runConfiguration;
            [$full] = $preparation->prepare($configuration);
            [$reduced] = $preparation->prepare($configuration, CollectionMode::Declarations);
            [$again] = $preparation->prepare($configuration);
            $witness = match ($selection) {
                ArchitectureChannels::LAYER_DECLARATION_PRODUCER_NAME => ArchitectureChannels::COVERAGE_DIAGNOSTIC_NAME,
                'architecture.*' => ArchitectureChannels::PRODUCER_RULE_NAME,
                default => $selection,
            };
            if (\in_array($selection, [ArchitectureChannels::MEMBERSHIP_CHANGE, ArchitectureChannels::NEW_DECLARATION], true)) {
                // Both producers require a Git comparison, even when explicitly selected.
                self::assertSame([ArchitectureChannels::COVERAGE_DIAGNOSTIC_NAME], array_values(array_unique(array_column($full->ruleExecution->produced, 'ruleName'))));
                self::assertNull($full->sourceEvidence['movement']);
            } else {
                self::assertContains($witness, array_column($full->ruleExecution->produced, 'ruleName'));
            }
            self::assertTrue($full->coverage->isComplete());
            self::assertEquals($full->ruleExecution->produced, $again->ruleExecution->produced);
            self::assertNotEmpty(iterator_to_array($again->context->metrics->allCallables()));
            self::assertEquals($full->coverage, $reduced->coverage);
            self::assertEquals($full->context->metrics->mixedSpellings(), $reduced->context->metrics->mixedSpellings());
            self::assertEquals($full->ruleExecution->produced, $reduced->ruleExecution->produced);
            self::assertEquals($full->ruleExecution->published, $reduced->ruleExecution->published);
            self::assertEquals($full->suppressions, $reduced->suppressions);
            self::assertEquals($full->thresholdOverrides, $reduced->thresholdOverrides);
            self::assertEqualsCanonicalizing($full->measurements->namespaceTree->getAllNamespaces(), $reduced->measurements->namespaceTree->getAllNamespaces());
            $before = FileNamespaceIndex::fromRepository($full->context->metrics);
            $after = FileNamespaceIndex::fromRepository($reduced->context->metrics);
            foreach ($full->coverage->analyzedFiles as $file) {
                self::assertEqualsCanonicalizing($before->namespacesOf($file), $after->namespacesOf($file), $file->value());
                self::assertSame($before->lexicalNamespacesOf($file), $after->lexicalNamespacesOf($file), $file->value());
            }
            self::assertSame([], iterator_to_array($reduced->context->metrics->allCallables()));
        } finally {
            $fixture->close();
        }
    }

    #[Test]
    #[DataProvider('populations')]
    public function itObservesTheFullMetricPopulationInGraphDeclarations(string $directory): void
    {
        $root = AbsolutePath::fromString(\dirname(__DIR__, 2) . '/' . $directory);
        $fixture = PreparedAnalysis::start($root, [$root], [
            'include_generated' => true,
            'architecture' => ['layers' => [['name' => 'all', 'patterns' => ['**']]]],
        ]);
        try {
            $preparation = $fixture->container()->get(RunPreparation::class);
            self::assertInstanceOf(RunPreparation::class, $preparation);
            [$run] = $preparation->prepare($fixture->prepared()->runConfiguration);
            self::assertTrue($run->coverage->isComplete());
            $context = $run->context;
            self::assertNotNull($context->dependencyGraph);
            $logical = $exact = [];
            foreach ($context->dependencyGraph->getClassLikeDeclarations() as $fact) {
                $logical[$fact->logical->symbolPath->toCanonical()] = true;
                $exact[] = $fact->declaration->toCanonical();
            }
            self::assertNotEmpty($logical);

            $classes = $declarations = [];
            foreach ($context->metrics->allLogicalClasses() as $info) {
                $classes[] = $info->symbolPath->toCanonical();
            }
            foreach ($context->metrics->allClassDeclarations() as $info) {
                $declarations[] = $info->subject?->declarationPath()?->toCanonical();
            }
            // Callable owners can enter the metric index before an earlier empty class.
            self::assertEqualsCanonicalizing($classes, array_keys($logical));
            self::assertEqualsCanonicalizing($declarations, $exact);
        } finally {
            $fixture->close();
        }
    }
}
