<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Run\Integration\Pipeline;

use Closure;
use LogicException;
use PHPUnit\Framework\Attributes\Group;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Configuration\Contract\ConfigurationDocument;
use Qualimetrix\Analysis\Configuration\Contract\Pipeline\ConfigurationPipelineInterface;
use Qualimetrix\Analysis\Evidence\CircularDependency\CircularDependencyAnalysis;
use Qualimetrix\Analysis\Evidence\CircularDependency\CircularDependencyDetector;
use Qualimetrix\Analysis\Evidence\CircularDependency\CircularDependencyOptions;
use Qualimetrix\Analysis\Evidence\CircularDependency\CircularDependencyRule;
use Qualimetrix\Analysis\Evidence\CircularDependency\Edge\SiteFinding;
use Qualimetrix\Analysis\Evidence\Cohesion\Runtime\LcomCollectionConfigurationStore;
use Qualimetrix\Analysis\Evidence\Complexity\Cyclomatic\ComplexityRule;
use Qualimetrix\Analysis\Evidence\Complexity\Cyclomatic\CyclomaticComplexityCollector;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Definition\ResolvedComputedMetricDefinitions;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Evaluation\ComputedMetricEvaluationSummary;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Evaluation\ComputedMetricEvaluator;
use Qualimetrix\Analysis\Evidence\Coupling\CouplingAnalysis;
use Qualimetrix\Analysis\Evidence\Coupling\CouplingCollector;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphBuilderInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Evidence\DependencyModel\Extraction\DependencyResolver;
use Qualimetrix\Analysis\Evidence\DependencyModel\Extraction\DependencyVisitor;
use Qualimetrix\Analysis\Evidence\Duplication\CodeDuplicationOptions;
use Qualimetrix\Analysis\Evidence\Measurement\Aggregation\MeasurementAggregationService;
use Qualimetrix\Analysis\Evidence\Measurement\Aggregation\MetricAggregator;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\DeclarationRegistrarFactory;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\GlobalContextCollectorInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricCollectorInterface;
use Qualimetrix\Analysis\Evidence\Measurement\FileMeasurement\CompositeCollector;
use Qualimetrix\Analysis\Evidence\Measurement\FileMeasurement\DerivedMetricExtractor;
use Qualimetrix\Analysis\Evidence\Measurement\Repository\InMemoryMetricRepository;
use Qualimetrix\Analysis\Evidence\Size\LocCollector;
use Qualimetrix\Analysis\Finding\Contract\Channel\LevelActivity;
use Qualimetrix\Analysis\Finding\Contract\Configuration\FindingConfiguration;
use Qualimetrix\Analysis\Finding\Contract\Control\ControlScope;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Location;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Finding\Contract\RuleConfigurationInterface;
use Qualimetrix\Analysis\Finding\Contract\RuleExclusionStats;
use Qualimetrix\Analysis\Finding\Contract\RuleExecutionInterface;
use Qualimetrix\Analysis\Finding\Contract\RuleExecutionResult;
use Qualimetrix\Analysis\Finding\Contract\RuleMetadata;
use Qualimetrix\Analysis\Finding\Contract\Threshold\ThresholdOverride;
use Qualimetrix\Analysis\Finding\Rule\RuleInterface;
use Qualimetrix\Analysis\Finding\RuleConfiguration\OptionForms\RuleOptionDocumentForms;
use Qualimetrix\Analysis\Finding\RuleConfiguration\RuleOptionsRegistry;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitectureChannels;
use Qualimetrix\Analysis\Policy\Architecture\LayerViolation\LayerViolationRule;
use Qualimetrix\Analysis\Policy\Inline\Contract\Suppression\Suppression;
use Qualimetrix\Analysis\Policy\Inline\Contract\Threshold\ThresholdDiagnostic;
use Qualimetrix\Analysis\Policy\Inline\Extraction\SourceControlExtractor;
use Qualimetrix\Analysis\Policy\Inline\Threshold\RuleValidatorMapFactory;
use Qualimetrix\Analysis\Policy\Inline\Threshold\ThresholdOverrideExtractor;
use Qualimetrix\Analysis\Run\Collection\CollectionOrchestrator;
use Qualimetrix\Analysis\Run\Collection\FileProcessor;
use Qualimetrix\Analysis\Run\Collection\SourceReader;
use Qualimetrix\Analysis\Run\Contract\Collection\CollectionOrchestratorInterface;
use Qualimetrix\Analysis\Run\Contract\Collection\CollectionPhaseOutput;
use Qualimetrix\Analysis\Run\Contract\Collection\FileProcessingFailureKind;
use Qualimetrix\Analysis\Run\Contract\Collection\FileProcessingResult;
use Qualimetrix\Analysis\Run\Contract\Collection\FileProcessorInterface;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceRequest;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceVersionInterface;
use Qualimetrix\Analysis\Run\Contract\Configuration\GeneratedFilePolicy;
use Qualimetrix\Analysis\Run\Contract\Configuration\RunConfiguration;
use Qualimetrix\Analysis\Run\Contract\Coverage\AnalysisFailure;
use Qualimetrix\Analysis\Run\Contract\Coverage\AnalysisFailureKind;
use Qualimetrix\Analysis\Run\Contract\Discovery\DiscoveredProjectFiles;
use Qualimetrix\Analysis\Run\Contract\Discovery\ProjectFilesInterface;
use Qualimetrix\Analysis\Run\Contract\Discovery\SkippedEntry;
use Qualimetrix\Analysis\Run\Contract\FileSetInspectionFailure;
use Qualimetrix\Analysis\Run\Contract\FileSetInspectionParticipantInterface;
use Qualimetrix\Analysis\Run\Contract\Pipeline\AnalysisPipelineInterface;
use Qualimetrix\Analysis\Run\Discovery\Scope\ScopeFacts;
use Qualimetrix\Analysis\Run\Discovery\Selection\CandidateSelection;
use Qualimetrix\Analysis\Run\FileSetInspection\FileSetInspectionComposite;
use Qualimetrix\Analysis\Run\FileSetInspection\RuleSelectorProducerGate;
use Qualimetrix\Analysis\Run\Pipeline\AnalysisPipeline;
use Qualimetrix\Analysis\Run\Preparation\DiscoveryResult;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\PathFactory;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\ClassType;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\LogicalClassPath;
use Qualimetrix\Core\Symbol\MetricSubject;
use Qualimetrix\Core\Symbol\SymbolLevel;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Core\Symbol\SymbolType;
use Qualimetrix\Infrastructure\Ast\CachedFileParser;
use Qualimetrix\Infrastructure\Ast\DocumentedTypeSyntaxFactory;
use Qualimetrix\Infrastructure\Ast\PhpFileParser;
use Qualimetrix\Infrastructure\Cache\CacheConfigurationStore;
use Qualimetrix\Infrastructure\Cache\CacheKeyGenerator;
use Qualimetrix\Infrastructure\Cache\Contract\CacheConfiguration;
use Qualimetrix\Infrastructure\Cache\FileCache;
use Qualimetrix\Infrastructure\Console\Check\CheckCommand;
use Qualimetrix\Infrastructure\Console\Progress\SwitchableProgressReporter;
use Qualimetrix\Infrastructure\Console\RunSetup\Finding\CheckConfigurationResolvers;
use Qualimetrix\Infrastructure\Console\RunSetup\Finding\FindingConfigurationPreparation;
use Qualimetrix\Infrastructure\Console\RunSetup\RuntimeConfigurator;
use Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory;
use Qualimetrix\Infrastructure\Git\Comparison\BlobVersion;
use Qualimetrix\Infrastructure\Parallel\Contract\ParallelConfiguration;
use Qualimetrix\Infrastructure\Parallel\FileProcessingTaskFactory;
use Qualimetrix\Infrastructure\Parallel\Runtime\ParallelConfigurationStore;
use Qualimetrix\Infrastructure\Parallel\Strategy\AmphpParallelStrategy;
use Qualimetrix\Infrastructure\Parallel\Strategy\SequentialStrategy;
use Qualimetrix\Infrastructure\Parallel\Strategy\StrategySelector;
use Qualimetrix\Infrastructure\Parallel\Strategy\WorkerCountDetector;
use Qualimetrix\Infrastructure\Profiler\Contract\ProfileReportInterface;
use Qualimetrix\Infrastructure\Profiler\ProfileSession;
use Qualimetrix\Infrastructure\Rule\ChannelUniverse;
use Qualimetrix\Reporting\GraphProjection\Contract\DependencyGraphProjectionInterface;
use Qualimetrix\Reporting\GraphProjection\Contract\GraphExportFormat;
use Qualimetrix\Reporting\GraphProjection\Contract\GraphProjectionRequest;
use Qualimetrix\Tests\Analysis\Configuration\Support\LayeredDocument;
use Qualimetrix\Tests\Analysis\Evidence\CircularDependency\Support\AdjacencyGraphBuilder;
use Qualimetrix\Tests\Analysis\Finding\Support\ResolvedOptionsFixture;
use Qualimetrix\Tests\Analysis\Run\Support\Pipeline\TestPipelineBuilder;
use ReflectionProperty;
use SplFileInfo;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use WeakReference;

/**
 * Regression guard for three wiring defects AnalysisPipeline once carried, run
 * against the real pipeline rather than a double:
 *
 * 1. the dependency graph never reached AnalysisContext;
 * 2. CircularDependencyDetector was never invoked, so AnalysisContext::$cycles
 *    stayed empty;
 * 3. global collectors' MetricDefinitions were left out of MetricAggregator, so
 *    their metrics never aggregated to namespace or project level.
 *
 * All three are fixed, and these cases are green. They are kept because each
 * defect was a silent one — the pipeline returned a complete-looking result
 * with a piece of it missing — and only an end-to-end run observes that.
 */
#[Group('regression')]
final class AnalysisPipelineIntegrationTest extends TestCase
{
    private ProfileSession $profiler;

    protected function setUp(): void
    {
        $this->profiler = new ProfileSession();
    }

    #[Test]
    public function itObservesOnlyOneNamespaceWithoutChangingOrReusingItsExecution(): void
    {
        $directory = sys_get_temp_dir() . '/qmx-decision-' . bin2hex(random_bytes(8));
        mkdir($directory);
        $root = AbsolutePath::fromString($directory)->canonicalize();
        file_put_contents($directory . '/A.php', '<?php namespace App; class A { public \Other\B $b; } namespace Other; class B {}');
        try {
            $fixture = \Qualimetrix\Tests\Infrastructure\Console\Support\PreparedAnalysis::start($root, [$root], [
                'rules' => ['coupling.ce' => ['namespace' => ['threshold' => 1]]],
            ]);
            $pipeline = $fixture->container()->get(AnalysisPipelineInterface::class);
            self::assertInstanceOf(AnalysisPipelineInterface::class, $pipeline);
            $configuration = $fixture->prepared()->runConfiguration;
            $first = $pipeline->analyze($configuration, explainSubject: 'ns:App')->ruleExecution;
            self::assertNotNull($first);
            self::assertSame('error', $first->decisions['coupling.ce']->evaluation);
            self::assertSame('disabled', $first->decisions['coupling.cbo']->selection['state']);
            $second = $pipeline->analyze($configuration, explainSubject: 'ns:Other')->ruleExecution;
            self::assertNotNull($second);
            self::assertSame('below', $second->decisions['coupling.ce']->evaluation);
            self::assertSame([], $first->merge($second)->decisions);
            $ordinary = $pipeline->analyze($configuration)->ruleExecution;
            self::assertNotNull($ordinary);
            self::assertSame([], $ordinary->decisions);
            self::assertEquals($ordinary->published, $first->published);
        } finally {
            if (isset($fixture)) {
                $fixture->close();
            }
            unlink($directory . '/A.php');
            rmdir($directory);
        }
    }

    #[Test]
    public function itWithdrawsOnlyTheChangedCopyAfterAnEditBetweenCollectionAndInspection(): void
    {
        $directory = sys_get_temp_dir() . '/qmx-version-recheck-' . bin2hex(random_bytes(8));
        mkdir($directory);
        $root = AbsolutePath::fromString($directory)->canonicalize();
        $source = "<?php\n\$a = 1;\n\$b = 2;\necho \$a + \$b;\n";
        $first = $directory . '/First.php';
        file_put_contents($first, $source);
        file_put_contents($directory . '/Second.php', $source);
        try {
            $fixture = \Qualimetrix\Tests\Infrastructure\Console\Support\PreparedAnalysis::start($root, [$root], [
                'only_rules' => ['duplication.clone'],
                'rules' => ['duplication.clone' => ['min_tokens' => 5, 'min_lines' => 2]],
            ]);
            $pipeline = $fixture->container()->get(AnalysisPipelineInterface::class);
            self::assertInstanceOf(AnalysisPipelineInterface::class, $pipeline);
            $stable = new BlobVersion(hash('sha1', 'blob ' . \strlen($source) . "\0" . $source));
            $edited = $this->createMock(SourceVersionInterface::class);
            $edited->method('key')->willReturn($stable->key());
            $edited->expects(self::exactly(2))->method('matches')->willReturnCallback(
                static function (string $bytes) use ($stable, $first, $source): bool {
                    if ($bytes === $source) {
                        file_put_contents($first, str_replace('1;', '3;', $source));
                    }

                    return $stable->matches($bytes);
                },
            );
            $configuration = $fixture->prepared()->runConfiguration;
            $result = $pipeline->analyze($configuration->withSourceVersions(['First.php' => $edited, 'Second.php' => $stable]));
            self::assertSame(['Second.php' => $stable->key()], $result->measured->matchedVersions);
            self::assertSame(2, $result->measured->coverage->analyzedFilesCount());
            self::assertNotEmpty($result->findings());
            self::assertSame([], $pipeline->analyze($configuration)->measured->matchedVersions);
        } finally {
            if (isset($fixture)) {
                $fixture->close();
            }
            self::removeFixtureDirectory($directory);
        }
    }

    #[Test]
    #[TestWith(['analyze'])]
    #[TestWith(['audit'])]
    public function itReleasesCollectionOutputBeforeMeasurementAggregation(string $entryPoint): void
    {
        $state = new class {
            /** @var WeakReference<CollectionPhaseOutput>|null */
            public ?WeakReference $collected = null;
        };
        $root = AbsolutePath::fromString(sys_get_temp_dir());
        $path = RelativePath::fromString('dummy.php');
        $source = DeclarationPath::of(SymbolPath::forClass('Example', 'A'), $path, DeclarationOrdinal::fromRank(0));
        $discovery = self::createStub(ProjectFilesInterface::class);
        $discovery->method('discover')->willReturn(new DiscoveredProjectFiles(
            [new SplFileInfo($root->joinRelative($path)->value())],
            [],
            [],
            [],
            [],
            new ScopeFacts([], [], [], false),
            CandidateSelection::unavailable(1),
        ));
        $orchestrator = self::createStub(CollectionOrchestratorInterface::class);
        $orchestrator->method('collect')->willReturnCallback(static function () use ($state, $path, $source): CollectionPhaseOutput {
            $result = new CollectionPhaseOutput([$path], [], [], dependencies: [Dependency::ofKind(
                $source,
                new LogicalClassPath(SymbolPath::forClass('Example', 'B')),
                DependencyType::New_,
                new Location($path, 1),
            )]);
            $state->collected = WeakReference::create($result);

            return $result;
        });
        $aggregation = self::createStub(\Qualimetrix\Analysis\Evidence\Measurement\Contract\MeasurementAggregationInterface::class);
        $aggregation->method('aggregate')->willReturnCallback(static function ($repository, $graph) use ($state) {
            self::assertNotNull($state->collected, 'the collection phase must have run');
            self::assertNull($state->collected->get(), 'raw collection must not survive into aggregation');
            self::assertCount(1, $graph->getAllDependencies(), 'the graph still owns the measured dependency');

            return new \Qualimetrix\Analysis\Evidence\Measurement\Contract\NamespaceTree([]);
        });
        $factory = self::createStub(\Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricRepositoryFactoryInterface::class);
        $factory->method('create')->willReturn(new InMemoryMetricRepository());
        $execution = self::createStub(RuleExecutionInterface::class);
        $execution->method('allRules')->willReturn([]);
        $execution->method('execute')->willReturn(new RuleExecutionResult([], [], new RuleExclusionStats(), LevelActivity::empty()));
        $computed = self::createStub(ComputedMetricEvaluator::class);
        $computed->method('evaluate')->willReturn(new ComputedMetricEvaluationSummary());
        $configuration = new RuleOptionsRegistry();
        $configuration->replace(ResolvedOptionsFixture::ready(FindingConfiguration::none(), []));
        $pipeline = TestPipelineBuilder::create()
            ->withProjectFiles($discovery)
            ->withCollectionOrchestrator($orchestrator)
            ->withMeasurementAggregation($aggregation)
            ->withRepositoryFactory($factory)
            ->withRuleExecution($execution)
            ->withComputedMetricEvaluation($computed)
            ->withCircularDependencyPreparation(new CircularDependencyAnalysis(new CircularDependencyDetector(), $configuration))
            ->withFileSetInspection($this->emptyFileSetInspection($configuration))
            ->withProfiler($this->profiler)
            ->build();
        $run = self::runConfiguration($root);
        if ($entryPoint === 'analyze') {
            self::assertSame(1, $pipeline->analyze($run)->measured->coverage->analyzedFilesCount());
        } else {
            self::assertSame(1, $pipeline->auditDirectives($run)->coverage->analyzedFilesCount());
        }
    }

    #[Test]
    public function itMapsEveryCollectionFailureKindToItsCoverageFailureKind(): void
    {
        $paths = [
            RelativePath::fromString('parse.php'),
            RelativePath::fromString('unreadable.php'),
            RelativePath::fromString('processing.php'),
        ];
        $failures = [
            FileProcessingResult::failure($paths[0], 'parse error', FileProcessingFailureKind::Parse),
            FileProcessingResult::failure($paths[1], 'read error', FileProcessingFailureKind::UnreadableFile),
            FileProcessingResult::failure($paths[2], 'processing error', FileProcessingFailureKind::Processing),
        ];

        $scope = self::runConfiguration(AbsolutePath::fromString(__DIR__))->projectScope;
        $coverage = (new DiscoveryResult(
            measuredScope: $scope,
            eligiblePaths: $paths,
            publishedByInput: [],
            skippedFailures: [],
            discoveredFiles: self::discoveredPaths($paths),
        ))->coverage(
            analyzedFiles: [],
            collectionFailures: $failures,
            inspectionFailures: [],
        );

        self::assertSame(3, $coverage->failedFilesCount());
        $mapped = [];
        foreach ($coverage->failures as $failure) {
            $mapped[$failure->path->value()] = [$failure->kind, $failure->message];
        }
        ksort($mapped);
        self::assertSame([
            'parse.php' => [AnalysisFailureKind::Parse, 'parse error'],
            'processing.php' => [AnalysisFailureKind::Processing, 'processing error'],
            'unreadable.php' => [AnalysisFailureKind::UnreadableFile, 'read error'],
        ], $mapped);
    }

    #[Test]
    public function itRequiresATerminalStateForEveryOccurrenceOfAnEligiblePath(): void
    {
        $path = RelativePath::fromString('repeated.php');
        $paths = [$path, $path];
        $discovery = new DiscoveryResult(
            measuredScope: self::runConfiguration(AbsolutePath::fromString(__DIR__))->projectScope,
            eligiblePaths: $paths,
            publishedByInput: [__DIR__ . '/repeated.php' => $path],
            skippedFailures: [],
            discoveredFiles: self::discoveredPaths($paths),
        );

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Collection terminal states do not match the discovered analysis paths');
        $discovery->coverage([$path], [], []);
    }

    /** @param list<RelativePath> $paths */
    private static function discoveredPaths(array $paths): DiscoveredProjectFiles
    {
        return new DiscoveredProjectFiles(
            array_map(static fn(RelativePath $path): SplFileInfo => new SplFileInfo(__DIR__ . '/' . $path->value()), $paths),
            [],
            [],
            [],
            [],
            new ScopeFacts([], [], [], false),
            CandidateSelection::unavailable(\count($paths)),
        );
    }

    #[Test]
    public function itKeepsCollectionFailurePrecedenceAndUnfailedSurvivorsWhenInspectionAlsoFails(): void
    {
        $collectedFailure = RelativePath::fromString('collected.php');
        $lateFailure = RelativePath::fromString('late.php');
        $survivor = RelativePath::fromString('survivor.php');

        $scope = self::runConfiguration(AbsolutePath::fromString(__DIR__))->projectScope;
        $paths = [$collectedFailure, $lateFailure, $survivor];
        $coverage = (new DiscoveryResult(
            measuredScope: $scope,
            eligiblePaths: $paths,
            publishedByInput: [],
            skippedFailures: [],
            discoveredFiles: self::discoveredPaths($paths),
        ))->coverage(
            analyzedFiles: [$lateFailure, $survivor],
            collectionFailures: [FileProcessingResult::failure($collectedFailure, 'collection parse', FileProcessingFailureKind::Parse)],
            inspectionFailures: [
                new AnalysisFailure($collectedFailure, AnalysisFailureKind::UnreadableFile, 'later read'),
                new AnalysisFailure($lateFailure, AnalysisFailureKind::UnreadableFile, 'first read'),
                new AnalysisFailure($lateFailure, AnalysisFailureKind::UnreadableFile, 'repeated read'),
            ],
        );

        self::assertSame([$survivor], $coverage->analyzedFiles);
        self::assertSame(2, $coverage->failedFilesCount());
        self::assertSame($collectedFailure, $coverage->failures[0]->path);
        self::assertSame(AnalysisFailureKind::Parse, $coverage->failures[0]->kind);
        self::assertSame('collection parse', $coverage->failures[0]->message);
        self::assertSame($lateFailure, $coverage->failures[1]->path);
        self::assertSame('first read', $coverage->failures[1]->message);
    }

    #[Test]
    #[TestWith(['analyze'])]
    #[TestWith(['audit'])]
    public function itRetainsPublishedSelectedAndSkippedPathsAfterCollectionRemovesTheirParent(string $entryPoint): void
    {
        $fixtureRoot = sys_get_temp_dir() . '/qmx-late-inspection-' . bin2hex(random_bytes(6));
        $lostDirectory = $fixtureRoot . '/lost';
        mkdir($lostDirectory, 0o755, true);
        file_put_contents($lostDirectory . '/Bad.php', '<?php');
        file_put_contents($lostDirectory . '/Skipped.php', '<?php');
        file_put_contents($fixtureRoot . '/Keep.php', '<?php');

        $root = AbsolutePath::fromString($fixtureRoot);
        $state = new class {
            public bool $removeAfterCollection = true;
        };
        $discovery = self::createStub(ProjectFilesInterface::class);
        $discovery->method('discover')->willReturnCallback(
            static fn(): DiscoveredProjectFiles => new DiscoveredProjectFiles(
                [new SplFileInfo($lostDirectory . '/Bad.php'), new SplFileInfo($fixtureRoot . '/Keep.php')],
                [],
                [],
                $state->removeAfterCollection
                        ? [SkippedEntry::nonRegular(AbsolutePath::fromString($lostDirectory . '/Skipped.php'), 'not regular')]
                        : [],
                [],
                new ScopeFacts([], [], [], false),
                CandidateSelection::unavailable($state->removeAfterCollection ? 3 : 2),
            ),
        );
        $orchestrator = self::createStub(CollectionOrchestratorInterface::class);
        $orchestrator->method('collect')->willReturnCallback(
            static function () use ($state, $lostDirectory): CollectionPhaseOutput {
                if ($state->removeAfterCollection) {
                    unlink($lostDirectory . '/Bad.php');
                    unlink($lostDirectory . '/Skipped.php');
                    rmdir($lostDirectory);
                }

                return new CollectionPhaseOutput([
                    RelativePath::fromString('lost/Bad.php'),
                    RelativePath::fromString('Keep.php'),
                ], [], classLikeDeclarations: []);
            },
        );
        $participant = new class implements FileSetInspectionParticipantInterface {
            public bool $fail = true;
            public int $resets = 0;

            public static function participantId(): string
            {
                return 'late-read';
            }

            public static function producerRuleName(): string
            {
                return 'duplication.clone';
            }

            public function resetForRun(): void
            {
                ++$this->resets;
            }

            public function inspect(array $eligibleFiles, AbsolutePath $projectRoot, ?Closure $observeSource = null): void
            {
                if ($this->fail) {
                    throw new FileSetInspectionFailure([[
                        'input' => PathFactory::fromCliArgument($eligibleFiles[0]->getPathname(), $projectRoot),
                        'message' => 'late read failed',
                    ]]);
                }
            }
        };
        $metadata = new RuleMetadata('duplication.clone', CodeDuplicationOptions::class, '', [], false);
        $registry = new RuleOptionsRegistry();
        $registry->replace(ResolvedOptionsFixture::ready(FindingConfiguration::none(), [$metadata]));
        $ruleExecutor = self::createStub(RuleExecutionInterface::class);
        $ruleExecutor->method('allRules')->willReturn([$metadata]);
        $ruleExecutor->method('execute')->willReturn(new RuleExecutionResult(
            [],
            [],
            new RuleExclusionStats(),
            LevelActivity::empty(),
        ));
        $producerGate = new RuleSelectorProducerGate($registry);
        $computed = self::createStub(ComputedMetricEvaluator::class);
        $computed->method('evaluate')->willReturn(new ComputedMetricEvaluationSummary());

        $pipeline = TestPipelineBuilder::create()
            ->withProjectFiles($discovery)
            ->withCollectionOrchestrator($orchestrator)
            ->withRuleExecution($ruleExecutor)
            ->withRuleConfiguration($registry)
            ->withMeasurementAggregation(new MeasurementAggregationService(
                [],
                new CompositeCollector([], new DeclarationRegistrarFactory()),
                $this->profiler,
            ))
            ->withComputedMetricEvaluation($computed)
            ->withCircularDependencyPreparation(new CircularDependencyAnalysis(new CircularDependencyDetector(), $registry))
            ->withFileSetInspection(new FileSetInspectionComposite([$participant], $producerGate, $this->profiler), $producerGate)
            ->withProfiler($this->profiler)
            ->build();

        try {
            $run = self::runConfiguration($root);
            $coverage = $entryPoint === 'analyze'
                ? $pipeline->analyze($run)->measured->coverage
                : $pipeline->auditDirectives($run)->coverage;

            self::assertFalse($coverage->isComplete());
            self::assertSame(['Keep.php'], array_map(static fn(RelativePath $path): string => $path->value(), $coverage->analyzedFiles));
            self::assertSame(2, $coverage->failedFilesCount());
            self::assertSame('lost/Bad.php', $coverage->failures[0]->path->value());
            self::assertSame(AnalysisFailureKind::UnreadableFile, $coverage->failures[0]->kind);
            self::assertSame('late read failed', $coverage->failures[0]->message);
            self::assertSame('lost/Skipped.php', $coverage->failures[1]->path->value());
            self::assertSame(AnalysisFailureKind::NotRegularFile, $coverage->failures[1]->kind);

            mkdir($lostDirectory, 0o755, true);
            file_put_contents($lostDirectory . '/Bad.php', '<?php');
            $state->removeAfterCollection = false;
            $participant->fail = false;
            $nextCoverage = $entryPoint === 'analyze'
                ? $pipeline->analyze($run)->measured->coverage
                : $pipeline->auditDirectives($run)->coverage;

            self::assertTrue($nextCoverage->isComplete());
            self::assertSame(2, $nextCoverage->analyzedFilesCount());
            self::assertSame(2, $participant->resets);
        } finally {
            self::removeFixtureDirectory($fixtureRoot);
        }
    }

    /**
     * Bug: AnalysisPipeline builds a DependencyGraph ($graph) but never passes it
     * to AnalysisContext. Line 127:
     *   $context = new AnalysisContext($repository, $this->configurationProvider->getRuleOptions());
     * Missing: $dependencyGraph parameter.
     *
     * This test uses a spy rule that captures the AnalysisContext and asserts
     * that dependencyGraph is not null when dependencies exist.
     */
    #[Test]
    public function itPassesTheDependencyGraphToAnalysisContext(): void
    {
        // Arrange: create dependencies between two classes
        $dependencies = [
            Dependency::ofKind(
                DeclarationPath::of(SymbolPath::fromClassFqn('App\Service\OrderService'), RelativePath::fromString('tmp/OrderService.php'), DeclarationOrdinal::fromRank(0)),
                new LogicalClassPath(SymbolPath::fromClassFqn('App\Repository\OrderRepository')),
                DependencyType::New_,
                new Location(RelativePath::fromString('tmp/OrderService.php'), 10),
            ),
        ];

        // Spy rule that captures the context
        $capturedContext = null;
        $spyRule = self::createStub(RuleInterface::class);
        $spyRule->method('getName')->willReturn('test.spy');
        $spyRule->method('analyze')->willReturnCallback(
            function (AnalysisContext $context) use (&$capturedContext): array {
                $capturedContext = $context;

                return [];
            },
        );

        $registry = new RuleOptionsRegistry();
        $metadata = new RuleMetadata('test.spy', \Qualimetrix\Analysis\Evidence\CodeSmell\CodeSmellOptions::class, '', [], false);
        $configuration = FindingConfiguration::none();
        $registry->replace(ResolvedOptionsFixture::ready($configuration, [$metadata]));
        $ruleExecutor = ResolvedOptionsFixture::executionFromLookups([['metadata' => $metadata, 'create' => static fn(): RuleInterface => $spyRule]], $this->profiler, $registry);

        $pipeline = $this->createPipelineWithDependencies(
            $dependencies,
            $ruleExecutor,
        );

        // Act
        $pipeline->analyze(self::runConfiguration(AbsolutePath::fromString(sys_get_temp_dir())));

        // Assert: the rule should have received a non-null dependency graph
        self::assertNotNull($capturedContext, 'Rule should have been executed');
        self::assertNotNull(
            $capturedContext->dependencyGraph,
            'AnalysisContext should contain the dependency graph built from collected dependencies. '
            . 'Currently AnalysisPipeline creates AnalysisContext without $dependencyGraph parameter.',
        );
        self::assertInstanceOf(DependencyGraphInterface::class, $capturedContext->dependencyGraph); // @phpstan-ignore staticMethod.alreadyNarrowedType
    }

    #[Test]
    public function itProducesCircularDependencyFindingsForActualCycles(): void
    {
        // Arrange: A circular dependency A -> B -> A
        $dependencies = [
            Dependency::ofKind(
                DeclarationPath::of(SymbolPath::fromClassFqn('Fixtures\CircularDeps\ServiceA'), RelativePath::fromString('tmp/ServiceA.php'), DeclarationOrdinal::fromRank(0)),
                new LogicalClassPath(SymbolPath::fromClassFqn('Fixtures\CircularDeps\ServiceB')),
                DependencyType::New_,
                new Location(RelativePath::fromString('tmp/ServiceA.php'), 10),
            ),
            Dependency::ofKind(
                DeclarationPath::of(SymbolPath::fromClassFqn('Fixtures\CircularDeps\ServiceB'), RelativePath::fromString('tmp/ServiceB.php'), DeclarationOrdinal::fromRank(0)),
                new LogicalClassPath(SymbolPath::fromClassFqn('Fixtures\CircularDeps\ServiceA')),
                DependencyType::New_,
                new Location(RelativePath::fromString('tmp/ServiceB.php'), 10),
            ),
        ];

        // Verify the detector itself works (sanity check)
        $graphBuilder = AdjacencyGraphBuilder::builder();
        $graph = $graphBuilder->build(
            $dependencies,
            array_map(static fn(Dependency $dependency): ClassLikeDeclaration => ClassLikeDeclaration::of(
                $dependency->source,
                ClassType::Class_,
                false,
                false,
            ), $dependencies),
        )->graph;
        $detector = new CircularDependencyDetector();
        $cycles = $detector->detect($graph);
        self::assertNotEmpty($cycles, 'Sanity check: CircularDependencyDetector should find cycles');

        // Now run via the full pipeline with CircularDependencyRule.
        $registry = new RuleOptionsRegistry();
        $analysis = new CircularDependencyAnalysis($detector, $registry);
        $rule = new CircularDependencyRule(new CircularDependencyOptions(enabled: true), $analysis);
        $lookup = ResolvedOptionsFixture::lookup($rule);
        $configuration = FindingConfiguration::none();
        $channels = CircularDependencyRule::channelDeclarations();
        $universe = new ChannelUniverse(
            $channels,
            [CircularDependencyRule::NAME => array_keys($channels)],
            [CircularDependencyRule::NAME => false],
            new ResolvedComputedMetricDefinitions([]),
            ...ResolvedOptionsFixture::unusedReachPorts(),
        );
        $registry->replace(ResolvedOptionsFixture::ready($configuration, [$lookup['metadata']], channels: $universe));
        $ruleExecutor = ResolvedOptionsFixture::executionFromLookups([$lookup], $this->profiler, $registry);

        // Pre-populate the repository with the classes so CouplingCollector can find them
        $repository = new InMemoryMetricRepository();
        $repository->addSubject(
            MetricSubject::declaration(DeclarationPath::of(SymbolPath::forClass('Fixtures\CircularDeps', 'ServiceA'), RelativePath::fromString('tmp/ServiceA.php'), DeclarationOrdinal::fromRank(0))),
            new MetricBag(),
            RelativePath::fromString('tmp/ServiceA.php'),
            1,
        );
        $repository->addSubject(
            MetricSubject::declaration(DeclarationPath::of(SymbolPath::forClass('Fixtures\CircularDeps', 'ServiceB'), RelativePath::fromString('tmp/ServiceB.php'), DeclarationOrdinal::fromRank(0))),
            new MetricBag(),
            RelativePath::fromString('tmp/ServiceB.php'),
            1,
        );

        $pipeline = $this->createPipelineWithDependencies(
            $dependencies,
            $ruleExecutor,
            $repository,
            $analysis,
        );

        // Act
        $result = $pipeline->analyze(self::runConfiguration(AbsolutePath::fromString(sys_get_temp_dir())));

        self::assertCount(1, self::findingsNamed($result->findings(), CircularDependencyRule::NAME));
        self::assertCount(2, self::findingsNamed($result->findings(), SiteFinding::CHANNEL));
    }

    #[Test]
    public function itResetsArchitectureAndCircularStateIndependentlyAcrossCompiledContainerRuns(): void
    {
        $fixtureRoot = sys_get_temp_dir() . '/qmx-run-reset-sequential-' . bin2hex(random_bytes(6));
        $cyclicRoot = $fixtureRoot . '/cyclic';
        $cleanRoot = $fixtureRoot . '/clean';
        mkdir($cyclicRoot, 0o755, true);
        mkdir($cleanRoot, 0o755, true);
        file_put_contents(
            $cyclicRoot . '/Controller.php',
            "<?php\nnamespace RunResetFixture\\First\\Controller;\nfinal class A { public function __construct(private readonly \\RunResetFixture\\First\\Repository\\B \$b) {} }\n",
        );
        file_put_contents(
            $cyclicRoot . '/Repository.php',
            "<?php\nnamespace RunResetFixture\\First\\Repository;\nfinal class B { public function __construct(private readonly \\RunResetFixture\\First\\Controller\\A \$a) {} }\n",
        );
        file_put_contents(
            $cleanRoot . '/Independent.php',
            "<?php\nnamespace RunResetFixture\\Second;\nfinal class Independent {}\n",
        );

        $container = (new ContainerFactory())->create();
        $runtimeConfigurator = $container->get(RuntimeConfigurator::class);
        $pipeline = $container->get(AnalysisPipelineInterface::class);
        $checkCommand = $container->get(CheckCommand::class);
        $profileReport = $container->get(ProfileReportInterface::class);
        $ruleConfiguration = $container->get(RuleConfigurationInterface::class);
        self::assertInstanceOf(RuntimeConfigurator::class, $runtimeConfigurator);
        self::assertInstanceOf(AnalysisPipelineInterface::class, $pipeline);
        self::assertInstanceOf(CheckCommand::class, $checkCommand);
        self::assertInstanceOf(ProfileReportInterface::class, $profileReport);
        self::assertInstanceOf(RuleConfigurationInterface::class, $ruleConfiguration);
        $ruleInputValidator = (new ReflectionProperty(CheckConfigurationResolvers::class, 'findingConfigurationPreparation'))->getValue((new ReflectionProperty(CheckCommand::class, 'configurationResolvers'))->getValue($checkCommand));
        self::assertInstanceOf(FindingConfigurationPreparation::class, $ruleInputValidator);

        $configurationPipeline = $container->get(ConfigurationPipelineInterface::class);
        self::assertInstanceOf(ConfigurationPipelineInterface::class, $configurationPipeline);
        $pipelineSections = LayeredDocument::sectionsOf($configurationPipeline);
        $architectureValues = [
            'layers' => [
                ['name' => 'controller', 'patterns' => ['RunResetFixture\\First\\Controller\\**']],
                ['name' => 'repository', 'patterns' => ['RunResetFixture\\First\\Repository\\**']],
            ],
            'allow' => ['controller' => [], 'repository' => []],
            'coverage' => 'ignore',
        ];
        $architectureDocument = LayeredDocument::of([[
            'source' => 'test',
            'values' => ['architecture' => $architectureValues],
        ]], AbsolutePath::fromString($fixtureRoot), ...$pipelineSections);

        /**
         * @return array{\Qualimetrix\Analysis\Run\Contract\Pipeline\AnalysisResult, array<string, array{total: float, count: int, unstopped: int}>}
         */
        $run = static function (
            string $path,
            ConfigurationDocument $document,
            string ...$disabledRules,
        ) use ($fixtureRoot, $runtimeConfigurator, $pipeline, $checkCommand, $profileReport, $ruleInputValidator, $pipelineSections, $architectureValues): array {
            $runtimeConfigurator->resetRunState();
            $input = new ArrayInput(['--profile' => true], $checkCommand->getDefinition());
            $projectRoot = AbsolutePath::fromString($fixtureRoot);
            if ($disabledRules !== []) {
                $values = ['disabled_rules' => array_values($disabledRules)];
                if ($document->resolved()->get('architecture') !== null) {
                    $values['architecture'] = $architectureValues;
                }
                $document = LayeredDocument::of([['source' => 'test', 'values' => $values]], $projectRoot, ...$pipelineSections);
            }
            $findingConfiguration = $ruleInputValidator->resolve($document);
            $runtimeConfigurator->configure($document, new \Qualimetrix\Infrastructure\Console\RunSetup\Execution\ResolvedRunConfiguration(self::runConfigurationFor($document), new CacheConfiguration(PathFactory::fromCliArgument('.qmx-cache', $projectRoot), true), new ParallelConfiguration(), static fn(): ?string => null), $findingConfiguration, $input, new BufferedOutput());
            $result = $pipeline->analyze(new RunConfiguration(
                pathExcludes: [],
                projectRoot: AbsolutePath::fromString($fixtureRoot),
                generatedFilePolicy: GeneratedFilePolicy::Include,
                projectScope: new \Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeMeasurement(universe: new \Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeUniverse(projectRoot: AbsolutePath::fromString($fixtureRoot), pathsAuthored: true, denominator: [], prunedTargets: [], reasons: [], namespaceMapUsable: true, pathResolutions: [], manifestFacts: (new \Qualimetrix\Infrastructure\Composer\ComposerManifestReader())->read(AbsolutePath::fromString($fixtureRoot))), paths: [AbsolutePath::fromString($path)], scopeState: \Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeState::Covered, uncoveredRoots: []),
                authoredPathExcludes: [],
                autoloadDevPolicy: \Qualimetrix\Analysis\Run\Contract\Configuration\AutoloadDevPolicy::Exclude,
            ));

            return [$result, $profileReport->summary()->spans];
        };

        try {
            [$first] = $run($cyclicRoot, $architectureDocument);
            self::assertNotEmpty(self::findingsNamed($first->findings(), LayerViolationRule::NAME));
            self::assertNotEmpty(self::findingsNamed($first->findings(), CircularDependencyRule::NAME));

            [$second] = $run($cleanRoot, LayeredDocument::of([], AbsolutePath::fromString($fixtureRoot), ...$pipelineSections));
            self::assertSame([], self::findingsNamed($second->findings(), LayerViolationRule::NAME));
            self::assertSame([], self::findingsNamed($second->findings(), CircularDependencyRule::NAME));

            [$withoutCycles, $cycleDisabledSpans] = $run(
                $cyclicRoot,
                $architectureDocument,
                CircularDependencyRule::NAME,
            );
            self::assertNotEmpty(self::findingsNamed($withoutCycles->findings(), LayerViolationRule::NAME));
            self::assertSame([], self::findingsNamed($withoutCycles->findings(), CircularDependencyRule::NAME));
            self::assertArrayHasKey('architecture-prepare', $cycleDisabledSpans);
            self::assertArrayNotHasKey('cycles', $cycleDisabledSpans);

            // Both producers of the layer policy, because the span is skipped
            // only when nothing that reads the policy is selected — see
            // ArchitectureChannels::PRODUCERS.
            [$withoutLayers, $architectureDisabledSpans] = $run(
                $cyclicRoot,
                $architectureDocument,
                ...ArchitectureChannels::PRODUCERS,
            );
            self::assertSame([], self::findingsNamed($withoutLayers->findings(), LayerViolationRule::NAME));
            self::assertNotEmpty(self::findingsNamed($withoutLayers->findings(), CircularDependencyRule::NAME));
            self::assertArrayNotHasKey('architecture-prepare', $architectureDisabledSpans);
            self::assertArrayHasKey('cycles', $architectureDisabledSpans);
        } finally {
            self::removeFixtureDirectory($fixtureRoot);
        }
    }

    /**
     * Bug: MetricAggregator only collects MetricDefinitions from MetricCollectorInterface
     * (regular per-file collectors), NOT from GlobalContextCollectorInterface.
     *
     * CouplingCollector (a GlobalContextCollectorInterface) defines aggregation strategies
     * for cbo (Sum, Average, Max at namespace level), but these definitions are never
     * passed to the aggregator. So cbo.sum, cbo.avg, cbo.max are never computed
     * at namespace level.
     *
     * This test verifies that global collector metrics are aggregated to namespace level.
     */
    #[Test]
    public function itAggregatesGlobalCollectorMetricsToNamespaceLevel(): void
    {
        // Arrange: two classes in the same namespace with cross-namespace dependencies
        $dependencies = [
            Dependency::ofKind(
                DeclarationPath::of(SymbolPath::fromClassFqn('App\Service\OrderService'), RelativePath::fromString('tmp/OrderService.php'), DeclarationOrdinal::fromRank(0)),
                new LogicalClassPath(SymbolPath::fromClassFqn('App\Repository\OrderRepository')),
                DependencyType::New_,
                new Location(RelativePath::fromString('tmp/OrderService.php'), 10),
            ),
            Dependency::ofKind(
                DeclarationPath::of(SymbolPath::fromClassFqn('App\Service\PaymentService'), RelativePath::fromString('tmp/PaymentService.php'), DeclarationOrdinal::fromRank(0)),
                new LogicalClassPath(SymbolPath::fromClassFqn('App\Repository\PaymentRepository')),
                DependencyType::New_,
                new Location(RelativePath::fromString('tmp/PaymentService.php'), 10),
            ),
        ];

        // Pre-populate repository with classes (so CouplingCollector finds them)
        $repository = new InMemoryMetricRepository((new CouplingCollector(new CouplingAnalysis()))->getMetricDefinitions());
        $repository->addSubject(
            MetricSubject::declaration(DeclarationPath::of(SymbolPath::forClass('App\Service', 'OrderService'), RelativePath::fromString('tmp/OrderService.php'), DeclarationOrdinal::fromRank(0))),
            new MetricBag(),
            RelativePath::fromString('tmp/OrderService.php'),
            1,
        );
        $repository->addSubject(
            MetricSubject::declaration(DeclarationPath::of(SymbolPath::forClass('App\Service', 'PaymentService'), RelativePath::fromString('tmp/PaymentService.php'), DeclarationOrdinal::fromRank(0))),
            new MetricBag(),
            RelativePath::fromString('tmp/PaymentService.php'),
            1,
        );
        // Ensure namespace symbol exists
        $repository->add(
            SymbolPath::forNamespace('App\Service'),
            new MetricBag(),
            null,
            null,
        );

        // Create the real CouplingCollector as a global collector
        $couplingCollector = new CouplingCollector(new CouplingAnalysis());

        // CompositeCollector has no per-file collectors for this test.
        $compositeCollector = new CompositeCollector([], new DeclarationRegistrarFactory());
        $globalCollectorRunner = new MeasurementAggregationService([$couplingCollector], $compositeCollector, $this->profiler);

        $ruleExecutor = self::createStub(\Qualimetrix\Analysis\Finding\Contract\RuleExecutionInterface::class);
        $ruleExecutor->method('execute')->willReturn(new \Qualimetrix\Analysis\Finding\Contract\RuleExecutionResult(
            [],
            [],
            new \Qualimetrix\Analysis\Finding\Contract\RuleExclusionStats(),
            \Qualimetrix\Analysis\Finding\Contract\Channel\LevelActivity::empty(),
        ));

        $pipeline = $this->createPipelineWithGlobalCollectors(
            $dependencies,
            $ruleExecutor,
            $globalCollectorRunner,
            $compositeCollector,
            $repository,
        );

        // Act
        $result = $pipeline->analyze(self::runConfiguration(AbsolutePath::fromString(sys_get_temp_dir())));

        // Verify class-level CBO was computed (sanity check)
        $orderServiceBag = $result->measured->repository->getSubject(
            MetricSubject::declaration(DeclarationPath::of(SymbolPath::forClass('App\Service', 'OrderService'), RelativePath::fromString('tmp/OrderService.php'), DeclarationOrdinal::fromRank(0))),
        );
        self::assertNotNull(
            $orderServiceBag->get('coupling.cbo'),
            'Sanity check: class-level CBO should be computed by CouplingCollector',
        );

        // Now check namespace-level aggregated CBO
        $namespaceBag = $result->measured->repository->get(SymbolPath::forNamespace('App\Service'));

        // The CouplingCollector defines cbo aggregation at namespace level
        // with Sum, Average, Max strategies. These should produce cbo.sum, cbo.avg, cbo.max.
        $cboSum = $namespaceBag->get('coupling.cbo.sum');
        $cboAvg = $namespaceBag->get('coupling.cbo.avg');
        $cboMax = $namespaceBag->get('coupling.cbo.max');

        self::assertNotNull(
            $cboSum,
            'Namespace-level cbo.sum should be aggregated from class-level CBO metrics. '
            . 'Currently MetricAggregator only collects definitions from MetricCollectorInterface, '
            . 'not from GlobalContextCollectorInterface, so global collector metrics are never aggregated.',
        );
        self::assertNotNull($cboAvg, 'Namespace-level cbo.avg should exist');
        self::assertNotNull($cboMax, 'Namespace-level cbo.max should exist');
    }

    #[Test]
    public function itBuildsEquivalentOrderedDependencyGraphsSequentiallyAndInParallel(): void
    {
        $fixtureRoot = AbsolutePath::fromString(\dirname(__DIR__, 2) . '/Fixtures/CouplingProject')->canonicalize();
        $fixtureFiles = [
            'Core/AbstractEntity.php',
            'Core/EntityInterface.php',
            'Service/OrderService.php',
            'Service/UserService.php',
            'Domain/Order.php',
            'Domain/User.php',
            'Isolated/StandaloneClass.php',
        ];
        $files = array_map(
            static fn(string $file): SplFileInfo => new SplFileInfo($fixtureRoot->value() . '/' . $file),
            $fixtureFiles,
        );
        $universe = array_map(
            static fn(string $fqn): ClassLikeDeclaration => ClassLikeDeclaration::of(
                DeclarationPath::of(
                    SymbolPath::fromClassFqn($fqn),
                    RelativePath::fromString('fixture.php'),
                    DeclarationOrdinal::fromRank(0),
                ),
                ClassType::Class_,
                false,
                false,
            ),
            [
                'Fixtures\\CouplingProject\\Core\\AbstractEntity',
                'Fixtures\\CouplingProject\\Core\\EntityInterface',
                'Fixtures\\CouplingProject\\Service\\OrderService',
                'Fixtures\\CouplingProject\\Service\\UserService',
                'Fixtures\\CouplingProject\\Domain\\Order',
                'Fixtures\\CouplingProject\\Domain\\User',
                'Fixtures\\CouplingProject\\Isolated\\StandaloneClass',
            ],
        );

        $sequential = self::collectThroughProductionStrategy($files, $fixtureRoot, 0);
        $parallel = self::collectThroughProductionStrategy($files, $fixtureRoot, 2);

        self::assertSame(SequentialStrategy::class, $sequential['strategy']);
        self::assertSame(\count($files), $sequential['mainProcessCalls']);
        self::assertSame(AmphpParallelStrategy::class, $parallel['strategy']);
        self::assertSame(0, $parallel['mainProcessCalls'], 'Parallel collection must not execute the main-process fallback processor');
        self::assertTrue($parallel['workerStarted'], 'Amp worker-start evidence must prove the transport path was reached');
        self::assertNotEmpty($parallel['dependencies'], 'Worker results must survive Amp serialization and deserialization');
        self::assertSame(
            array_map(self::dependencyFields(...), $sequential['dependencies']),
            array_map(self::dependencyFields(...), $parallel['dependencies']),
            'Amp transport must preserve ordered dependency source, target, type, and location fields',
        );

        $container = (new ContainerFactory())->create();
        $builder = $container->get(DependencyGraphBuilderInterface::class);
        self::assertInstanceOf(DependencyGraphBuilderInterface::class, $builder);
        $sequentialGraph = $builder->build($sequential['dependencies'], $universe)->graph;
        $parallelGraph = $builder->build($parallel['dependencies'], $universe)->graph;

        $isolatedClass = SymbolPath::fromClassFqn('Fixtures\\CouplingProject\\Isolated\\StandaloneClass');
        self::assertSame([], $sequentialGraph->getClassDependencies($isolatedClass));
        self::assertSame([], $sequentialGraph->getClassDependents($isolatedClass));
        self::assertSame(0, $sequentialGraph->getClassCe($isolatedClass));
        self::assertSame(0, $sequentialGraph->getClassCa($isolatedClass));
        $ancestorNamespace = SymbolPath::forNamespace('Fixtures\\CouplingProject');
        self::assertContains(
            $ancestorNamespace->toCanonical(),
            array_map(static fn(SymbolPath $namespace): string => $namespace->toCanonical(), $sequentialGraph->getAllNamespaces()),
        );
        self::assertSame(0, $sequentialGraph->getNamespaceCe($ancestorNamespace));
        self::assertSame(0, $sequentialGraph->getNamespaceCa($ancestorNamespace));

        self::assertSame(
            self::dependencyProjection($sequentialGraph),
            self::dependencyProjection($parallelGraph),
        );
        self::assertSame(
            self::graphProjection($sequentialGraph),
            self::graphProjection($parallelGraph),
        );

        $projector = $container->get(DependencyGraphProjectionInterface::class);
        self::assertInstanceOf(DependencyGraphProjectionInterface::class, $projector);
        self::assertSame(
            $projector->project($sequentialGraph, new GraphProjectionRequest(format: GraphExportFormat::Dot)),
            $projector->project($parallelGraph, new GraphProjectionRequest(format: GraphExportFormat::Dot)),
        );

        /** @var array{meta: array{timestamp: string}, statistics: array<string, int>, nodes: list<array<string, string>>, edges: list<array<string, mixed>>} $sequentialJson */
        $sequentialJson = json_decode(
            $projector->project($sequentialGraph, new GraphProjectionRequest(format: GraphExportFormat::Json)),
            true,
            flags: \JSON_THROW_ON_ERROR,
        );
        /** @var array{meta: array{timestamp: string}, statistics: array<string, int>, nodes: list<array<string, string>>, edges: list<array<string, mixed>>} $parallelJson */
        $parallelJson = json_decode(
            $projector->project($parallelGraph, new GraphProjectionRequest(format: GraphExportFormat::Json)),
            true,
            flags: \JSON_THROW_ON_ERROR,
        );
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/', $sequentialJson['meta']['timestamp']);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/', $parallelJson['meta']['timestamp']);
        unset($sequentialJson['meta']['timestamp'], $parallelJson['meta']['timestamp']);
        self::assertSame($sequentialJson, $parallelJson);
    }

    #[Test]
    public function itProducesIdenticalDependenciesSequentiallyAndThroughARealAmpWorkerRoundTrip(): void
    {
        $fixtureRoot = AbsolutePath::fromString(\dirname(__DIR__, 2) . '/Fixtures/CouplingProject')->canonicalize();
        $files = array_map(
            static fn(string $path): SplFileInfo => new SplFileInfo($fixtureRoot->value() . '/' . $path),
            [
                'Core/AbstractEntity.php',
                'Service/OrderService.php',
                'Domain/Order.php',
            ],
        );

        $sequential = self::collectThroughProductionStrategy($files, $fixtureRoot, 0);
        $parallel = self::collectThroughProductionStrategy($files, $fixtureRoot, 2);

        self::assertSame(SequentialStrategy::class, $sequential['strategy']);
        self::assertSame(AmphpParallelStrategy::class, $parallel['strategy']);
        self::assertTrue($parallel['workerStarted']);
        self::assertNotEmpty($parallel['dependencies']);
        self::assertSame(
            array_map(self::dependencyFields(...), $sequential['dependencies']),
            array_map(self::dependencyFields(...), $parallel['dependencies']),
        );
    }

    #[Test]
    public function itPreservesInlineControlsAcrossARealParallelWorkerRoundTrip(): void
    {
        $fixtureRootPath = sys_get_temp_dir() . '/qmx-inline-worker-' . bin2hex(random_bytes(6));
        mkdir($fixtureRootPath, 0o755, true);
        $fixturePath = $fixtureRootPath . '/Controlled.php';
        file_put_contents($fixturePath, <<<'PHP'
<?php

namespace InlineWorkerFixture;

/**
 * @qmx-ignore complexity.ccn Worker transport parity.
 * @qmx-threshold complexity.ccn warning=15 error=25
 * @qmx-threshold unknown.rule invalid
 */
final class Controlled
{
    /** @qmx-ignore code-smell.unused-private -- Member line transport. */
    private const FLAG = true;

    /**
     * @qmx-threshold complexity.ccn warning=25 error=15
     */
    public function run(): void {}

    #[\Deprecated]
    /** @qmx-ignore complexity.ccn -- written after the attribute */
    public function afterAttribute(): void {}
}
PHP);

        try {
            $fixtureRoot = AbsolutePath::fromString($fixtureRootPath)->canonicalize();
            $files = [new SplFileInfo($fixturePath)];
            $sequential = self::collectThroughProductionStrategy($files, $fixtureRoot, 0);

            self::assertSame(SequentialStrategy::class, $sequential['strategy']);
            self::assertNotEmpty($sequential['suppressions']);
            self::assertContains(21, array_map(
                static fn($suppression): int => $suppression->line,
                array_merge(...array_values($sequential['suppressions'])),
            ), 'the directive written after the attribute is read before the worker round trip is compared');

            $memberSuppressions = array_values(array_filter(
                array_merge(...array_values($sequential['suppressions'])),
                static fn(Suppression $suppression): bool => $suppression->rule === 'code-smell.unused-private',
            ));
            self::assertCount(1, $memberSuppressions);
            self::assertSame(12, $memberSuppressions[0]->line);
            self::assertNotNull($memberSuppressions[0]->binding);
            self::assertSame(ControlScope::Class_, $memberSuppressions[0]->binding->controlScope);
            self::assertSame('lines:13:13', $memberSuppressions[0]->binding->reach->key());

            $complexityOverrides = array_values(array_filter(
                array_merge(...array_values($sequential['thresholdOverrides'])),
                static fn(ThresholdOverride $override): bool => $override->rulePattern === ComplexityRule::NAME
                    && $override->subject->toSymbolPath()->getType() === SymbolType::Class_,
            ));
            self::assertCount(1, $complexityOverrides);
            self::assertSame(15, $complexityOverrides[0]->warning);
            self::assertSame(25, $complexityOverrides[0]->error);
            self::assertSame(ControlScope::Class_, $complexityOverrides[0]->controlScope);

            $complexityDiagnostics = array_values(array_filter(
                array_merge(...array_values($sequential['thresholdDiagnostics'])),
                static fn(ThresholdDiagnostic $diagnostic): bool => $diagnostic->rulePattern === ComplexityRule::NAME,
            ));
            self::assertCount(1, $complexityDiagnostics);
            self::assertSame(16, $complexityDiagnostics[0]->line);
            self::assertSame('warning_exceeds_error', $complexityDiagnostics[0]->code);
            self::assertNotEmpty($sequential['thresholdDiagnostics']);

            $parallel = self::collectThroughProductionStrategy($files, $fixtureRoot, 2);
            self::assertSame(AmphpParallelStrategy::class, $parallel['strategy']);
            self::assertTrue($parallel['workerStarted']);
            self::assertEquals($sequential['suppressions'], $parallel['suppressions']);
            self::assertEquals($sequential['thresholdOverrides'], $parallel['thresholdOverrides']);
            self::assertEquals($sequential['thresholdDiagnostics'], $parallel['thresholdDiagnostics']);
        } finally {
            self::removeFixtureDirectory($fixtureRootPath);
        }
    }

    /**
     * The AST cache stores what php-parser produced, and php-parser attaches
     * no node to a comment written between a declaration's attributes and the
     * declaration. What a cached AST cannot carry the source must, so a cache
     * hit has to read the same directives as a fresh parse of the same file.
     */
    #[Test]
    public function itReadsTheSameInlineControlsFromACachedAstAsFromAFreshParse(): void
    {
        $fixtureRootPath = sys_get_temp_dir() . '/qmx-inline-cache-' . bin2hex(random_bytes(6));
        mkdir($fixtureRootPath, 0o755, true);
        $fixturePath = $fixtureRootPath . '/Controlled.php';
        file_put_contents($fixturePath, <<<'PHP'
<?php

namespace InlineCacheFixture;

final class Controlled
{
    #[\Deprecated]
    /** @qmx-ignore complexity.ccn -- written after the attribute */
    public function afterAttribute(): void {}

    #[\Deprecated]
    /** @qmx-ignorr complexity.ccn -- misspelled after the attribute */
    public function misspelled(): void {}
}
PHP);

        try {
            $root = AbsolutePath::fromString((string) realpath($fixtureRootPath));
            $inner = new class implements \Qualimetrix\Core\Ast\FileParserInterface {
                public int $parsed = 0;

                private PhpFileParser $parser;

                public function __construct()
                {
                    $this->parser = new PhpFileParser();
                }

                public function parseContent(SplFileInfo $file, string $content): array
                {
                    ++$this->parsed;

                    return $this->parser->parseContent($file, $content);
                }
            };
            $cacheStore = new CacheConfigurationStore();
            $cacheStore->replace(new CacheConfiguration($root->joinRelative(RelativePath::fromString('.qmx-cache')), true));
            $cachedParser = new CachedFileParser(
                $inner,
                new FileCache($root->joinRelative(RelativePath::fromString('.qmx-cache'))),
                new CacheKeyGenerator(),
                $cacheStore,
            );

            $fresh = self::processWith(new PhpFileParser(), $root, $fixturePath);
            $bytes = file_get_contents($fixturePath);
            self::assertNotFalse($bytes);
            $version = $this->createMock(SourceVersionInterface::class);
            $version->expects(self::exactly(2))->method('matches')->with($bytes)->willReturn(true);
            $version->method('key')->willReturn('cached');
            $miss = self::processWith($cachedParser, $root, $fixturePath, $version);
            $hit = self::processWith($cachedParser, $root, $fixturePath, $version);

            self::assertSame('cached', $miss->matchedVersion?->key);
            self::assertSame('cached', $hit->matchedVersion?->key);
            self::assertSame(hash('sha256', $bytes), $miss->observation?->proof?->sha256);
            self::assertEquals($miss->observation->proof, $hit->observation?->proof);
            self::assertNull($fresh->observation);
            self::assertNull($fresh->matchedVersion);
            self::assertSame(1, $inner->parsed, 'the second cached run must not parse');
            self::assertSame(
                ['8:bound', '8:bound', '12:refused'],
                array_map(
                    static fn($suppression): string => $suppression->line . ':' . ($suppression->refusal === null ? 'bound' : 'refused'),
                    $fresh->suppressions(),
                ),
            );
            self::assertNotSame(
                $fresh->suppressions()[0]->binding?->subject->toCanonical(),
                $fresh->suppressions()[1]->binding?->subject->toCanonical(),
            );
            self::assertEquals($fresh->suppressions(), $miss->suppressions());
            self::assertEquals($fresh->suppressions(), $hit->suppressions());
        } finally {
            self::removeFixtureDirectory($fixtureRootPath);
        }
    }

    private static function processWith(
        \Qualimetrix\Core\Ast\FileParserInterface $parser,
        AbsolutePath $root,
        string $path,
        ?SourceVersionInterface $version = null,
    ): \Qualimetrix\Analysis\Run\Contract\Collection\FileProcessingResult {
        $processor = new FileProcessor(
            $parser,
            new CompositeCollector([new CyclomaticComplexityCollector()], new DeclarationRegistrarFactory()),
            new SourceControlExtractor(),
        );
        $processor->setProjectRoot($root);

        $file = new SplFileInfo($path);
        $request = $version === null ? null : new SourceRequest($version, SourceReader::capture(random_bytes(16), 0, $file, $root));

        return $processor->process($file, $request);
    }

    /**
     * Creates a pipeline with mocked discovery and collection that returns the given dependencies.
     */
    /**
     * @param list<\Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency> $dependencies
     */
    private function createPipelineWithDependencies(
        array $dependencies,
        \Qualimetrix\Analysis\Finding\Contract\RuleExecutionInterface $ruleExecutor,
        ?InMemoryMetricRepository $existingRepository = null,
        ?CircularDependencyAnalysis $circularDependencyAnalysis = null,
    ): AnalysisPipeline {
        $discovery = self::createStub(ProjectFilesInterface::class);
        $discovery->method('discover')->willReturn(new DiscoveredProjectFiles(
            [new SplFileInfo(sys_get_temp_dir() . '/dummy.php')],
            [],
            [],
            [],
            [],
            new ScopeFacts([], [], [], false),
            CandidateSelection::unavailable(1),
        ));

        $orchestrator = self::createStub(CollectionOrchestratorInterface::class);
        $orchestrator->method('collect')->willReturnCallback(
            function (array $files, $repository) use ($dependencies, $existingRepository): CollectionPhaseOutput {
                // If we have a pre-populated repository, copy its data
                if ($existingRepository !== null) {
                    foreach ($existingRepository->allClassDeclarations() as $info) {
                        $subject = $info->subject ?? throw new LogicException('Class declaration requires an exact subject');
                        $bag = $existingRepository->getSubject($subject);
                        $repository->addSubject($subject, $bag, $info->file, $info->line);
                    }
                }

                return new CollectionPhaseOutput([
                    RelativePath::fromString('dummy.php'),
                ], [], [], dependencies: $dependencies);
            },
        );

        $fileCollector = new CompositeCollector([], new DeclarationRegistrarFactory());

        $configuration = new RuleOptionsRegistry();
        $configuration->replace(ResolvedOptionsFixture::ready(FindingConfiguration::none(), $ruleExecutor->allRules()));

        $computed = self::createStub(ComputedMetricEvaluator::class);
        $computed->method('evaluate')->willReturn(new ComputedMetricEvaluationSummary());

        return TestPipelineBuilder::create()
            ->withProjectFiles($discovery)
            ->withCollectionOrchestrator($orchestrator)
            ->withRuleExecution($ruleExecutor)
            ->withRuleConfiguration($configuration)
            ->withMeasurementAggregation(new MeasurementAggregationService([], $fileCollector, $this->profiler))
            ->withComputedMetricEvaluation($computed)
            ->withCircularDependencyPreparation(
                $circularDependencyAnalysis ?? new CircularDependencyAnalysis(new CircularDependencyDetector(), $configuration),
            )
            ->withFileSetInspection($this->emptyFileSetInspection($configuration))
            ->withProfiler($this->profiler)
            ->build();
    }

    /**
     * Creates a pipeline with specific global collectors.
     */
    /**
     * @param list<\Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency> $dependencies
     */
    private function createPipelineWithGlobalCollectors(
        array $dependencies,
        \Qualimetrix\Analysis\Finding\Contract\RuleExecutionInterface $ruleExecutor,
        MeasurementAggregationService $globalCollectorRunner,
        CompositeCollector $compositeCollector,
        InMemoryMetricRepository $existingRepository,
    ): AnalysisPipeline {
        $discovery = self::createStub(ProjectFilesInterface::class);
        $discovery->method('discover')->willReturn(new DiscoveredProjectFiles(
            [new SplFileInfo(sys_get_temp_dir() . '/dummy.php')],
            [],
            [],
            [],
            [],
            new ScopeFacts([], [], [], false),
            CandidateSelection::unavailable(1),
        ));

        $orchestrator = self::createStub(CollectionOrchestratorInterface::class);
        $orchestrator->method('collect')->willReturnCallback(
            function (array $files, $repository) use ($dependencies, $existingRepository): CollectionPhaseOutput {
                // Copy pre-populated symbols into the pipeline's repository
                foreach ($existingRepository->allClassDeclarations() as $info) {
                    $subject = $info->subject ?? throw new LogicException('Class declaration requires an exact subject');
                    $repository->addSubject($subject, $existingRepository->getSubject($subject), $info->file, $info->line);
                }
                foreach ($existingRepository->all(SymbolLevel::Namespace_) as $info) {
                    $repository->add($info->symbolPath, $existingRepository->get($info->symbolPath), $info->file, $info->line);
                }

                return new CollectionPhaseOutput([
                    RelativePath::fromString('dummy.php'),
                ], [], [], dependencies: $dependencies);
            },
        );

        $configuration = new RuleOptionsRegistry();
        $configuration->replace(ResolvedOptionsFixture::ready(FindingConfiguration::none(), $ruleExecutor->allRules()));

        $computed = self::createStub(ComputedMetricEvaluator::class);
        $computed->method('evaluate')->willReturn(new ComputedMetricEvaluationSummary());

        return TestPipelineBuilder::create()
            ->withProjectFiles($discovery)
            ->withCollectionOrchestrator($orchestrator)
            ->withRuleExecution($ruleExecutor)
            ->withRuleConfiguration($configuration)
            ->withMeasurementAggregation($globalCollectorRunner)
            ->withComputedMetricEvaluation($computed)
            ->withCircularDependencyPreparation(new CircularDependencyAnalysis(new CircularDependencyDetector(), $configuration))
            ->withFileSetInspection($this->emptyFileSetInspection($configuration))
            ->withProfiler($this->profiler)
            ->build();
    }

    private function emptyFileSetInspection(RuleConfigurationInterface $configuration): FileSetInspectionComposite
    {
        return new FileSetInspectionComposite(
            [],
            new RuleSelectorProducerGate($configuration),
            $this->profiler,
        );
    }

    /** @return array<int, array<int, string>> */
    private static function dependencyProjection(DependencyGraphInterface $graph): array
    {
        return array_map(
            static fn(Dependency $dependency): array => [
                $dependency->source->toCanonical(),
                $dependency->target->toCanonical(),
                $dependency->type->value,
                $dependency->location->toString(),
            ],
            $graph->getAllDependencies(),
        );
    }

    /** @return array<string, mixed> */
    private static function graphProjection(DependencyGraphInterface $graph): array
    {
        $classes = $graph->getAllClasses();
        $namespaces = $graph->getAllNamespaces();

        return [
            'classes' => array_map(static fn(SymbolPath $path): string => $path->toCanonical(), $classes),
            'namespaces' => array_map(static fn(SymbolPath $path): string => $path->toCanonical(), $namespaces),
            'classDependencies' => array_map(
                static fn(SymbolPath $path): array => array_map(
                    static fn(Dependency $dependency): array => self::dependencyFields($dependency),
                    $graph->getClassDependencies($path),
                ),
                $classes,
            ),
            'classDependents' => array_map(
                static fn(SymbolPath $path): array => array_map(
                    static fn(Dependency $dependency): array => self::dependencyFields($dependency),
                    $graph->getClassDependents($path),
                ),
                $classes,
            ),
            'classCe' => array_map($graph->getClassCe(...), $classes),
            'classCa' => array_map($graph->getClassCa(...), $classes),
            'namespaceCe' => array_map($graph->getNamespaceCe(...), $namespaces),
            'namespaceCa' => array_map($graph->getNamespaceCa(...), $namespaces),
        ];
    }

    /**
     * @return array{string, string, string, string}
     */
    private static function dependencyFields(Dependency $dependency): array
    {
        return [
            $dependency->source->toCanonical(),
            $dependency->target->toCanonical(),
            $dependency->type->value,
            $dependency->location->toString(),
        ];
    }

    /**
     * @param list<Finding> $findings
     *
     * @return list<Finding>
     */
    private static function findingsNamed(array $findings, string $ruleName): array
    {
        return array_values(array_filter(
            $findings,
            static fn(Finding $finding): bool => $finding->ruleName === $ruleName,
        ));
    }

    private static function removeFixtureDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        $entries = scandir($directory);
        if ($entries === false) {
            return;
        }

        foreach (array_diff($entries, ['.', '..']) as $entry) {
            $path = $directory . '/' . $entry;
            if (is_dir($path)) {
                self::removeFixtureDirectory($path);
            } else {
                unlink($path);
            }
        }
        rmdir($directory);
    }

    /**
     * @param list<SplFileInfo> $files
     *
     * @return array{
     *     dependencies: list<Dependency>,
     *     strategy: class-string,
     *     mainProcessCalls: int,
     *     workerStarted: bool,
     *     suppressions: array<string, list<\Qualimetrix\Analysis\Policy\Inline\Contract\Suppression\Suppression>>,
     *     thresholdOverrides: array<string, list<\Qualimetrix\Analysis\Finding\Contract\Threshold\ThresholdOverride>>,
     *     thresholdDiagnostics: array<string, list<\Qualimetrix\Analysis\Policy\Inline\Contract\Threshold\ThresholdDiagnostic>>
     * }
     */
    private static function collectThroughProductionStrategy(array $files, AbsolutePath $projectRoot, int $workers): array
    {
        $profiler = new ProfileSession();
        $parallelConfigurationStore = new ParallelConfigurationStore();
        $parallelConfigurationStore->replace(new ParallelConfiguration($workers));
        $cacheConfigurationStore = new CacheConfigurationStore();
        $cacheConfigurationStore->replace(new CacheConfiguration(
            $projectRoot->joinRelative(RelativePath::fromString('.qmx-cache')),
            false,
        ));

        $workerStarted = false;
        $expectedWorkerCount = min($workers, \count($files));
        $logger = self::createStub(\Psr\Log\LoggerInterface::class);
        $logger->method('info')->willReturnCallback(
            static function (string $message, array $context = []) use (&$workerStarted, $expectedWorkerCount): void {
                if ($message === 'AmphpParallelStrategy: starting parallel processing'
                    && ($context['workers'] ?? null) === $expectedWorkerCount
                ) {
                    $workerStarted = true;
                }
            },
        );

        $fileProcessingTaskFactory = new FileProcessingTaskFactory(
            new LcomCollectionConfigurationStore(),
            new RuleOptionDocumentForms(),
            DependencyVisitor::class,
            [LocCollector::class, CyclomaticComplexityCollector::class],
            [],
            [ComplexityRule::class],
        );
        $parallelStrategy = new AmphpParallelStrategy($fileProcessingTaskFactory, new \Qualimetrix\Infrastructure\Parallel\Strategy\SequentialStrategy(new \Qualimetrix\Infrastructure\Profiler\ProfileSession()), new \Qualimetrix\Infrastructure\Profiler\ProfileSession(), new \Qualimetrix\Infrastructure\Console\Terminal\Diagnostics\ErrorStream(), $logger);
        $parallelStrategy->setMinFilesForParallel(1);
        $selector = new StrategySelector(
            $parallelStrategy,
            new SequentialStrategy($profiler),
            $parallelConfigurationStore,
            new \Qualimetrix\Infrastructure\Cache\CacheFactory($cacheConfigurationStore),
            new WorkerCountDetector(),
            $logger,
        );

        $compositeCollector = new CompositeCollector(
            [new LocCollector(), new CyclomaticComplexityCollector()],
            new DeclarationRegistrarFactory(),
            [],
            new DependencyVisitor(DocumentedTypeSyntaxFactory::create(), new DependencyResolver()),
        );
        $productionProcessor = new FileProcessor(
            new PhpFileParser(),
            $compositeCollector,
            sourceControlExtractor: new SourceControlExtractor(
                thresholdOverrideExtractor: new ThresholdOverrideExtractor(
                    RuleValidatorMapFactory::build(new RuleOptionDocumentForms(), [ComplexityRule::class]),
                ),
            ),
        );
        $trackingProcessor = new class ($productionProcessor) implements FileProcessorInterface {
            public int $processCalls = 0;

            public function __construct(private readonly FileProcessorInterface $delegate) {}

            public function setProjectRoot(
                AbsolutePath $projectRoot,
                \Qualimetrix\Analysis\Run\Contract\Collection\CollectionMode $mode = \Qualimetrix\Analysis\Run\Contract\Collection\CollectionMode::Full,
            ): void {
                $this->delegate->setProjectRoot($projectRoot, $mode);
            }

            public function process(SplFileInfo $file, ?SourceRequest $request = null): \Qualimetrix\Analysis\Run\Contract\Collection\FileProcessingResult
            {
                ++$this->processCalls;

                return $this->delegate->process($file, $request);
            }
        };

        $orchestrator = new CollectionOrchestrator(
            $trackingProcessor,
            $selector,
            new DerivedMetricExtractor($compositeCollector),
            new SwitchableProgressReporter(),
            $profiler,
            $logger,
        );
        $strategy = $selector->select($projectRoot);
        $output = $orchestrator->collect($files, new InMemoryMetricRepository([
            ...(new LocCollector())->getMetricDefinitions(),
            ...(new CyclomaticComplexityCollector())->getMetricDefinitions(),
        ]), $projectRoot);

        return [
            'dependencies' => $output->dependencies,
            'strategy' => $strategy::class,
            'mainProcessCalls' => $trackingProcessor->processCalls,
            'workerStarted' => $workerStarted,
            'suppressions' => $output->suppressions,
            'thresholdOverrides' => $output->thresholdOverrides,
            'thresholdDiagnostics' => $output->thresholdDiagnostics,
        ];
    }

    private static function runConfiguration(AbsolutePath $root): RunConfiguration
    {
        return new RunConfiguration(
            pathExcludes: [],
            projectRoot: $root,
            generatedFilePolicy: GeneratedFilePolicy::Include,
            projectScope: new \Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeMeasurement(universe: new \Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeUniverse(projectRoot: $root, pathsAuthored: true, denominator: [], prunedTargets: [], reasons: [], namespaceMapUsable: true, pathResolutions: [], manifestFacts: (new \Qualimetrix\Infrastructure\Composer\ComposerManifestReader())->read($root)), paths: [$root], scopeState: \Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeState::Covered, uncoveredRoots: []),
            authoredPathExcludes: [],
            autoloadDevPolicy: \Qualimetrix\Analysis\Run\Contract\Configuration\AutoloadDevPolicy::Exclude,
        );
    }
    private static function runConfigurationFor(ConfigurationDocument $document): RunConfiguration
    {
        $root = $document->workingDirectory();

        return new RunConfiguration(
            pathExcludes: [],
            projectRoot: $root,
            generatedFilePolicy: GeneratedFilePolicy::Include,
            projectScope: new \Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeMeasurement(universe: new \Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeUniverse(projectRoot: $root, pathsAuthored: true, denominator: [], prunedTargets: [], reasons: [], namespaceMapUsable: true, pathResolutions: [], manifestFacts: (new \Qualimetrix\Infrastructure\Composer\ComposerManifestReader())->read($root)), paths: [$root], scopeState: \Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeState::Narrowed, uncoveredRoots: ['uncovered']),
            authoredPathExcludes: [],
            autoloadDevPolicy: \Qualimetrix\Analysis\Run\Contract\Configuration\AutoloadDevPolicy::Exclude,
        );
    }

}
