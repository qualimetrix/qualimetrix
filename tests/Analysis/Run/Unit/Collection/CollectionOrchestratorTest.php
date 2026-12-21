<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Run\Unit\Collection;

use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\CallableWithMetrics;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\DeclarationRegistrarFactory;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\DerivedCollectorInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricDefinition;
use Qualimetrix\Analysis\Evidence\Measurement\FileMeasurement\CompositeCollector;
use Qualimetrix\Analysis\Evidence\Measurement\FileMeasurement\DerivedMetricExtractor;
use Qualimetrix\Analysis\Evidence\Measurement\Repository\InMemoryMetricRepository;
use Qualimetrix\Analysis\Finding\Contract\Control\ControlScope;
use Qualimetrix\Analysis\Finding\Contract\Location;
use Qualimetrix\Analysis\Finding\Contract\Threshold\ThresholdOverride;
use Qualimetrix\Analysis\Policy\Inline\Contract\Suppression\Suppression;
use Qualimetrix\Analysis\Policy\Inline\Contract\Suppression\SuppressionType;
use Qualimetrix\Analysis\Policy\Inline\Contract\Threshold\ThresholdDiagnostic;
use Qualimetrix\Analysis\Run\Collection\CollectionOrchestrator;
use Qualimetrix\Analysis\Run\Collection\SourceReader;
use Qualimetrix\Analysis\Run\Contract\Collection\FileProcessingFailureKind;
use Qualimetrix\Analysis\Run\Contract\Collection\FileProcessingResult;
use Qualimetrix\Analysis\Run\Contract\Collection\FileProcessorInterface;
use Qualimetrix\Analysis\Run\Contract\Collection\Strategy\ExecutionStrategyInterface;
use Qualimetrix\Analysis\Run\Contract\Collection\Strategy\StrategySelectorInterface;
use Qualimetrix\Analysis\Run\Contract\Collection\SuccessfulFileProcessing;
use Qualimetrix\Analysis\Run\Contract\Progress\ProgressReporterInterface;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Profiler\Contract\ProfilerInterface;
use Qualimetrix\Core\Symbol\CallableKind;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\LogicalClassPath;
use Qualimetrix\Core\Symbol\MetricSubject;
use Qualimetrix\Core\Symbol\SymbolLevel;
use Qualimetrix\Core\Symbol\SymbolPath;
use ReflectionMethod;
use RuntimeException;
use SplFileInfo;

#[CoversClass(CollectionOrchestrator::class)]
final class CollectionOrchestratorTest extends TestCase
{
    private FileProcessorInterface&Stub $fileProcessor;
    private ExecutionStrategyInterface&Stub $strategy;
    private StrategySelectorInterface&Stub $strategySelector;
    private ProgressReporterInterface&Stub $progress;
    private LoggerInterface&Stub $logger;
    private DerivedMetricExtractor $derivedMetricExtractor;

    protected function setUp(): void
    {
        $this->fileProcessor = self::createStub(FileProcessorInterface::class);
        $this->strategy = self::createStub(ExecutionStrategyInterface::class);
        $this->strategySelector = self::createStub(StrategySelectorInterface::class);
        $this->strategySelector->method('select')->willReturn($this->strategy);
        $this->progress = self::createStub(ProgressReporterInterface::class);
        $this->logger = self::createStub(LoggerInterface::class);
        $this->derivedMetricExtractor = new DerivedMetricExtractor(new CompositeCollector([], new DeclarationRegistrarFactory()));
    }

    #[Test]
    public function itDiscardsRejectedWorkerEvidenceFromEveryFailureList(): void
    {
        $this->strategy->method('execute')->willReturnCallback(static function (array $files, callable $process, callable $resolve): array {
            $path = RelativePath::fromString(basename(__FILE__));
            $request = $resolve(__FILE__, $path);
            (new SourceReader())->read($files[0], $request->slot, $proof);
            self::assertNotNull($proof);
            $failure = FileProcessingResult::failure($path, 'parse', FileProcessingFailureKind::Parse, $request, $proof);

            return [unserialize(str_replace($proof->sha256, str_repeat('z', 64), serialize($failure)))];
        });
        $output = $this->createOrchestrator()->collect(
            [new SplFileInfo(__FILE__)],
            $this->repository(),
            AbsolutePath::fromString(__DIR__),
            shouldObserveSources: true,
        );
        self::assertNull($output->observations);
        self::assertSame(FileProcessingFailureKind::Parse, $output->failures[0]->failureKind());
        self::assertSame('parse', $output->failures[0]->error());
        self::assertNull($output->failures[0]->observation);
        self::assertNull($output->sourceOutcomes([])['failures'][0]->observation);
    }

    #[Test]
    public function itRecordsTheOriginalSlotWhenSequentialProcessingThrows(): void
    {
        $this->strategy->method('execute')->willReturnCallback(static fn(array $files, callable $process): array => array_map($process, $files));
        $this->fileProcessor->method('process')->willThrowException(new RuntimeException('private cause'));
        $result = $this->createOrchestrator()->collect(
            [new SplFileInfo(__FILE__)],
            $this->repository(),
            AbsolutePath::fromString(__DIR__),
            shouldObserveSources: true,
        );

        self::assertSame(1, $result->filesSkipped);
        self::assertNotNull($result->observations);
        self::assertSame(0, $result->observations[0]->slot->ordinal);
        self::assertSame(FileProcessingFailureKind::Processing, $result->observations[0]->failure);
        self::assertNull($result->observations[0]->proof);
        self::assertStringNotContainsString('private cause', serialize($result->observations));
    }

    #[Test]
    public function itHandlesEmptyFileList(): void
    {
        $orchestrator = $this->createOrchestrator();
        $repository = $this->repository();

        $result = $orchestrator->collect([], $repository, AbsolutePath::fromString('/tmp'));

        self::assertSame(0, $result->filesAnalyzed);
        self::assertSame(0, $result->filesSkipped);
        self::assertSame([], $result->dependencies);
    }

    #[Test]
    public function itRequiresExplicitProgressAndLoggerCollaborators(): void
    {
        $parameters = (new ReflectionMethod(CollectionOrchestrator::class, '__construct'))->getParameters();

        self::assertFalse($parameters[3]->isDefaultValueAvailable());
        self::assertFalse($parameters[4]->isDefaultValueAvailable());
    }

    #[Test]
    public function itClosesProgressAndProfilingWhenWorkerEvidenceIsRefused(): void
    {
        $this->strategy->method('execute')->willReturn([
            FileProcessingResult::success(
                filePath: RelativePath::fromString('a.php'),
                payload: new SuccessfulFileProcessing(fileBag: new MetricBag(), classLikeDeclarations: []),
            ),
        ]);
        $progress = $this->createMock(ProgressReporterInterface::class);
        $progress->expects(self::once())->method('finish');
        $profiler = $this->createMock(ProfilerInterface::class);
        $profiler->expects(self::exactly(2))->method('stop');
        $orchestrator = new CollectionOrchestrator(
            $this->fileProcessor,
            $this->strategySelector,
            $this->derivedMetricExtractor,
            $progress,
            $profiler,
            $this->logger,
        );
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Incomplete collection evidence for a.php');
        $orchestrator->collect(
            [new SplFileInfo('/tmp/a.php')],
            $this->repository(),
            AbsolutePath::fromString('/tmp'),
            \Qualimetrix\Analysis\Run\Contract\Collection\CollectionMode::Declarations,
            shouldObserveSources: true,
        );
    }

    #[Test]
    public function itCollectsMetricsFromFiles(): void
    {
        $files = [
            new SplFileInfo('/tmp/file1.php'),
            new SplFileInfo('/tmp/file2.php'),
        ];

        $processingResults = [
            FileProcessingResult::success(
                filePath: RelativePath::fromString('tmp/file1.php'),
                payload: new SuccessfulFileProcessing(
                    fileBag: MetricBag::fromArray(['size.loc' => 50]),
                    classLikeDeclarations: [],
                ),
            ),
            FileProcessingResult::success(
                filePath: RelativePath::fromString('tmp/file2.php'),
                payload: new SuccessfulFileProcessing(
                    fileBag: MetricBag::fromArray(['size.loc' => 100]),
                    classLikeDeclarations: [],
                ),
            ),
        ];

        $this->strategy->method('execute')->willReturn($processingResults);

        $progress = $this->createMock(ProgressReporterInterface::class);
        $progress->expects(self::once())->method('start')->with(2);
        $progress->expects(self::exactly(2))->method('advance');
        $progress->expects(self::once())->method('finish');

        $orchestrator = $this->createOrchestratorWith(progress: $progress);
        $repository = $this->repository();

        $result = $orchestrator->collect($files, $repository, AbsolutePath::fromString('/tmp'));

        self::assertSame(2, $result->filesAnalyzed);
        self::assertSame(0, $result->filesSkipped);

        // Check that file metrics were registered
        $fileSymbol1 = SymbolPath::forFile(RelativePath::fromString('tmp/file1.php'));
        $fileSymbol2 = SymbolPath::forFile(RelativePath::fromString('tmp/file2.php'));

        self::assertTrue($repository->has($fileSymbol1));
        self::assertTrue($repository->has($fileSymbol2));
        self::assertSame(50, $repository->get($fileSymbol1)->get('size.loc'));
        self::assertSame(100, $repository->get($fileSymbol2)->get('size.loc'));
    }

    #[Test]
    public function itHandlesProcessingFailures(): void
    {
        $files = [
            new SplFileInfo('/tmp/valid.php'),
            new SplFileInfo('/tmp/invalid.php'),
        ];

        $processingResults = [
            FileProcessingResult::success(
                filePath: RelativePath::fromString('tmp/valid.php'),
                payload: new SuccessfulFileProcessing(
                    fileBag: MetricBag::fromArray(['size.loc' => 50]),
                    classLikeDeclarations: [],
                ),
            ),
            FileProcessingResult::failure(
                filePath: RelativePath::fromString('tmp/invalid.php'),
                error: 'Syntax error',
            ),
        ];

        $this->strategy->method('execute')->willReturn($processingResults);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning');

        $orchestrator = $this->createOrchestratorWith(logger: $logger);
        $repository = $this->repository();

        $result = $orchestrator->collect($files, $repository, AbsolutePath::fromString('/tmp'));

        self::assertSame(1, $result->filesAnalyzed);
        self::assertSame(1, $result->filesSkipped);
    }

    #[Test]
    public function itRegistersMethodMetrics(): void
    {
        $files = [new SplFileInfo('/tmp/test.php')];
        $symbolPath = SymbolPath::forMethod('App', 'Service', 'calculate');
        $methodBag = MetricBag::fromArray(['complexity.ccn' => 5]);

        $processingResults = [
            FileProcessingResult::success(
                filePath: RelativePath::fromString('tmp/test.php'),
                payload: new SuccessfulFileProcessing(
                    fileBag: new MetricBag(),
                    classLikeDeclarations: [],
                    callableMetrics: [$this->callable($symbolPath, $methodBag, 15, 'tmp/test.php')],
                ),
            ),
        ];

        $this->strategy->method('execute')->willReturn($processingResults);

        $orchestrator = $this->createOrchestrator();
        $repository = $this->repository();

        $orchestrator->collect($files, $repository, AbsolutePath::fromString('/tmp'));

        self::assertTrue($repository->hasSubject($this->exact($symbolPath)));
        self::assertSame(5, $repository->getSubject($this->exact($symbolPath))->get('complexity.ccn'));
    }

    #[Test]
    public function itRegistersClassMetrics(): void
    {
        $files = [new SplFileInfo('/tmp/test.php')];
        $symbolPath = SymbolPath::forClass('App', 'Service');
        $classBag = MetricBag::fromArray(['complexity.wmc' => 25]);

        $processingResults = [
            FileProcessingResult::success(
                filePath: RelativePath::fromString('tmp/test.php'),
                payload: new SuccessfulFileProcessing(
                    fileBag: new MetricBag(),
                    classLikeDeclarations: [],
                    classMetrics: [
                        'declaration:class:App\\Service@tmp/test.php' => [
                            'subject' => \Qualimetrix\Core\Symbol\MetricSubject::declaration(
                                DeclarationPath::of($symbolPath, RelativePath::fromString('tmp/test.php'), DeclarationOrdinal::fromRank(0)),
                            ),
                            'metrics' => $classBag,
                            'line' => 5,
                            'start' => 16,
                        ],
                    ],
                ),
            ),
        ];

        $this->strategy->method('execute')->willReturn($processingResults);

        $orchestrator = $this->createOrchestrator();
        $repository = $this->repository();

        $orchestrator->collect($files, $repository, AbsolutePath::fromString('/tmp'));

        self::assertTrue($repository->hasSubject($this->exact($symbolPath)));
        self::assertSame(25, $repository->getSubject($this->exact($symbolPath))->get('complexity.wmc'));
    }

    #[Test]
    public function itRegistersClassDerivedMetricsForDistinctExactDeclarationsWithTheSameLogicalName(): void
    {
        $files = [new SplFileInfo('/tmp/test.php')];
        $file = RelativePath::fromString('tmp/test.php');
        $symbolPath = SymbolPath::forClass('App', 'Service');
        $firstSubject = \Qualimetrix\Core\Symbol\MetricSubject::declaration(
            DeclarationPath::of($symbolPath, $file, DeclarationOrdinal::fromRank(0)),
        );
        $secondSubject = \Qualimetrix\Core\Symbol\MetricSubject::declaration(
            DeclarationPath::of($symbolPath, $file, DeclarationOrdinal::fromRank(1)),
        );

        $derivedCollector = self::createStub(DerivedCollectorInterface::class);
        $derivedCollector->method('provides')->willReturn(['design.type-coverage.all']);
        $derivedCollector->method('getMetricDefinitions')->willReturn([
            new MetricDefinition('design.type-coverage.all', SymbolLevel::Class_),
        ]);
        $extractor = new DerivedMetricExtractor(new CompositeCollector([], new DeclarationRegistrarFactory(), [$derivedCollector]));

        $processingResults = [
            FileProcessingResult::success(
                filePath: $file,
                payload: new SuccessfulFileProcessing(
                    fileBag: MetricBag::fromArray([
                        'design.type-coverage.all:' . $firstSubject->toCanonical() => 100.0,
                        'design.type-coverage.all:' . $secondSubject->toCanonical() => 50.0,
                    ]),
                    classLikeDeclarations: [],
                    classMetrics: [
                        $firstSubject->toCanonical() => [
                            'subject' => $firstSubject,
                            'metrics' => MetricBag::fromArray(['design.type-coverage.param.total' => 2]),
                            'line' => 5,
                            'start' => 5,
                        ],
                        $secondSubject->toCanonical() => [
                            'subject' => $secondSubject,
                            'metrics' => MetricBag::fromArray(['design.type-coverage.param.total' => 2]),
                            'line' => 20,
                            'start' => 20,
                        ],
                    ],
                ),
            ),
        ];
        $this->strategy->method('execute')->willReturn($processingResults);

        $orchestrator = new CollectionOrchestrator(
            $this->fileProcessor,
            $this->strategySelector,
            $extractor,
            $this->progress,
            self::createStub(ProfilerInterface::class),
            $this->logger,
        );
        $repository = $this->repository();

        $orchestrator->collect($files, $repository, AbsolutePath::fromString('/tmp'));

        self::assertSame(100.0, $repository->getSubject($firstSubject)->get('design.type-coverage.all'));
        self::assertSame(50.0, $repository->getSubject($secondSubject)->get('design.type-coverage.all'));
    }

    #[Test]
    public function itCollectsDependenciesFromResults(): void
    {
        $files = [new SplFileInfo('/tmp/test.php')];
        $dependency1 = $this->dependency('App\Foo', 'App\Bar', DependencyType::New_, 'tmp/test.php', 10);
        $dependency2 = $this->dependency('App\Foo', 'App\Baz', DependencyType::Extends, 'tmp/test.php', 5);

        $processingResults = [
            FileProcessingResult::success(
                filePath: RelativePath::fromString('tmp/test.php'),
                payload: new SuccessfulFileProcessing(
                    fileBag: new MetricBag(),
                    classLikeDeclarations: [],
                    callableMetrics: [],
                    classMetrics: [],
                    dependencies: [$dependency1, $dependency2],
                ),
            ),
        ];

        $this->strategy->method('execute')->willReturn($processingResults);

        $orchestrator = $this->createOrchestrator();
        $repository = $this->repository();

        $result = $orchestrator->collect($files, $repository, AbsolutePath::fromString('/tmp'));

        self::assertCount(2, $result->dependencies);
        self::assertSame('App\Foo', $result->dependencies[0]->sourceLogical()->toString());
        self::assertSame('App\Bar', $result->dependencies[0]->targetLogical()->toString());
        self::assertSame('App\Baz', $result->dependencies[1]->targetLogical()->toString());
    }

    #[Test]
    public function itMergesDependenciesFromMultipleFiles(): void
    {
        $files = [
            new SplFileInfo('/tmp/file1.php'),
            new SplFileInfo('/tmp/file2.php'),
        ];

        $dep1 = $this->dependency('App\Foo', 'App\Bar', DependencyType::New_, 'tmp/file1.php', 10);
        $dep2 = $this->dependency('App\Baz', 'App\Qux', DependencyType::Implements, 'tmp/file2.php', 5);

        $processingResults = [
            FileProcessingResult::success(
                filePath: RelativePath::fromString('tmp/file1.php'),
                payload: new SuccessfulFileProcessing(
                    fileBag: new MetricBag(),
                    classLikeDeclarations: [],
                    dependencies: [$dep1],
                ),
            ),
            FileProcessingResult::success(
                filePath: RelativePath::fromString('tmp/file2.php'),
                payload: new SuccessfulFileProcessing(
                    fileBag: new MetricBag(),
                    classLikeDeclarations: [],
                    dependencies: [$dep2],
                ),
            ),
        ];

        $this->strategy->method('execute')->willReturn($processingResults);

        $orchestrator = $this->createOrchestrator();
        $repository = $this->repository();

        $result = $orchestrator->collect($files, $repository, AbsolutePath::fromString('/tmp'));

        self::assertSame(2, $result->filesAnalyzed);
        self::assertCount(2, $result->dependencies);
    }

    #[Test]
    public function itHandlesAllFilesFailingProcessing(): void
    {
        $files = [
            new SplFileInfo('/tmp/broken1.php'),
            new SplFileInfo('/tmp/broken2.php'),
        ];

        $processingResults = [
            FileProcessingResult::failure(RelativePath::fromString('tmp/broken1.php'), 'Parse error: unexpected token'),
            FileProcessingResult::failure(RelativePath::fromString('tmp/broken2.php'), 'File not found'),
        ];

        $this->strategy->method('execute')->willReturn($processingResults);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::exactly(2))->method('warning');

        $orchestrator = $this->createOrchestratorWith(logger: $logger);
        $repository = $this->repository();

        $result = $orchestrator->collect($files, $repository, AbsolutePath::fromString('/tmp'));

        self::assertSame(0, $result->filesAnalyzed);
        self::assertSame(2, $result->filesSkipped);
        self::assertSame([], $result->dependencies);
    }

    #[Test]
    public function itHandlesPartialFailures(): void
    {
        $files = [
            new SplFileInfo('/tmp/good.php'),
            new SplFileInfo('/tmp/bad1.php'),
            new SplFileInfo('/tmp/bad2.php'),
            new SplFileInfo('/tmp/good2.php'),
        ];

        $processingResults = [
            FileProcessingResult::success(
                filePath: RelativePath::fromString('tmp/good.php'),
                payload: new SuccessfulFileProcessing(
                    fileBag: MetricBag::fromArray(['size.loc' => 50]),
                    classLikeDeclarations: [],
                ),
            ),
            FileProcessingResult::failure(RelativePath::fromString('tmp/bad1.php'), 'Syntax error'),
            FileProcessingResult::failure(RelativePath::fromString('tmp/bad2.php'), 'Parse error'),
            FileProcessingResult::success(
                filePath: RelativePath::fromString('tmp/good2.php'),
                payload: new SuccessfulFileProcessing(
                    fileBag: MetricBag::fromArray(['size.loc' => 75]),
                    classLikeDeclarations: [],
                ),
            ),
        ];

        $this->strategy->method('execute')->willReturn($processingResults);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::exactly(2))->method('warning')->willReturnCallback(
            function (string $message, array $context): void {
                self::assertSame('Failed to process file', $message);
                self::assertArrayHasKey('file', $context);
                self::assertArrayHasKey('error', $context);
            },
        );

        $orchestrator = $this->createOrchestratorWith(logger: $logger);
        $repository = $this->repository();

        $result = $orchestrator->collect($files, $repository, AbsolutePath::fromString('/tmp'));

        self::assertSame(2, $result->filesAnalyzed);
        self::assertSame(2, $result->filesSkipped);
    }

    #[Test]
    public function itFoldsSuccessfulPayloadsAndTypedFailuresWithoutLosingControls(): void
    {
        $files = [
            new SplFileInfo('/tmp/good.php'),
            new SplFileInfo('/tmp/empty-controls.php'),
            new SplFileInfo('/tmp/parse.php'),
            new SplFileInfo('/tmp/good2.php'),
            new SplFileInfo('/tmp/processing.php'),
        ];
        $path = RelativePath::fromString('tmp/good.php');
        $emptyControlsPath = RelativePath::fromString('tmp/empty-controls.php');
        $secondPath = RelativePath::fromString('tmp/good2.php');
        $subject = \Qualimetrix\Core\Symbol\MetricSubject::logicalClass(
            new LogicalClassPath(SymbolPath::fromClassFqn('App\\Service')),
        );
        $suppression = new Suppression('complexity', 'fixture', 7, SuppressionType::File, position: 0);
        $secondSuppression = new Suppression('design', 'second fixture', 17, SuppressionType::NextLine, position: 0, silencedLine: 17 + 1);
        $override = new ThresholdOverride('complexity.ccn', 12, 20, 8, $subject, ControlScope::Class_);
        $secondOverride = new ThresholdOverride('design.type-coverage.param', 95, 80, 18, $subject, ControlScope::Class_);
        $diagnostic = new ThresholdDiagnostic(9, $subject, 'complexity.ccn', 'invalid fixture threshold', 0);
        $secondDiagnostic = new ThresholdDiagnostic(19, $subject, 'coupling.cbo', 'second invalid fixture threshold', 0);
        $dependencies = [
            $this->dependency('App\\Service', 'App\\Port', DependencyType::Implements, 'tmp/good.php', 10),
            $this->dependency('App\\Service', 'App\\Helper', DependencyType::New_, 'tmp/good.php', 11),
        ];
        $secondDependency = $this->dependency(
            'App\\SecondService',
            'App\\SecondPort',
            DependencyType::Implements,
            'tmp/good2.php',
            20,
        );

        $this->strategy->method('execute')->willReturn([
            FileProcessingResult::success(
                filePath: $path,
                payload: new SuccessfulFileProcessing(
                    fileBag: MetricBag::fromArray(['size.loc' => 12]),
                    classLikeDeclarations: [],
                    dependencies: $dependencies,
                    suppressions: [$suppression],
                    thresholdOverrides: [$override],
                    thresholdDiagnostics: [$diagnostic],
                ),
            ),
            FileProcessingResult::success(
                filePath: $emptyControlsPath,
                payload: new SuccessfulFileProcessing(
                    fileBag: MetricBag::fromArray(['size.loc' => 3]),
                    classLikeDeclarations: [],
                ),
            ),
            FileProcessingResult::failure(
                RelativePath::fromString('tmp/parse.php'),
                'parse failed',
                FileProcessingFailureKind::Parse,
            ),
            FileProcessingResult::success(
                filePath: $secondPath,
                payload: new SuccessfulFileProcessing(
                    fileBag: MetricBag::fromArray(['size.loc' => 8]),
                    classLikeDeclarations: [],
                    dependencies: [$secondDependency],
                    suppressions: [$secondSuppression],
                    thresholdOverrides: [$secondOverride],
                    thresholdDiagnostics: [$secondDiagnostic],
                ),
            ),
            FileProcessingResult::failure(
                RelativePath::fromString('tmp/processing.php'),
                'processing failed',
                FileProcessingFailureKind::Processing,
            ),
        ]);

        $warningContexts = [];
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::exactly(2))->method('warning')->willReturnCallback(
            static function (string $message, array $context) use (&$warningContexts): void {
                self::assertSame('Failed to process file', $message);
                $warningContexts[] = $context;
            },
        );
        $progress = $this->createMock(ProgressReporterInterface::class);
        $progressMessages = [];
        $progress->expects(self::once())->method('start')->with(5);
        $progress->expects(self::exactly(5))->method('setMessage')->willReturnCallback(
            static function (string $message) use (&$progressMessages): void {
                $progressMessages[] = $message;
            },
        );
        $progress->expects(self::exactly(5))->method('advance');
        $progress->expects(self::once())->method('finish');
        $repository = $this->repository();

        $output = $this->createOrchestratorWith(logger: $logger, progress: $progress)->collect(
            $files,
            $repository,
            AbsolutePath::fromString('/tmp'),
        );

        self::assertSame([$path, $emptyControlsPath, $secondPath], $output->analyzedFiles);
        self::assertSame(
            ['tmp/parse.php', 'tmp/processing.php'],
            array_map(static fn(FileProcessingResult $failure): string => $failure->filePath->value(), $output->failures),
        );
        self::assertSame(
            [FileProcessingFailureKind::Parse, FileProcessingFailureKind::Processing],
            array_map(
                static fn(FileProcessingResult $failure): FileProcessingFailureKind => $failure->failureKind(),
                $output->failures,
            ),
        );
        self::assertSame([
            ['file' => 'tmp/parse.php', 'error' => 'parse failed'],
            ['file' => 'tmp/processing.php', 'error' => 'processing failed'],
        ], $warningContexts);
        self::assertSame([
            'Registering good.php',
            'Registering empty-controls.php',
            'Registering parse.php',
            'Registering good2.php',
            'Registering processing.php',
        ], $progressMessages);
        self::assertSame([$suppression], $output->suppressions[$path->value()]);
        self::assertSame([$secondSuppression], $output->suppressions[$secondPath->value()]);
        self::assertSame([$override], $output->thresholdOverrides[$path->value()]);
        self::assertSame([$secondOverride], $output->thresholdOverrides[$secondPath->value()]);
        self::assertSame([$diagnostic], $output->thresholdDiagnostics[$path->value()]);
        self::assertSame([$secondDiagnostic], $output->thresholdDiagnostics[$secondPath->value()]);
        self::assertSame(['tmp/good.php', 'tmp/good2.php'], array_keys($output->suppressions));
        self::assertSame(['tmp/good.php', 'tmp/good2.php'], array_keys($output->thresholdOverrides));
        self::assertSame(['tmp/good.php', 'tmp/good2.php'], array_keys($output->thresholdDiagnostics));
        self::assertArrayNotHasKey($emptyControlsPath->value(), $output->suppressions);
        self::assertArrayNotHasKey($emptyControlsPath->value(), $output->thresholdOverrides);
        self::assertArrayNotHasKey($emptyControlsPath->value(), $output->thresholdDiagnostics);
        self::assertSame([...$dependencies, $secondDependency], $output->dependencies);
        self::assertTrue($repository->has(SymbolPath::forFile($path)));
        self::assertTrue($repository->has(SymbolPath::forFile($emptyControlsPath)));
        self::assertTrue($repository->has(SymbolPath::forFile($secondPath)));
        self::assertFalse($repository->has(SymbolPath::forFile(RelativePath::fromString('tmp/parse.php'))));
        self::assertFalse($repository->has(SymbolPath::forFile(RelativePath::fromString('tmp/processing.php'))));
    }

    #[Test]
    public function itConvertsUnexpectedSequentialExceptionsToTypedPerFileFailures(): void
    {
        $files = [new SplFileInfo('/tmp/broken.php')];
        $processor = self::createStub(FileProcessorInterface::class);
        $processor->method('process')->willThrowException(new RuntimeException('collector crashed'));

        $strategy = self::createStub(ExecutionStrategyInterface::class);
        $strategy->method('execute')->willReturnCallback(
            static fn(array $input, callable $callback): array => array_map($callback, $input),
        );
        $selector = self::createStub(StrategySelectorInterface::class);
        $selector->method('select')->willReturn($strategy);

        $orchestrator = new CollectionOrchestrator(
            $processor,
            $selector,
            $this->derivedMetricExtractor,
            $this->progress,
            self::createStub(ProfilerInterface::class),
            $this->logger,
        );

        $output = $orchestrator->collect(
            $files,
            $this->repository(),
            AbsolutePath::fromString('/tmp'),
        );

        self::assertSame(0, $output->filesAnalyzed);
        self::assertSame(1, $output->filesSkipped);
        self::assertSame(FileProcessingFailureKind::Processing, $output->failures[0]->failureKind());
        self::assertSame('broken.php', $output->failures[0]->filePath->value());
    }

    #[Test]
    public function itReportsProgressDuringCollection(): void
    {
        $files = [
            new SplFileInfo('/tmp/file1.php'),
            new SplFileInfo('/tmp/file2.php'),
        ];

        $processingResults = [
            FileProcessingResult::success(
                filePath: RelativePath::fromString('tmp/file1.php'),
                payload: new SuccessfulFileProcessing(
                    fileBag: new MetricBag(),
                    classLikeDeclarations: [],
                ),
            ),
            FileProcessingResult::success(
                filePath: RelativePath::fromString('tmp/file2.php'),
                payload: new SuccessfulFileProcessing(
                    fileBag: new MetricBag(),
                    classLikeDeclarations: [],
                ),
            ),
        ];

        $this->strategy->method('execute')->willReturn($processingResults);

        // Verify progress reporting sequence
        $progress = $this->createMock(ProgressReporterInterface::class);
        $progress->expects(self::once())->method('start')->with(2);
        $progress->expects(self::exactly(2))->method('setMessage')
            ->willReturnCallback(function (string $message): void {
                self::assertStringStartsWith('Registering ', $message);
            });
        $progress->expects(self::exactly(2))->method('advance');
        $progress->expects(self::once())->method('finish');

        $orchestrator = $this->createOrchestratorWith(progress: $progress);
        $repository = $this->repository();

        $orchestrator->collect($files, $repository, AbsolutePath::fromString('/tmp'));
    }

    #[Test]
    public function itPassesCallableToExecutionStrategy(): void
    {
        $files = [new SplFileInfo('/tmp/test.php')];

        $strategy = $this->createMock(ExecutionStrategyInterface::class);
        $strategySelector = self::createStub(StrategySelectorInterface::class);
        $strategySelector->method('select')->willReturn($strategy);

        // Verify that strategy receives a callable
        $strategy->expects(self::once())
            ->method('execute')
            ->with(
                self::identicalTo($files),
                self::isCallable(),
            )
            ->willReturnCallback(static function (...$arguments): array {
                self::assertCount(3, $arguments);
                self::assertNull($arguments[2]);

                return [
                    FileProcessingResult::success(
                        filePath: RelativePath::fromString('tmp/test.php'),
                        payload: new SuccessfulFileProcessing(
                            fileBag: new MetricBag(),
                            classLikeDeclarations: [],
                        ),
                    ),
                ];
            });

        $orchestrator = $this->createOrchestratorWith(strategySelector: $strategySelector);
        $repository = $this->repository();

        $orchestrator->collect($files, $repository, AbsolutePath::fromString('/tmp'));
    }

    #[Test]
    public function itRegistersDerivedMetricsForMethods(): void
    {
        // Create mock derived collector
        $derivedCollector = self::createStub(DerivedCollectorInterface::class);
        $derivedCollector->method('provides')->willReturn(['maintainability.mi']);
        $derivedCollector->method('getMetricDefinitions')->willReturn([
            new MetricDefinition('maintainability.mi', SymbolLevel::Callable),
        ]);

        $compositeCollector = new CompositeCollector([], new DeclarationRegistrarFactory(), [$derivedCollector]);

        $files = [new SplFileInfo('/tmp/test.php')];
        $methodSymbol = SymbolPath::forMethod('App', 'Service', 'calculate');

        $callable = $this->callable($methodSymbol, MetricBag::fromArray(['complexity.ccn' => 5, 'size.loc' => 20]), 15, 'tmp/test.php');

        // File bag contains base metrics plus the declaration-scoped derived metric.
        $fileBag = MetricBag::fromArray([
            'complexity.ccn:App\Service::calculate' => 5,
            'size.loc:App\Service::calculate' => 20,
            $this->derivedKey('maintainability.mi', $callable) => 85.5,
        ]);

        $processingResults = [
            FileProcessingResult::success(
                filePath: RelativePath::fromString('tmp/test.php'),
                payload: new SuccessfulFileProcessing(
                    fileBag: $fileBag,
                    classLikeDeclarations: [],
                    callableMetrics: [$callable],
                ),
            ),
        ];

        $this->strategy->method('execute')->willReturn($processingResults);

        $orchestrator = new CollectionOrchestrator(
            fileProcessor: $this->fileProcessor,
            strategySelector: $this->strategySelector,
            derivedMetricExtractor: new DerivedMetricExtractor($compositeCollector),
            progress: $this->progress,
            profiler: self::createStub(ProfilerInterface::class),
            logger: $this->logger,
        );

        $repository = $this->repository();

        $orchestrator->collect($files, $repository, AbsolutePath::fromString('/tmp'));

        // Verify that derived metric was added to method symbol
        self::assertTrue($repository->hasSubject($this->exact($methodSymbol)));
        $methodBag = $repository->getSubject($this->exact($methodSymbol));
        self::assertSame(85.5, $methodBag->get('maintainability.mi'));
    }

    #[Test]
    public function itIgnoresDerivedMetricsForNonExistentMethods(): void
    {
        // Create mock derived collector
        $derivedCollector = self::createStub(DerivedCollectorInterface::class);
        $derivedCollector->method('provides')->willReturn(['maintainability.mi']);

        $compositeCollector = new CompositeCollector([], new DeclarationRegistrarFactory(), [$derivedCollector]);

        $files = [new SplFileInfo('/tmp/test.php')];

        // File bag contains derived metric for method that doesn't exist
        $fileBag = MetricBag::fromArray([
            'maintainability.mi:App\NonExistent::method' => 85.5,
        ]);

        $processingResults = [
            FileProcessingResult::success(
                filePath: RelativePath::fromString('tmp/test.php'),
                payload: new SuccessfulFileProcessing(
                    fileBag: $fileBag,
                    classLikeDeclarations: [],
                    callableMetrics: [], // No methods registered
                ),
            ),
        ];

        $this->strategy->method('execute')->willReturn($processingResults);

        $orchestrator = new CollectionOrchestrator(
            fileProcessor: $this->fileProcessor,
            strategySelector: $this->strategySelector,
            derivedMetricExtractor: new DerivedMetricExtractor($compositeCollector),
            progress: $this->progress,
            profiler: self::createStub(ProfilerInterface::class),
            logger: $this->logger,
        );

        $repository = $this->repository();

        $orchestrator->collect($files, $repository, AbsolutePath::fromString('/tmp'));

        // Verify that derived metric was NOT added (method doesn't exist)
        $nonExistentSymbol = SymbolPath::forMethod('App', 'NonExistent', 'method');
        self::assertFalse($repository->hasSubject($this->exact($nonExistentSymbol)));
    }

    #[Test]
    public function itIgnoresInvalidMethodFqnsInDerivedMetrics(): void
    {
        // Create mock derived collector
        $derivedCollector = self::createStub(DerivedCollectorInterface::class);
        $derivedCollector->method('provides')->willReturn(['maintainability.mi']);

        $compositeCollector = new CompositeCollector([], new DeclarationRegistrarFactory(), [$derivedCollector]);

        $files = [new SplFileInfo('/tmp/test.php')];

        // File bag contains invalid FQNs
        $fileBag = MetricBag::fromArray([
            'maintainability.mi:InvalidFqn' => 85.5, // no ::
            'maintainability.mi:123Invalid::method' => 90.0, // starts with digit
            'maintainability.mi:' => 80.0, // empty FQN
            'maintainability.mi:::double' => 75.0, // invalid format
        ]);

        $processingResults = [
            FileProcessingResult::success(
                filePath: RelativePath::fromString('tmp/test.php'),
                payload: new SuccessfulFileProcessing(
                    fileBag: $fileBag,
                    classLikeDeclarations: [],
                ),
            ),
        ];

        $this->strategy->method('execute')->willReturn($processingResults);

        $orchestrator = new CollectionOrchestrator(
            fileProcessor: $this->fileProcessor,
            strategySelector: $this->strategySelector,
            derivedMetricExtractor: new DerivedMetricExtractor($compositeCollector),
            progress: $this->progress,
            profiler: self::createStub(ProfilerInterface::class),
            logger: $this->logger,
        );

        $repository = $this->repository();

        // Should not throw exceptions
        $result = $orchestrator->collect($files, $repository, AbsolutePath::fromString('/tmp'));

        self::assertSame(1, $result->filesAnalyzed);
    }

    #[Test]
    public function itHandlesDerivedMetricsWithoutNamespace(): void
    {
        // Create mock derived collector
        $derivedCollector = self::createStub(DerivedCollectorInterface::class);
        $derivedCollector->method('provides')->willReturn(['maintainability.mi']);
        $derivedCollector->method('getMetricDefinitions')->willReturn([
            new MetricDefinition('maintainability.mi', SymbolLevel::Callable),
        ]);

        $compositeCollector = new CompositeCollector([], new DeclarationRegistrarFactory(), [$derivedCollector]);

        $files = [new SplFileInfo('/tmp/test.php')];
        $methodSymbol = SymbolPath::forMethod('', 'SimpleClass', 'method');

        $callable = $this->callable($methodSymbol, MetricBag::fromArray(['complexity.ccn' => 3]), 10, 'tmp/test.php');

        // File bag contains the declaration-scoped derived metric for a class without namespace.
        $fileBag = MetricBag::fromArray([
            $this->derivedKey('maintainability.mi', $callable) => 85.5,
        ]);

        $processingResults = [
            FileProcessingResult::success(
                filePath: RelativePath::fromString('tmp/test.php'),
                payload: new SuccessfulFileProcessing(
                    fileBag: $fileBag,
                    classLikeDeclarations: [],
                    callableMetrics: [$callable],
                ),
            ),
        ];

        $this->strategy->method('execute')->willReturn($processingResults);

        $orchestrator = new CollectionOrchestrator(
            fileProcessor: $this->fileProcessor,
            strategySelector: $this->strategySelector,
            derivedMetricExtractor: new DerivedMetricExtractor($compositeCollector),
            progress: $this->progress,
            profiler: self::createStub(ProfilerInterface::class),
            logger: $this->logger,
        );

        $repository = $this->repository();

        $orchestrator->collect($files, $repository, AbsolutePath::fromString('/tmp'));

        // Verify that derived metric was added
        self::assertTrue($repository->hasSubject($this->exact($methodSymbol)));
        $methodBag = $repository->getSubject($this->exact($methodSymbol));
        self::assertSame(85.5, $methodBag->get('maintainability.mi'));
    }

    #[Test]
    public function itIgnoresNonDerivedMetricsWithColonFormat(): void
    {
        // Create mock derived collector that provides 'maintainability.mi'
        $derivedCollector = self::createStub(DerivedCollectorInterface::class);
        $derivedCollector->method('provides')->willReturn(['maintainability.mi']);
        $derivedCollector->method('getMetricDefinitions')->willReturn([
            new MetricDefinition('maintainability.mi', SymbolLevel::Callable),
        ]);

        $compositeCollector = new CompositeCollector([], new DeclarationRegistrarFactory(), [$derivedCollector]);

        $files = [new SplFileInfo('/tmp/test.php')];

        $callable = $this->callable(SymbolPath::forMethod('App', 'Service', 'method'), new MetricBag(), 10, 'tmp/test.php');

        // File bag contains aggregate-looking keys and one declaration-scoped derived metric.
        $fileBag = MetricBag::fromArray([
            'complexity.ccn:App\Service::method' => 5, // not a derived metric
            'size.loc:App\Service::method' => 20, // not a derived metric
            $this->derivedKey('maintainability.mi', $callable) => 85.5,
        ]);

        $processingResults = [
            FileProcessingResult::success(
                filePath: RelativePath::fromString('tmp/test.php'),
                payload: new SuccessfulFileProcessing(
                    fileBag: $fileBag,
                    classLikeDeclarations: [],
                    callableMetrics: [$callable],
                ),
            ),
        ];

        $this->strategy->method('execute')->willReturn($processingResults);

        $orchestrator = new CollectionOrchestrator(
            fileProcessor: $this->fileProcessor,
            strategySelector: $this->strategySelector,
            derivedMetricExtractor: new DerivedMetricExtractor($compositeCollector),
            progress: $this->progress,
            profiler: self::createStub(ProfilerInterface::class),
            logger: $this->logger,
        );

        $repository = $this->repository();

        $orchestrator->collect($files, $repository, AbsolutePath::fromString('/tmp'));

        // Only 'maintainability.mi' should be added as derived metric
        $methodSymbol = SymbolPath::forMethod('App', 'Service', 'method');
        $methodBag = $repository->getSubject($this->exact($methodSymbol));

        self::assertTrue($methodBag->has('maintainability.mi'));
        self::assertFalse($methodBag->has('complexity.ccn')); // base metrics not added via derived path
        self::assertFalse($methodBag->has('size.loc'));
    }

    #[Test]
    public function itHandlesMetricsWithoutColonSeparator(): void
    {
        // Create mock derived collector
        $derivedCollector = self::createStub(DerivedCollectorInterface::class);
        $derivedCollector->method('provides')->willReturn(['maintainability.mi']);

        $compositeCollector = new CompositeCollector([], new DeclarationRegistrarFactory(), [$derivedCollector]);

        $files = [new SplFileInfo('/tmp/test.php')];

        // File bag contains regular metrics without colon separator
        $fileBag = MetricBag::fromArray([
            'totalLoc' => 100,
            'fileComplexity' => 50,
        ]);

        $processingResults = [
            FileProcessingResult::success(
                filePath: RelativePath::fromString('tmp/test.php'),
                payload: new SuccessfulFileProcessing(
                    fileBag: $fileBag,
                    classLikeDeclarations: [],
                ),
            ),
        ];

        $this->strategy->method('execute')->willReturn($processingResults);

        $orchestrator = new CollectionOrchestrator(
            fileProcessor: $this->fileProcessor,
            strategySelector: $this->strategySelector,
            derivedMetricExtractor: new DerivedMetricExtractor($compositeCollector),
            progress: $this->progress,
            profiler: self::createStub(ProfilerInterface::class),
            logger: $this->logger,
        );

        $repository = $this->repository();

        // Should not throw exceptions
        $result = $orchestrator->collect($files, $repository, AbsolutePath::fromString('/tmp'));

        self::assertSame(1, $result->filesAnalyzed);

        // Verify file metrics were registered
        $fileSymbol = SymbolPath::forFile(RelativePath::fromString('tmp/test.php'));
        self::assertTrue($repository->has($fileSymbol));
        self::assertSame(100, $repository->get($fileSymbol)->get('totalLoc'));
    }

    #[Test]
    public function itHandlesNoDerivedCollectors(): void
    {
        // CompositeCollector with no derived collectors
        $compositeCollector = new CompositeCollector([], new DeclarationRegistrarFactory());

        $files = [new SplFileInfo('/tmp/test.php')];
        $methodSymbol = SymbolPath::forMethod('App', 'Service', 'method');

        // File bag contains metrics with colon format
        $fileBag = MetricBag::fromArray([
            'complexity.ccn:App\Service::method' => 5,
        ]);

        $processingResults = [
            FileProcessingResult::success(
                filePath: RelativePath::fromString('tmp/test.php'),
                payload: new SuccessfulFileProcessing(
                    fileBag: $fileBag,
                    classLikeDeclarations: [],
                    callableMetrics: [$this->callable($methodSymbol, MetricBag::fromArray(['complexity.ccn' => 5]), 10, 'tmp/test.php')],
                ),
            ),
        ];

        $this->strategy->method('execute')->willReturn($processingResults);

        $orchestrator = new CollectionOrchestrator(
            fileProcessor: $this->fileProcessor,
            strategySelector: $this->strategySelector,
            derivedMetricExtractor: new DerivedMetricExtractor($compositeCollector),
            progress: $this->progress,
            profiler: self::createStub(ProfilerInterface::class),
            logger: $this->logger,
        );

        $repository = $this->repository();

        $orchestrator->collect($files, $repository, AbsolutePath::fromString('/tmp'));

        // Verify that method metrics were registered normally
        self::assertTrue($repository->hasSubject($this->exact($methodSymbol)));
        self::assertSame(5, $repository->getSubject($this->exact($methodSymbol))->get('complexity.ccn'));
    }

    #[Test]
    public function itHandlesUnicodeInMethodFqn(): void
    {
        // Create mock derived collector
        $derivedCollector = self::createStub(DerivedCollectorInterface::class);
        $derivedCollector->method('provides')->willReturn(['maintainability.mi']);
        $derivedCollector->method('getMetricDefinitions')->willReturn([
            new MetricDefinition('maintainability.mi', SymbolLevel::Callable),
        ]);

        $compositeCollector = new CompositeCollector([], new DeclarationRegistrarFactory(), [$derivedCollector]);

        $files = [new SplFileInfo('/tmp/test.php')];
        // PHP allows Unicode in identifiers (0x7f-0xff range)
        $methodSymbol = SymbolPath::forMethod('App', 'Service', 'calculate');

        $callable = $this->callable($methodSymbol, MetricBag::fromArray(['complexity.ccn' => 3]), 10, 'tmp/test.php');

        // File bag contains a declaration-scoped derived metric.
        $fileBag = MetricBag::fromArray([
            $this->derivedKey('maintainability.mi', $callable) => 85.5,
        ]);

        $processingResults = [
            FileProcessingResult::success(
                filePath: RelativePath::fromString('tmp/test.php'),
                payload: new SuccessfulFileProcessing(
                    fileBag: $fileBag,
                    classLikeDeclarations: [],
                    callableMetrics: [$callable],
                ),
            ),
        ];

        $this->strategy->method('execute')->willReturn($processingResults);

        $orchestrator = new CollectionOrchestrator(
            fileProcessor: $this->fileProcessor,
            strategySelector: $this->strategySelector,
            derivedMetricExtractor: new DerivedMetricExtractor($compositeCollector),
            progress: $this->progress,
            profiler: self::createStub(ProfilerInterface::class),
            logger: $this->logger,
        );

        $repository = $this->repository();

        $orchestrator->collect($files, $repository, AbsolutePath::fromString('/tmp'));

        // Verify that derived metric was added for method with non-ASCII identifiers
        self::assertTrue($repository->hasSubject($this->exact($methodSymbol)));
        $methodBag = $repository->getSubject($this->exact($methodSymbol));
        self::assertSame(85.5, $methodBag->get('maintainability.mi'));
    }

    #[Test]
    public function itSelectsStrategyFreshOnEachCollectCall(): void
    {
        $files = [new SplFileInfo('/tmp/test.php')];

        $processingResult = FileProcessingResult::success(
            filePath: RelativePath::fromString('tmp/test.php'),
            payload: new SuccessfulFileProcessing(
                fileBag: new MetricBag(),
                classLikeDeclarations: [],
            ),
        );

        // Strategy selector should be called on each collect() call
        $strategySelector = $this->createMock(StrategySelectorInterface::class);
        $strategySelector->expects(self::exactly(2))
            ->method('select')
            ->willReturn($this->strategy);

        $this->strategy->method('execute')->willReturn([$processingResult]);

        $orchestrator = $this->createOrchestratorWith(strategySelector: $strategySelector);

        $repository1 = $this->repository();
        $orchestrator->collect($files, $repository1, AbsolutePath::fromString('/tmp'));

        $repository2 = $this->repository();
        $orchestrator->collect($files, $repository2, AbsolutePath::fromString('/tmp'));
    }

    private function createOrchestrator(): CollectionOrchestrator
    {
        return new CollectionOrchestrator(
            fileProcessor: $this->fileProcessor,
            strategySelector: $this->strategySelector,
            derivedMetricExtractor: $this->derivedMetricExtractor,
            progress: $this->progress,
            profiler: self::createStub(ProfilerInterface::class),
            logger: $this->logger,
        );
    }

    private function createOrchestratorWith(
        ?StrategySelectorInterface $strategySelector = null,
        ?ProgressReporterInterface $progress = null,
        ?LoggerInterface $logger = null,
    ): CollectionOrchestrator {
        return new CollectionOrchestrator(
            fileProcessor: $this->fileProcessor,
            strategySelector: $strategySelector ?? $this->strategySelector,
            derivedMetricExtractor: $this->derivedMetricExtractor,
            progress: $progress ?? $this->progress,
            profiler: self::createStub(ProfilerInterface::class),
            logger: $logger ?? $this->logger,
        );
    }

    private function callable(SymbolPath $symbol, MetricBag $metrics, int $line, string $file): CallableWithMetrics
    {
        return new CallableWithMetrics(
            DeclarationPath::of($symbol, RelativePath::fromString($file), DeclarationOrdinal::fromRank(0)),
            0,
            CallableKind::Method,
            null,
            null,
            DeclarationPath::of(SymbolPath::forClass($symbol->namespace ?? '', $symbol->type ?? ''), DeclarationPath::of($symbol, RelativePath::fromString($file), DeclarationOrdinal::fromRank(0))->file, DeclarationOrdinal::fromRank(0)),
            $metrics,
        );
    }

    private function derivedKey(string $metric, CallableWithMetrics $callable): string
    {
        return $metric . ':' . $callable->kind->value . ':' . $callable->declarationPath->toCanonical();
    }

    private function dependency(string $source, string $target, DependencyType $type, string $file, int $line): Dependency
    {
        $path = RelativePath::fromString($file);

        return Dependency::ofKind(
            DeclarationPath::of(SymbolPath::fromClassFqn($source), $path, DeclarationOrdinal::fromRank(0)),
            new LogicalClassPath(SymbolPath::fromClassFqn($target)),
            $type,
            new Location($path, $line),
        );
    }
    private function repository(): InMemoryMetricRepository
    {
        return new InMemoryMetricRepository([
            new MetricDefinition('complexity.wmc', SymbolLevel::Class_),
            new MetricDefinition('design.type-coverage.param.total', SymbolLevel::Class_),
            new MetricDefinition('design.type-coverage.all', SymbolLevel::Class_),
        ]);
    }

    private function exact(SymbolPath $logical): MetricSubject
    {
        return MetricSubject::declaration(DeclarationPath::of(
            $logical,
            RelativePath::fromString('tmp/test.php'),
            DeclarationOrdinal::fromRank(0),
        ));
    }

}
