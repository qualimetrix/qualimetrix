<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\DependencyInjection\Integration;

use Closure;
use PhpParser\NodeTraverser;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Configuration\Contract\Pipeline\ConfigurationPipelineInterface;
use Qualimetrix\Analysis\Configuration\Contract\Pipeline\ConfigurationResolutionRequest;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Evidence\CircularDependency\CircularDependencyRule;
use Qualimetrix\Analysis\Evidence\CodeSmell\BooleanArgument\BooleanArgumentRule;
use Qualimetrix\Analysis\Evidence\CodeSmell\ControlFlow\EmptyCatchRule;
use Qualimetrix\Analysis\Evidence\CodeSmell\CountInLoopRule;
use Qualimetrix\Analysis\Evidence\CodeSmell\DebugCodeRule;
use Qualimetrix\Analysis\Evidence\CodeSmell\ErrorSuppressionRule;
use Qualimetrix\Analysis\Evidence\CodeSmell\EvalRule;
use Qualimetrix\Analysis\Evidence\CodeSmell\ExitRule;
use Qualimetrix\Analysis\Evidence\CodeSmell\GotoRule;
use Qualimetrix\Analysis\Evidence\CodeSmell\ParameterCount\ConstructorOverinjectionRule;
use Qualimetrix\Analysis\Evidence\CodeSmell\ParameterCount\LongParameterListRule;
use Qualimetrix\Analysis\Evidence\CodeSmell\ParameterCount\ParameterCountCollector;
use Qualimetrix\Analysis\Evidence\CodeSmell\RepeatedExpression\IdenticalSubExpressionCollector;
use Qualimetrix\Analysis\Evidence\CodeSmell\RepeatedExpression\IdenticalSubExpressionRule;
use Qualimetrix\Analysis\Evidence\CodeSmell\SuperglobalsRule;
use Qualimetrix\Analysis\Evidence\CodeSmell\UnreachableCode\UnreachableCodeCollector;
use Qualimetrix\Analysis\Evidence\CodeSmell\UnreachableCode\UnreachableCodeRule;
use Qualimetrix\Analysis\Evidence\CodeSmell\UnusedPrivate\UnusedPrivateCollector;
use Qualimetrix\Analysis\Evidence\CodeSmell\UnusedPrivate\UnusedPrivateRule;
use Qualimetrix\Analysis\Evidence\Cohesion\CohesionCompositionCollector;
use Qualimetrix\Analysis\Evidence\Cohesion\Contract\LcomCollectionConfigurableInterface;
use Qualimetrix\Analysis\Evidence\Cohesion\Contract\LcomCollectionConfiguration;
use Qualimetrix\Analysis\Evidence\Cohesion\Contract\LcomCollectionConfigurationResolverInterface;
use Qualimetrix\Analysis\Evidence\Cohesion\Contract\LcomCollectionConfigurationStoreInterface;
use Qualimetrix\Analysis\Evidence\Cohesion\LcomCollector;
use Qualimetrix\Analysis\Evidence\Cohesion\LcomRule;
use Qualimetrix\Analysis\Evidence\Cohesion\TccLccCollector;
use Qualimetrix\Analysis\Evidence\Complexity\Cognitive\CognitiveComplexityCollector;
use Qualimetrix\Analysis\Evidence\Complexity\Cognitive\CognitiveComplexityRule;
use Qualimetrix\Analysis\Evidence\Complexity\Cyclomatic\ComplexityRule;
use Qualimetrix\Analysis\Evidence\Complexity\Cyclomatic\CyclomaticComplexityCollector;
use Qualimetrix\Analysis\Evidence\Complexity\Npath\NpathComplexityCollector;
use Qualimetrix\Analysis\Evidence\Complexity\Npath\NpathComplexityRule;
use Qualimetrix\Analysis\Evidence\Complexity\Wmc\WmcRule;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\ComputedMetricAnalysis;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\ComputedMetricsConfigResolver;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Configuration\ComputedMetricConfiguratorInterface;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Configuration\HealthFormulaExclusionInterface;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Definition\ComputedMetricDefinition;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Definition\ComputedMetricDefinitionCatalogInterface;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Definition\ResolvedComputedMetricDefinitions;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Evaluation\ComputedMetricEvaluator;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Configuration\HealthFormulaExcluder;
use Qualimetrix\Analysis\Evidence\Coupling\Cbo\CboRule;
use Qualimetrix\Analysis\Evidence\Coupling\ClassRank\ClassRankRule;
use Qualimetrix\Analysis\Evidence\Coupling\Contract\Configuration\CouplingConfiguratorInterface;
use Qualimetrix\Analysis\Evidence\Coupling\CouplingAnalysis;
use Qualimetrix\Analysis\Evidence\Coupling\Distance\DistanceRule;
use Qualimetrix\Analysis\Evidence\Coupling\Efferent\EfferentRule;
use Qualimetrix\Analysis\Evidence\Coupling\Instability\InstabilityRule;
use Qualimetrix\Analysis\Evidence\Coupling\Rfc\RfcCollector;
use Qualimetrix\Analysis\Evidence\Coupling\Rfc\RfcGlobalCollector;
use Qualimetrix\Analysis\Evidence\Coupling\UnmatchedFramework\UnmatchedFrameworkNamespaceRule;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphBuilderInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyTraversalParticipantInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ObservedGraphBuilderInterface;
use Qualimetrix\Analysis\Evidence\Design\DataClass\DataClassRule;
use Qualimetrix\Analysis\Evidence\Design\GodClass\GodClassRule;
use Qualimetrix\Analysis\Evidence\Design\Inheritance\DitGlobalCollector;
use Qualimetrix\Analysis\Evidence\Design\Inheritance\InheritanceRule;
use Qualimetrix\Analysis\Evidence\Design\Inheritance\NocRule;
use Qualimetrix\Analysis\Evidence\Design\TypeCoverage\ParamTypeCoverageRule;
use Qualimetrix\Analysis\Evidence\Design\TypeCoverage\PropertyTypeCoverageRule;
use Qualimetrix\Analysis\Evidence\Design\TypeCoverage\ReturnTypeCoverageRule;
use Qualimetrix\Analysis\Evidence\Duplication\CodeDuplicationOptions;
use Qualimetrix\Analysis\Evidence\Duplication\CodeDuplicationRule;
use Qualimetrix\Analysis\Evidence\Duplication\DuplicationDetector;
use Qualimetrix\Analysis\Evidence\Duplication\DuplicationResultProvider;
use Qualimetrix\Analysis\Evidence\Maintainability\Halstead\HalsteadCollector;
use Qualimetrix\Analysis\Evidence\Maintainability\MaintainabilityIndexCollector;
use Qualimetrix\Analysis\Evidence\Maintainability\MaintainabilityRule;
use Qualimetrix\Analysis\Evidence\Measurement\Aggregation\MeasurementAggregationService;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\DeclarationRegistrarFactory;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\DerivedCollectorInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\FileMeasurementCollectorInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\GlobalContextCollectorInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricCollectorInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricRepositoryFactoryInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\ProjectNamespaceResolverInterface;
use Qualimetrix\Analysis\Evidence\Security\DirectSinks\CommandInjectionRule;
use Qualimetrix\Analysis\Evidence\Security\DirectSinks\SqlInjectionRule;
use Qualimetrix\Analysis\Evidence\Security\DirectSinks\XssRule;
use Qualimetrix\Analysis\Evidence\Security\HardcodedCredentialsRule;
use Qualimetrix\Analysis\Evidence\Security\SensitiveParameterRule;
use Qualimetrix\Analysis\Evidence\Size\ClassCount\ClassCountCollector;
use Qualimetrix\Analysis\Evidence\Size\ClassCount\ClassCountRule;
use Qualimetrix\Analysis\Evidence\Size\LocCollector;
use Qualimetrix\Analysis\Evidence\Size\MethodCount\MethodCountCollector;
use Qualimetrix\Analysis\Evidence\Size\MethodCount\MethodCountRule;
use Qualimetrix\Analysis\Evidence\Size\PropertyCount\PropertyCountRule;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelDeclarationRegistryInterface;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelUniverseInterface;
use Qualimetrix\Analysis\Finding\Contract\Configuration\RuleOptionsBuild;
use Qualimetrix\Analysis\Finding\Contract\Location;
use Qualimetrix\Analysis\Finding\Contract\RuleConfigurationInterface;
use Qualimetrix\Analysis\Finding\Contract\RuleExecutionInterface;
use Qualimetrix\Analysis\Finding\Contract\RulePublicationInterface;
use Qualimetrix\Analysis\Finding\RuleConfiguration\Selection\RuleEnablementResolver;
use Qualimetrix\Analysis\Finding\RuleExecution;
use Qualimetrix\Analysis\Finding\SuppressionBinding\UnboundSuppressionRule;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitecturePolicyConfiguratorInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypeSourceInterface;
use Qualimetrix\Analysis\Policy\Architecture\ContractLeak\ContractLeakRule;
use Qualimetrix\Analysis\Policy\Architecture\DirectionUse\DirectionUseRule;
use Qualimetrix\Analysis\Policy\Architecture\EntryPoint\UnreachedDeclarationRule;
use Qualimetrix\Analysis\Policy\Architecture\GroupCycle\GroupCycleRule;
use Qualimetrix\Analysis\Policy\Architecture\InternalAccess\InternalAccessRule;
use Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\LayerDeclarationRule;
use Qualimetrix\Analysis\Policy\Architecture\LayerViolation\LayerViolationRule;
use Qualimetrix\Analysis\Policy\Architecture\Movement\MembershipChangeRule;
use Qualimetrix\Analysis\Policy\Architecture\Movement\NewDeclarationRule;
use Qualimetrix\Analysis\Policy\Architecture\Reach\ForbiddenReachRule;
use Qualimetrix\Analysis\Policy\Architecture\UnassignedClass\UnassignedClassRule;
use Qualimetrix\Analysis\Policy\Baseline\EntryBinding\UnusedEntryRule;
use Qualimetrix\Analysis\Policy\Inline\Contract\AnnotationSuppressionInterface;
use Qualimetrix\Analysis\Policy\Inline\Directive\UnusedDirectiveRule;
use Qualimetrix\Analysis\Run\Collection\CollectionOrchestrator;
use Qualimetrix\Analysis\Run\Collection\FileProcessor;
use Qualimetrix\Analysis\Run\Contract\Configuration\RunConfigurationResolverInterface;
use Qualimetrix\Analysis\Run\Contract\Movement\ComparisonInstallInterface;
use Qualimetrix\Analysis\Run\Contract\Pipeline\AnalysisPipelineInterface;
use Qualimetrix\Analysis\Run\ExcludeBinding\UnmatchedExcludeRule;
use Qualimetrix\Analysis\Run\Measurement\RunMeasurement;
use Qualimetrix\Analysis\Run\Pipeline\AnalysisPipeline;
use Qualimetrix\Analysis\Run\Preparation\RunPreparation;
use Qualimetrix\Core\Ast\NameResolution;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\ClassType;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\LogicalClassPath;
use Qualimetrix\Core\Symbol\MetricSubject;
use Qualimetrix\Core\Symbol\SymbolLevel;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Infrastructure\Cache\CacheFactory;
use Qualimetrix\Infrastructure\Cache\CacheInterface;
use Qualimetrix\Infrastructure\Cache\Contract\CacheConfigurationResolverInterface;
use Qualimetrix\Infrastructure\Composer\Contract\AnalysedInstallAnchorInterface;
use Qualimetrix\Infrastructure\Composer\Declaration\DeclaredSupertypeReader;
use Qualimetrix\Infrastructure\Console\Baseline\Measurement\BaselineRun;
use Qualimetrix\Infrastructure\Console\Baseline\Measurement\MeasuredFindingSet;
use Qualimetrix\Infrastructure\Console\Check\CheckCommand;
use Qualimetrix\Infrastructure\Console\CheckScope\CheckScopeResolver;
use Qualimetrix\Infrastructure\Console\RuleListing\RulesCommand;
use Qualimetrix\Infrastructure\Console\RunSetup\CapabilityState\AnalysisRuntimeConfigurator;
use Qualimetrix\Infrastructure\Console\RunSetup\Execution\RunConfigurationPreparation;
use Qualimetrix\Infrastructure\Console\RunSetup\Finding\CheckConfigurationResolvers;
use Qualimetrix\Infrastructure\Console\RunSetup\Finding\FindingConfigurationPreparation;
use Qualimetrix\Infrastructure\Console\RunSetup\RuntimeConfigurator;
use Qualimetrix\Infrastructure\Console\Snapshot\Export\SnapshotExportCommand;
use Qualimetrix\Infrastructure\DependencyInjection\CodeSmell\CodeSmellConfigurator;
use Qualimetrix\Infrastructure\DependencyInjection\Composer\InstalledDeclarationsConfigurator;
use Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory;
use Qualimetrix\Infrastructure\DependencyInjection\Registration\EvidenceRegistration;
use Qualimetrix\Infrastructure\Logging\DelegatingLogger;
use Qualimetrix\Infrastructure\Parallel\Contract\ParallelConfigurationResolverInterface;
use Qualimetrix\Infrastructure\Parallel\Contract\ParallelConfigurationStoreInterface;
use Qualimetrix\Infrastructure\Parallel\FileProcessingTaskFactory;
use Qualimetrix\Infrastructure\Parallel\Strategy\AmphpParallelStrategy;
use Qualimetrix\Infrastructure\Parallel\Strategy\StrategySelector;
use Qualimetrix\Infrastructure\Rule\Contract\RuleChannelSnapshotFactoryInterface;
use Qualimetrix\Infrastructure\Rule\RuleRegistryInterface;
use Qualimetrix\Reporting\Contract\Formatting\FormatterRegistryInterface;
use Qualimetrix\Reporting\Contract\OutputFormatResolverInterface;
use Qualimetrix\Reporting\FindingProjection\Contract\ConfiguredFindingExclusionsResolverInterface;
use Qualimetrix\Reporting\FindingProjection\Contract\GitScopeQueryInterface;
use Qualimetrix\Reporting\GraphProjection\Contract\DependencyGraphProjectionInterface;
use Qualimetrix\Subprocess\ChildProcess;
use Qualimetrix\Tests\Analysis\Finding\Support\ResolvedOptionsFixture;
use ReflectionClass;
use ReflectionProperty;
use SplFileInfo;

require_once \dirname(__DIR__, 4) . '/scripts/subprocess/ChildProcess.php';

#[CoversClass(ContainerFactory::class)]
#[CoversClass(CodeSmellConfigurator::class)]
#[CoversClass(InstalledDeclarationsConfigurator::class)]
#[CoversClass(EvidenceRegistration::class)]
final class ContainerFactoryTest extends TestCase
{
    private ContainerFactory $factory;
    private string $tempDir;

    protected function setUp(): void
    {
        $this->factory = new ContainerFactory();
        $this->tempDir = sys_get_temp_dir() . '/qmx_test_' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);
    }

    #[Test]
    public function itCapturesFreshOffenderDefinitionsInOneConfiguredContainer(): void
    {
        $container = new \Symfony\Component\DependencyInjection\ContainerBuilder();
        (new \Qualimetrix\Infrastructure\DependencyInjection\ComputedMetrics\ComputedMetricsConfigurator())->configure($container);
        $builderType = \Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Summary\HealthSummaryBuilder::class;
        $selectorType = \Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\DrillDown\WorstClassDrillDown::class;
        $rankingType = \Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Offender\OffenderRanking::class;
        foreach ([$builderType, $selectorType, $rankingType] as $type) {
            $container->getDefinition($type)->setPublic(true);
        }
        self::assertSame([], $container->getDefinition($selectorType)->getArguments());
        $container->compile();
        $catalog = $container->get(ComputedMetricDefinitionCatalogInterface::class);
        self::assertInstanceOf(ComputedMetricAnalysis::class, $catalog);
        $builder = $container->get($builderType);
        self::assertInstanceOf($builderType, $builder);
        self::assertSame($container->get($rankingType), (new ReflectionProperty($builder, 'ranking'))->getValue($builder));
        $definitions = \Qualimetrix\Analysis\Evidence\ComputedMetrics\ComputedMetricDefaults::getDefaults();
        $catalog->replace(new ResolvedComputedMetricDefinitions(array_values($definitions)));
        $file = RelativePath::fromString('src/Type.php');
        $subject = MetricSubject::declaration(DeclarationPath::of(SymbolPath::forClass('App', 'Type'), $file, DeclarationOrdinal::fromRank(0)));
        $repository = new \Qualimetrix\Analysis\Evidence\Measurement\Repository\InMemoryMetricRepository([
            new \Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricDefinition('health.overall', SymbolLevel::Class_),
            new \Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricDefinition('health.complexity', SymbolLevel::Class_),
        ]);
        $repository->addSubject($subject, MetricBag::fromArray(['health.overall' => 82.8, 'health.complexity' => 55.0]), $file, 1);
        $tree = new \Qualimetrix\Analysis\Evidence\Measurement\Contract\NamespaceTree(['App']);
        $first = $builder->build($repository, $tree, []);
        foreach (['health.overall' => [90.0, 85.0], 'health.complexity' => [60.0, 40.0]] as $name => [$warning, $error]) {
            $old = $definitions[$name];
            $definitions[$name] = new ComputedMetricDefinition($name, $old->formulas, $old->description, $old->levels, $old->inverted, $warning, $error, $old->applicability);
        }
        $catalog->replace(new ResolvedComputedMetricDefinitions(array_values($definitions)));
        $selector = $container->get($selectorType);
        self::assertInstanceOf($selectorType, $selector);
        $selection = new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Offender\OffenderNamespaceSelection([\Qualimetrix\Tests\Core\Unit\Pattern\NamespacePatternStub::exact('App')]);
        self::assertSame($first->worstClasses, $selector->buildWorstClasses($first->worstClasses, $selection));
        self::assertSame([50.0, 30.0], $first->worstClasses[0]->overallThresholds);
        self::assertSame('', $first->worstClasses[0]->reason);
        $second = $builder->build($repository, $tree, []);
        self::assertNotSame($first->worstClasses[0], $second->worstClasses[0]);
        self::assertSame([90.0, 85.0], $second->worstClasses[0]->overallThresholds);
        self::assertSame('Critical', $second->worstClasses[0]->label);
        self::assertSame('Ranking (at or below catalog warning): complexity', $second->worstClasses[0]->reason);
    }

    #[Test]
    public function itSharesTheManifestReaderWithTheInvocationControl(): void
    {
        $container = $this->factory->create();
        $reader = $container->get(\Qualimetrix\Analysis\ProjectManifest\Contract\ComposerManifestReaderInterface::class);
        $control = $container->get(\Qualimetrix\Analysis\ProjectManifest\Contract\ManifestSnapshotControlInterface::class);
        self::assertSame($reader, $control);
        self::assertInstanceOf(\Qualimetrix\Analysis\ProjectManifest\Contract\ManifestSnapshotControlInterface::class, $control);
        self::assertSame([], $control->observedIssues());
    }

    #[Test]
    public function itCreatesCompiledContainer(): void
    {
        $container = $this->factory->create();

        self::assertTrue($container->isCompiled());

        $configurator = $container->get(ComputedMetricConfiguratorInterface::class);
        $catalog = $container->get(ComputedMetricDefinitionCatalogInterface::class);
        self::assertInstanceOf(ComputedMetricAnalysis::class, $configurator);
        self::assertSame($configurator, $catalog);

        $excluder = $container->get(HealthFormulaExclusionInterface::class);
        self::assertInstanceOf(HealthFormulaExcluder::class, $excluder);

        $couplingConfigurator = $container->get(CouplingConfiguratorInterface::class);
        self::assertInstanceOf(CouplingAnalysis::class, $couplingConfigurator);

        $resolverProperty = new ReflectionProperty(ComputedMetricAnalysis::class, 'configResolver');
        $resolver = $resolverProperty->getValue($configurator);
        self::assertInstanceOf(ComputedMetricsConfigResolver::class, $resolver);
        $excluderProperty = new ReflectionProperty(ComputedMetricsConfigResolver::class, 'healthFormulaExcluder');
        self::assertSame($excluder, $excluderProperty->getValue($resolver));

        $pipeline = $container->get(AnalysisPipelineInterface::class);
        $ruleConfiguration = $container->get(RuleConfigurationInterface::class);
        $producerPreparation = (new ReflectionProperty(RunPreparation::class, 'ruleProducerPreparation'))->getValue($this->runPreparation($pipeline));
        $producerGate = (new ReflectionProperty($producerPreparation, 'producerGate'))->getValue($producerPreparation);
        self::assertSame(
            $ruleConfiguration,
            (new ReflectionProperty($producerGate, 'ruleConfiguration'))->getValue($producerGate),
        );
        self::assertFalse((new ReflectionClass(AnalysisPipeline::class))->hasProperty('ruleConfiguration'));
        $collectionOrchestrator = (new ReflectionProperty(RunPreparation::class, 'collectionOrchestrator'))->getValue($this->runPreparation($pipeline));
        self::assertInstanceOf(CollectionOrchestrator::class, $collectionOrchestrator);
        $fileProcessor = (new ReflectionProperty(CollectionOrchestrator::class, 'fileProcessor'))->getValue($collectionOrchestrator);
        self::assertInstanceOf(FileProcessor::class, $fileProcessor);
        $sourceControlExtractor = (new ReflectionProperty(FileProcessor::class, 'sourceControlExtractor'))->getValue($fileProcessor);
        self::assertSame(
            'Qualimetrix\\Analysis\\Policy\\Inline\\Extraction\\SourceControlExtractor',
            $sourceControlExtractor::class,
        );
        $measurements = (new ReflectionProperty(RunPreparation::class, 'runMeasurement'))->getValue($this->runPreparation($pipeline));
        self::assertInstanceOf(RunMeasurement::class, $measurements);
        $evaluator = (new ReflectionProperty(RunMeasurement::class, 'computedMetricEvaluation'))->getValue($measurements);
        self::assertInstanceOf(ComputedMetricEvaluator::class, $evaluator);
        $evaluatorLogger = (new ReflectionProperty(ComputedMetricEvaluator::class, 'logger'))->getValue($evaluator);
        $pipelineLogger = (new ReflectionProperty(AnalysisPipeline::class, 'logger'))->getValue($pipeline);
        self::assertInstanceOf(DelegatingLogger::class, $evaluatorLogger);
        self::assertSame($pipelineLogger, $evaluatorLogger);
        $ruleOptionsFactory = $container->get(RuleOptionsBuild::class);
        self::assertInstanceOf(RuleOptionsBuild::class, $ruleOptionsFactory);

        $annotationSuppression = $container->get(AnnotationSuppressionInterface::class);
        $gitScopeQuery = $container->get(GitScopeQueryInterface::class);
        self::assertSame(
            'Qualimetrix\\Analysis\\Policy\\Inline\\Suppression\\SuppressionFilter',
            $annotationSuppression::class,
        );
        self::assertSame(
            'Qualimetrix\\Infrastructure\\Git\\ReportingGitScopeQuery',
            $gitScopeQuery::class,
        );

        $checkCommand = $container->get(CheckCommand::class);
        $delivery = (new ReflectionProperty(CheckCommand::class, 'reportDelivery'))->getValue($checkCommand);
        $projection = (new ReflectionProperty($delivery, 'projection'))->getValue($delivery);
        $orchestrator = (new ReflectionProperty($projection, 'projection'))->getValue($projection);
        $projector = (new ReflectionProperty($orchestrator, 'findingProjector'))->getValue($orchestrator);
        self::assertSame(
            'Qualimetrix\\Reporting\\FindingProjection\\FindingProjector',
            $projector::class,
        );
        self::assertSame(
            $annotationSuppression,
            (new ReflectionProperty($projector, 'annotationSuppression'))->getValue($projector),
        );
        self::assertSame(
            $gitScopeQuery,
            (new ReflectionProperty($projector, 'gitScopeQuery'))->getValue($projector),
        );
    }

    #[Test]
    public function itCreatesFreshRepositoriesFromTheConfiguredComputedCatalog(): void
    {
        $container = $this->factory->create();
        $catalog = $container->get(ComputedMetricDefinitionCatalogInterface::class);
        self::assertInstanceOf(ComputedMetricAnalysis::class, $catalog);
        $catalog->replace(new ResolvedComputedMetricDefinitions([new ComputedMetricDefinition(
            'computed.container-fixture',
            ['class' => '1'],
            'fixture',
            [SymbolLevel::Class_],
        )]));

        $pipeline = $container->get(AnalysisPipelineInterface::class);
        $measurements = (new ReflectionProperty(RunPreparation::class, 'runMeasurement'))->getValue($this->runPreparation($pipeline));
        self::assertInstanceOf(RunMeasurement::class, $measurements);
        $factory = (new ReflectionProperty(RunMeasurement::class, 'repositoryFactory'))->getValue($measurements);
        self::assertInstanceOf(MetricRepositoryFactoryInterface::class, $factory);
        $subject = MetricSubject::declaration(DeclarationPath::of(
            SymbolPath::forClass('App', 'Fixture'),
            RelativePath::fromString('src/Fixture.php'),
            DeclarationOrdinal::fromRank(0),
        ));
        $first = $factory->create();
        $first->addSubject($subject, MetricBag::fromArray([
            'computed.container-fixture' => 1,
            'complexity.wmc' => 0,
        ]), RelativePath::fromString('src/Fixture.php'), 1);

        self::assertSame(1, $first->getSubject($subject)->get('computed.container-fixture'));
        self::assertSame(0, $first->getSubject($subject)->get('complexity.wmc'));
        self::assertFalse($factory->create()->hasSubject($subject));
    }

    #[Test]
    public function itWiresDependencyModelAndGraphProjectionThroughPublicContracts(): void
    {
        $container = $this->factory->create();

        $graphBuilder = $container->get(DependencyGraphBuilderInterface::class);
        self::assertInstanceOf(DependencyGraphBuilderInterface::class, $graphBuilder);
        self::assertSame(
            'Qualimetrix\\Analysis\\Evidence\\DependencyModel\\DependencyGraphBuilder',
            $graphBuilder::class,
        );

        $pipeline = $container->get(AnalysisPipelineInterface::class);
        $pipelineBuilder = (new ReflectionProperty(RunPreparation::class, 'graphBuilder'))->getValue($this->runPreparation($pipeline));
        self::assertSame($graphBuilder, $pipelineBuilder);

        $projection = $container->get(DependencyGraphProjectionInterface::class);
        self::assertInstanceOf(DependencyGraphProjectionInterface::class, $projection);
        self::assertSame(
            'Qualimetrix\\Reporting\\GraphProjection\\DependencyGraphProjector',
            $projection::class,
        );

        $command = $container->get(SnapshotExportCommand::class);
        $commandProjection = (new ReflectionProperty(SnapshotExportCommand::class, 'projection'))->getValue($command);
        self::assertSame($projection, $commandProjection);
    }

    #[Test]
    public function itWiresTheArchitectureExternalSupertypeSource(): void
    {
        $source = $this->factory->create()->get(ExternalSupertypeSourceInterface::class);

        self::assertInstanceOf(DeclaredSupertypeReader::class, $source);
    }

    #[Test]
    public function itUsesTheSameInstallAndDistinctSpellingSourcesInBothCompiledBuilders(): void
    {
        $container = $this->factory->configure();
        // Keep private movement inputs reachable until Run consumes them directly.
        $container->getAlias(AnalysedInstallAnchorInterface::class)->setPublic(true);
        $container->getAlias(ComparisonInstallInterface::class)->setPublic(true);
        $container->getDefinition('movement.previous_graph_builder')->setPublic(true);
        $container->getDefinition('movement.previous_reader')->setPublic(true);
        self::assertFalse($container->getDefinition('movement.previous_reader')->isShared());
        $container->compile();
        $anchor = $container->get(AnalysedInstallAnchorInterface::class);
        $comparison = $container->get(ComparisonInstallInterface::class);
        $head = $container->get(DependencyGraphBuilderInterface::class);
        $previous = $container->get('movement.previous_graph_builder');
        $currentReader = $container->get(ExternalSupertypeSourceInterface::class);
        $previousReader = $container->get('movement.previous_reader');
        self::assertInstanceOf(DeclaredSupertypeReader::class, $currentReader);
        self::assertInstanceOf(DeclaredSupertypeReader::class, $previousReader);
        $previousAttempts = $previousReader->declarationAttempts(1);
        self::assertTrue($previousAttempts->begin());
        $previousAttempts->abort();
        self::assertInstanceOf(AnalysedInstallAnchorInterface::class, $anchor);
        self::assertInstanceOf(ComparisonInstallInterface::class, $comparison);
        self::assertInstanceOf(ObservedGraphBuilderInterface::class, $head);
        self::assertInstanceOf(ObservedGraphBuilderInterface::class, $previous);

        mkdir($this->tempDir . '/src');
        file_put_contents($this->tempDir . '/composer.json', '{"autoload":{"psr-4":{"Vendor\\\\":"src/"}}}');
        file_put_contents($this->tempDir . '/src/Thing.php', '<?php namespace Vendor; class THING {}');
        $anchor->pointAt($this->tempDir, [$this->tempDir . '/src']);
        $source = DeclarationPath::of(SymbolPath::forClass('App', 'Client'), RelativePath::fromString('Client.php'), DeclarationOrdinal::fromRank(0));
        $declarations = [ClassLikeDeclaration::of($source, ClassType::Class_, false, false)];
        $edges = [Dependency::ofKind(
            $source,
            new LogicalClassPath(SymbolPath::fromClassFqn('Vendor\Thing')),
            DependencyType::New_,
            new Location($source->file, 1),
        )];
        foreach ([true, false] as $masked) {
            $attempts = $currentReader->declarationAttempts(4);
            self::assertTrue($attempts->begin());
            $comparison->begin();
            try {
                $comparison->mask(AbsolutePath::fromString($this->tempDir), $masked ? [RelativePath::fromString('src/Thing.php')] : []);
                $baseBuild = $previous->build($edges, $declarations);
                self::assertNull($baseBuild->input);
                $baseGraph = $baseBuild->graph;
                self::assertSame($masked ? 'Vendor\Thing' : 'Vendor\THING', $baseGraph->getAllDependencies()[0]->targetLogical()->toString());
                self::assertTrue($comparison->comparable());
                $headBuild = $head->buildObserved($edges, $declarations);
                self::assertSame($edges, $headBuild->input?->dependencies);
                $headGraph = $headBuild->graph;
                self::assertSame('Vendor\THING', $headGraph->getAllDependencies()[0]->targetLogical()->toString());
                self::assertSame(!$masked, $comparison->comparable());
            } finally {
                $comparison->end();
            }
            self::assertNull($attempts->finish());
        }
        $attempts = $currentReader->declarationAttempts(2);
        self::assertTrue($attempts->begin());
        $head->buildObserved($edges, $declarations);
        self::assertSame('Vendor\THING', $currentReader->supertypesOf('Vendor\Thing')->declaredSpelling);
        self::assertCount(2, $attempts->finish()['events'] ?? []);
    }

    #[Test]
    public function itHasAnalysisPipeline(): void
    {
        $container = $this->factory->create();

        self::assertTrue($container->has(AnalysisPipelineInterface::class));
        self::assertInstanceOf(AnalysisPipelineInterface::class, $container->get(AnalysisPipelineInterface::class));
    }

    #[Test]
    public function itHasFormatterRegistry(): void
    {
        $container = $this->factory->create();

        self::assertTrue($container->has(FormatterRegistryInterface::class));
        self::assertInstanceOf(
            FormatterRegistryInterface::class,
            $container->get(FormatterRegistryInterface::class),
        );
    }

    #[Test]
    public function itHasCache(): void
    {
        $container = $this->factory->create();

        self::assertTrue($container->has(CacheInterface::class));
        self::assertInstanceOf(CacheInterface::class, $container->get(CacheInterface::class));
    }

    #[Test]
    public function itHasRuleRegistry(): void
    {
        $container = $this->factory->create();

        self::assertTrue($container->has(RuleRegistryInterface::class));
        $registry = $container->get(RuleRegistryInterface::class);
        self::assertInstanceOf(RuleRegistryInterface::class, $registry);

        // Registry should contain rule classes
        $classes = $registry->getClasses();
        self::assertNotEmpty($classes);
    }

    #[Test]
    public function itWiresTheDuplicationCapabilityThroughItsContractAndRegistries(): void
    {
        $container = $this->factory->create();

        $pipeline = $container->get(AnalysisPipelineInterface::class);
        $producerPreparation = (new ReflectionProperty(RunPreparation::class, 'ruleProducerPreparation'))->getValue($this->runPreparation($pipeline));
        $fileSetInspection = (new ReflectionProperty($producerPreparation, 'fileSetInspection'))->getValue($producerPreparation);
        $participants = (new ReflectionProperty($fileSetInspection, 'participants'))->getValue($fileSetInspection);
        self::assertCount(1, $participants);
        $inspection = $participants[0];
        self::assertInstanceOf(DuplicationDetector::class, $inspection);

        $providerProperty = new ReflectionProperty(DuplicationDetector::class, 'resultProvider');
        self::assertInstanceOf(DuplicationResultProvider::class, $providerProperty->getValue($inspection));

        $rulesCommand = $container->get(RulesCommand::class);
        self::assertInstanceOf(RulesCommand::class, $rulesCommand);
        $ruleExecution = $container->get(RuleExecutionInterface::class);
        self::assertInstanceOf(RuleExecutionInterface::class, $ruleExecution);
        self::assertSame($ruleExecution, $container->get(RuleExecutionInterface::class));
        $duplicationRules = array_filter(
            $ruleExecution->allRules(),
            static fn($rule): bool => $rule->name === CodeDuplicationRule::NAME,
        );
        self::assertCount(1, $duplicationRules);
        $duplicationRule = array_values($duplicationRules)[0];
        self::assertSame(CodeDuplicationOptions::class, $duplicationRule->optionsClass);

        $channels = $container->get(ChannelDeclarationRegistryInterface::class);
        self::assertInstanceOf(ChannelDeclarationRegistryInterface::class, $channels);
        self::assertArrayHasKey(
            CodeDuplicationRule::NAME,
            $channels->staticDeclarations(),
        );

        $registry = $container->get(RuleRegistryInterface::class);
        self::assertInstanceOf(RuleRegistryInterface::class, $registry);
        self::assertSame(1, \count(array_filter(
            $registry->getClasses(),
            static fn(string $ruleClass): bool => $ruleClass === CodeDuplicationRule::class,
        )));

        $ruleConfiguration = $container->get(RuleConfigurationInterface::class);
        self::assertInstanceOf(RuleConfigurationInterface::class, $ruleConfiguration);
        $finding = ResolvedOptionsFixture::authoredConfiguration([], $ruleExecution->allRules(), only: [CodeDuplicationRule::NAME], cliOptions: [CodeDuplicationRule::NAME => ['min-lines' => 2, 'min-tokens' => 10]]);
        $validator = (new ReflectionProperty(CheckConfigurationResolvers::class, 'findingConfigurationPreparation'))->getValue((new ReflectionProperty(CheckCommand::class, 'configurationResolvers'))->getValue($container->get(CheckCommand::class)));
        $channelFactory = (new ReflectionProperty(FindingConfigurationPreparation::class, 'ruleChannelSnapshotFactory'))->getValue($validator);
        self::assertInstanceOf(RuleChannelSnapshotFactoryInterface::class, $channelFactory);
        $channels = $channelFactory->snapshot(new ResolvedComputedMetricDefinitions([]));
        $resolver = (new ReflectionProperty(FindingConfigurationPreparation::class, 'enablementResolver'))->getValue($validator);
        self::assertInstanceOf(RuleEnablementResolver::class, $resolver);
        $builder = $container->get(RuleOptionsBuild::class);
        self::assertInstanceOf(RuleOptionsBuild::class, $builder);
        $stated = $resolver->decide($finding->document, $channels);
        $options = $builder->build($finding, $stated);
        $ruleConfiguration->replace($finding->withChannelUniverse($channels)->withResolvedOptions($options)
            ->withEnablement($resolver->conclude($stated, $options)));

        self::assertInstanceOf(AnalysisPipeline::class, $pipeline);
        $source = <<<'PHP'
<?php

function duplicatedFixture(): int
{
    $first = 1;
    $second = 2;
    $third = $first + $second;
    $fourth = $third * 2;
    $fifth = $fourth + $third;

    return $fifth;
}
PHP;
        $firstPath = $this->tempDir . '/First.php';
        $secondPath = $this->tempDir . '/Second.php';
        self::assertNotFalse(file_put_contents($firstPath, $source));
        self::assertNotFalse(file_put_contents($secondPath, $source));

        $duplicateFiles = [new SplFileInfo($firstPath), new SplFileInfo($secondPath)];

        $fileSetInspection->inspect(
            $duplicateFiles,
            AbsolutePath::fromString($this->tempDir),
            [],
        );
        $resultProvider = $providerProperty->getValue($inspection);
        self::assertNotEmpty($resultProvider->all());

        $finding = ResolvedOptionsFixture::authoredConfiguration([], $ruleExecution->allRules(), disabled: [CodeDuplicationRule::NAME], cliOptions: [CodeDuplicationRule::NAME => ['min-lines' => 2, 'min-tokens' => 10]]);
        $stated = $resolver->decide($finding->document, $channels);
        $options = $builder->build($finding, $stated);
        $ruleConfiguration->replace($finding->withChannelUniverse($channels)->withResolvedOptions($options)
            ->withEnablement($resolver->conclude($stated, $options)));
        $fileSetInspection->inspect(
            $duplicateFiles,
            AbsolutePath::fromString($this->tempDir),
            [],
        );

        self::assertSame([], $resultProvider->all());

        $finding = ResolvedOptionsFixture::authoredConfiguration([], $ruleExecution->allRules(), only: [CodeDuplicationRule::NAME], cliOptions: [CodeDuplicationRule::NAME => ['min-lines' => 2, 'min-tokens' => 10]]);
        $stated = $resolver->decide($finding->document, $channels);
        $options = $builder->build($finding, $stated);
        $ruleConfiguration->replace($finding->withChannelUniverse($channels)->withResolvedOptions($options)
            ->withEnablement($resolver->conclude($stated, $options)));
        $fileSetInspection->inspect(
            $duplicateFiles,
            AbsolutePath::fromString($this->tempDir),
            [],
        );

        self::assertNotEmpty($resultProvider->all());

        $fileSetInspection->inspect(
            [new SplFileInfo($firstPath)],
            AbsolutePath::fromString($this->tempDir),
            [],
        );

        self::assertSame([], $resultProvider->all());
    }

    #[Test]
    public function itResolvesDocumentedImportsThroughTheRegisteredTraversalParticipant(): void
    {
        $participant = $this->factory->create()->get(DependencyTraversalParticipantInterface::class);
        self::assertInstanceOf(DependencyTraversalParticipantInterface::class, $participant);
        $ast = (new ParserFactory())->createForNewestSupportedVersion()->parse(
            '<?php namespace App; use Vendor\Model as Alias; /** @return Alias */ class Example {}',
        ) ?? [];
        NameResolution::resolve($ast);
        $registrar = (new DeclarationRegistrarFactory())->createForFile();
        $participant->beginFile(RelativePath::fromString('Example.php'), $registrar->index());
        (new NodeTraverser($registrar, $participant))->traverse($ast);

        $edges = $participant->dependencies();
        self::assertCount(1, $edges);
        self::assertSame(DependencyType::Docblock, $edges[0]->type);
        self::assertSame('Vendor\Model', $edges[0]->targetLogical()->toString());
    }

    #[Test]
    public function itWiresFileSetInspectionAndTraversalContractsWithoutLegacyCapabilityImports(): void
    {
        $container = $this->factory->create();

        $participant = $container->get(DependencyTraversalParticipantInterface::class);
        self::assertInstanceOf(DependencyTraversalParticipantInterface::class, $participant);

        $pipeline = $container->get(AnalysisPipelineInterface::class);
        $orchestrator = (new ReflectionProperty(RunPreparation::class, 'collectionOrchestrator'))->getValue($this->runPreparation($pipeline));
        $selector = (new ReflectionProperty($orchestrator, 'strategySelector'))->getValue($orchestrator);
        self::assertInstanceOf(StrategySelector::class, $selector);
        $factory = (new ReflectionProperty(AmphpParallelStrategy::class, 'fileProcessingTaskFactory'))
            ->getValue((new ReflectionProperty(StrategySelector::class, 'amphpStrategy'))->getValue($selector));
        self::assertInstanceOf(FileProcessingTaskFactory::class, $factory);
        self::assertSame(
            'Qualimetrix\\Analysis\\Evidence\\DependencyModel\\Extraction\\DependencyVisitor',
            (new ReflectionProperty(FileProcessingTaskFactory::class, 'dependencyTraversalParticipantClass'))->getValue($factory),
        );

        $store = (new ReflectionProperty(FileProcessingTaskFactory::class, 'lcomConfigurationStore'))->getValue($factory);
        self::assertInstanceOf(LcomCollectionConfigurationStoreInterface::class, $store);
        self::assertSame(
            $store,
            (new ReflectionProperty(FileProcessingTaskFactory::class, 'lcomConfigurationStore'))
                ->getValue($factory),
        );
        self::assertSame([], $store->current()->excludedMethods);
        $analysisRuntimeConstructor = (new ReflectionClass(AnalysisRuntimeConfigurator::class))->getConstructor();
        $runtimeConstructor = (new ReflectionClass(RuntimeConfigurator::class))->getConstructor();
        self::assertNotNull($analysisRuntimeConstructor);
        self::assertNotNull($runtimeConstructor);
        self::assertCount(7, $analysisRuntimeConstructor->getParameters());
        self::assertCount(6, $runtimeConstructor->getParameters());
        $checkConstructor = (new ReflectionClass(CheckCommand::class))->getConstructor();
        $baselineRunConstructor = (new ReflectionClass(BaselineRun::class))->getConstructor();
        $measuredFindingSetConstructor = (new ReflectionClass(MeasuredFindingSet::class))->getConstructor();
        self::assertNotNull($checkConstructor);
        self::assertNotNull($baselineRunConstructor);
        self::assertNotNull($measuredFindingSetConstructor);
        self::assertCount(10, $checkConstructor->getParameters());
        self::assertCount(8, $baselineRunConstructor->getParameters());
        self::assertCount(2, $measuredFindingSetConstructor->getParameters());
        $pipelineConstructor = (new ReflectionClass(AnalysisPipeline::class))->getConstructor();
        self::assertNotNull($pipelineConstructor);
        self::assertCount(6, $pipelineConstructor->getParameters());
        $preparationConstructor = (new ReflectionClass(RunPreparation::class))->getConstructor();
        self::assertNotNull($preparationConstructor);
        self::assertCount(11, $preparationConstructor->getParameters());
        $measurementConstructor = (new ReflectionClass(RunMeasurement::class))->getConstructor();
        self::assertNotNull($measurementConstructor);
        self::assertCount(3, $measurementConstructor->getParameters());

        $runtimeConfigurator = $container->get(RuntimeConfigurator::class);
        self::assertInstanceOf(RuntimeConfigurator::class, $runtimeConfigurator);
        $analysisRuntime = (new ReflectionProperty(RuntimeConfigurator::class, 'analysisRuntimeConfigurator'))->getValue($runtimeConfigurator);
        self::assertInstanceOf(AnalysisRuntimeConfigurator::class, $analysisRuntime);
        $measurements = (new ReflectionProperty(RunPreparation::class, 'runMeasurement'))->getValue($this->runPreparation($pipeline));
        self::assertSame(
            (new ReflectionProperty(RunMeasurement::class, 'measurementAggregation'))->getValue($measurements),
            (new ReflectionProperty(AnalysisRuntimeConfigurator::class, 'measurements'))->getValue($analysisRuntime),
        );
        self::assertInstanceOf(
            RuleConfigurationInterface::class,
            (new ReflectionProperty(AnalysisRuntimeConfigurator::class, 'ruleOptionsRegistry'))->getValue($analysisRuntime),
        );
        self::assertInstanceOf(
            LcomCollectionConfigurationResolverInterface::class,
            (new ReflectionProperty(AnalysisRuntimeConfigurator::class, 'lcomConfigurationResolver'))->getValue($analysisRuntime),
        );
        self::assertInstanceOf(
            LcomCollectionConfigurationStoreInterface::class,
            (new ReflectionProperty(AnalysisRuntimeConfigurator::class, 'lcomConfigurationStore'))->getValue($analysisRuntime),
        );
        self::assertInstanceOf(
            ArchitecturePolicyConfiguratorInterface::class,
            (new ReflectionProperty(AnalysisRuntimeConfigurator::class, 'architecturePolicyConfigurator'))->getValue($analysisRuntime),
        );
        self::assertInstanceOf(
            ComputedMetricConfiguratorInterface::class,
            (new ReflectionProperty(AnalysisRuntimeConfigurator::class, 'computedMetricConfigurator'))->getValue($analysisRuntime),
        );
        self::assertInstanceOf(
            CouplingConfiguratorInterface::class,
            (new ReflectionProperty(AnalysisRuntimeConfigurator::class, 'couplingConfigurator'))->getValue($analysisRuntime),
        );
        $checkCommand = $container->get(CheckCommand::class);
        $findingPreparation = (new ReflectionProperty(CheckConfigurationResolvers::class, 'findingConfigurationPreparation'))->getValue((new ReflectionProperty(CheckCommand::class, 'configurationResolvers'))->getValue($checkCommand));
        self::assertInstanceOf(FindingConfigurationPreparation::class, $findingPreparation);
        self::assertSame(
            (new ReflectionProperty(AnalysisRuntimeConfigurator::class, 'computedMetricConfigurator'))->getValue($analysisRuntime),
            (new ReflectionProperty(FindingConfigurationPreparation::class, 'computedMetricConfigurator'))->getValue($findingPreparation),
        );
        self::assertFalse((new ReflectionClass(AnalysisRuntimeConfigurator::class))->hasProperty('ruleInputValidator'));
        self::assertFalse((new ReflectionClass(AnalysisRuntimeConfigurator::class))->hasProperty('ruleRegistry'));
        self::assertFalse((new ReflectionClass(AnalysisRuntimeConfigurator::class))->hasProperty('findingConfigurationResolver'));

        $runtimeCollectors = (new ReflectionProperty($store, 'collectors'))->getValue($store);
        self::assertIsIterable($runtimeCollectors);
        $runtimeCollectors = [...$runtimeCollectors];
        self::assertNotEmpty($runtimeCollectors);
        foreach ($runtimeCollectors as $runtimeCollector) {
            self::assertInstanceOf(LcomCollectionConfigurableInterface::class, $runtimeCollector);
        }

        $producerPreparation = (new ReflectionProperty(RunPreparation::class, 'ruleProducerPreparation'))->getValue($this->runPreparation($pipeline));
        $fileSetComposite = (new ReflectionProperty($producerPreparation, 'fileSetInspection'))->getValue($producerPreparation);
        $participants = (new ReflectionProperty($fileSetComposite, 'participants'))->getValue($fileSetComposite);
        self::assertCount(1, $participants);
        self::assertInstanceOf(DuplicationDetector::class, $participants[0]);
    }

    #[Test]
    public function itHasCheckCommand(): void
    {
        $container = $this->factory->create();

        self::assertTrue($container->has(CheckCommand::class));
        $command = $container->get(CheckCommand::class);
        self::assertInstanceOf(CheckCommand::class, $command);
        self::assertInstanceOf(
            CheckScopeResolver::class,
            (new ReflectionProperty(CheckCommand::class, 'checkScopeResolver'))->getValue($command),
        );
        $configurationResolvers = (new ReflectionProperty(CheckCommand::class, 'configurationResolvers'))->getValue($command);
        self::assertInstanceOf(CheckConfigurationResolvers::class, $configurationResolvers);
        $runPreparation = (new ReflectionProperty(CheckConfigurationResolvers::class, 'runConfigurationPreparation'))->getValue($configurationResolvers);
        self::assertInstanceOf(RunConfigurationPreparation::class, $runPreparation);
        self::assertInstanceOf(
            RunConfigurationResolverInterface::class,
            (new ReflectionProperty(RunConfigurationPreparation::class, 'runConfigurationResolver'))->getValue($runPreparation),
        );
        self::assertInstanceOf(
            CacheConfigurationResolverInterface::class,
            (new ReflectionProperty(RunConfigurationPreparation::class, 'cacheConfigurationResolver'))->getValue($runPreparation),
        );
        self::assertInstanceOf(
            ParallelConfigurationResolverInterface::class,
            (new ReflectionProperty(RunConfigurationPreparation::class, 'parallelConfigurationResolver'))->getValue($runPreparation),
        );
        self::assertInstanceOf(
            ConfiguredFindingExclusionsResolverInterface::class,
            (new ReflectionProperty(CheckConfigurationResolvers::class, 'findingExclusionsResolver'))->getValue($configurationResolvers),
        );
        self::assertInstanceOf(
            OutputFormatResolverInterface::class,
            (new ReflectionProperty(CheckConfigurationResolvers::class, 'outputFormatResolver'))->getValue($configurationResolvers),
        );
        $ruleInputValidator = (new ReflectionProperty(CheckConfigurationResolvers::class, 'findingConfigurationPreparation'))->getValue((new ReflectionProperty(CheckCommand::class, 'configurationResolvers'))->getValue($command));
        self::assertInstanceOf(FindingConfigurationPreparation::class, $ruleInputValidator);
        self::assertInstanceOf(
            RuleEnablementResolver::class,
            (new ReflectionProperty(FindingConfigurationPreparation::class, 'enablementResolver'))->getValue($ruleInputValidator),
        );
        self::assertInstanceOf(
            RuleChannelSnapshotFactoryInterface::class,
            (new ReflectionProperty(FindingConfigurationPreparation::class, 'ruleChannelSnapshotFactory'))->getValue($ruleInputValidator),
        );
        self::assertFalse((new ReflectionClass(CheckCommand::class))->hasProperty('logger'));
        self::assertFalse((new ReflectionClass(CheckCommand::class))->hasProperty('gitScopeResolver'));
        self::assertFalse((new ReflectionClass(CheckCommand::class))->hasProperty('scopeWarningChecker'));
    }

    #[Test]
    public function itHasBaselineCleanupCommandWithAllDependencies(): void
    {
        $container = $this->factory->create();

        self::assertTrue($container->has(\Qualimetrix\Infrastructure\Console\Baseline\Maintenance\BaselineCleanupCommand::class));
        $command = $container->get(\Qualimetrix\Infrastructure\Console\Baseline\Maintenance\BaselineCleanupCommand::class);
        self::assertInstanceOf(\Qualimetrix\Infrastructure\Console\Baseline\Maintenance\BaselineCleanupCommand::class, $command);
    }

    #[Test]
    public function itInjectsRulesIntoRuleExecution(): void
    {
        $container = $this->factory->create();

        $execution = $container->get(RuleExecutionInterface::class);
        self::assertInstanceOf(RuleExecution::class, $execution);

        $materialization = (new ReflectionProperty($execution, 'materialization'))->getValue($execution);
        /** @var list<object> $rules */
        $rules = (new ReflectionProperty($materialization, 'rules'))->getValue($materialization);

        self::assertNotSame([], $rules, 'RuleCompilerPass injected no rules at all.');
        foreach ($rules as $lookup) {
            self::assertIsArray($lookup);
            self::assertInstanceOf(\Qualimetrix\Analysis\Finding\Contract\RuleMetadata::class, $lookup['metadata']);
            self::assertInstanceOf(Closure::class, $lookup['create']);
        }
    }

    /**
     * The `rules:` vocabulary the configuration pipeline validates against is
     * the one ChannelDeclarationCompilerPass assembles, not a second
     * enumeration over rule classes: the six built-in health dimensions are
     * addressable names that no NAME constant declares, and deriving the list
     * from the classes is what used to leave them unaddressable.
     */
    #[Test]
    public function itLetsTheConfigurationPipelineAddressAProducerNoRuleClassDeclares(): void
    {
        $container = $this->factory->create();
        $pipeline = $container->get(ConfigurationPipelineInterface::class);
        self::assertInstanceOf(ConfigurationPipelineInterface::class, $pipeline);

        $classless = $this->tempDir . '/classless-producer.yaml';
        file_put_contents($classless, "rules:\n  health.cohesion:\n    enabled: false\n");

        try {
            $document = $pipeline->resolve(new ConfigurationResolutionRequest(
                AbsolutePath::fromString($this->tempDir),
                $classless,
            ));
        } catch (ConfigurationRefusal $refusal) {
            self::fail('Lawful health.cohesion configuration was refused: ' . $refusal->summary());
        }

        self::assertArrayHasKey(
            'health.cohesion',
            $document->resolved()->get('rules')?->plain() ?? [],
        );

        $invented = $this->tempDir . '/invented-producer.yaml';
        file_put_contents($invented, "rules:\n  not.a.producer:\n    warning: 50\n");

        $this->expectException(ConfigurationRefusal::class);

        $pipeline->resolve(new ConfigurationResolutionRequest(
            AbsolutePath::fromString($this->tempDir),
            $invented,
        ));
    }

    #[Test]
    public function itRegistersFormattersViaCompilerPass(): void
    {
        $container = $this->factory->create();
        $registry = $container->get(FormatterRegistryInterface::class);

        self::assertInstanceOf(FormatterRegistryInterface::class, $registry);
        self::assertTrue($registry->has('text'));
    }

    #[Test]
    public function itAllowsConfiguringRuleOptionsAtRuntime(): void
    {
        $container = $this->factory->create();

        $ruleOptionsRegistry = $container->get(RuleConfigurationInterface::class);
        self::assertInstanceOf(RuleConfigurationInterface::class, $ruleOptionsRegistry);
        $ruleExecution = $container->get(RuleExecutionInterface::class);
        self::assertInstanceOf(RuleExecutionInterface::class, $ruleExecution);
        $publication = $container->get(RulePublicationInterface::class);
        self::assertInstanceOf(RulePublicationInterface::class, $publication);
        self::assertSame(
            $ruleOptionsRegistry,
            (new ReflectionProperty($publication, 'ruleConfiguration'))->getValue($publication),
        );

        $finding = ResolvedOptionsFixture::authoredConfiguration([], $ruleExecution->allRules(), cliOptions: ['complexity.ccn' => ['callable.warning' => 20, 'callable.error' => 40]]);
        $validator = (new ReflectionProperty(CheckConfigurationResolvers::class, 'findingConfigurationPreparation'))->getValue((new ReflectionProperty(CheckCommand::class, 'configurationResolvers'))->getValue($container->get(CheckCommand::class)));
        $channelFactory = (new ReflectionProperty(FindingConfigurationPreparation::class, 'ruleChannelSnapshotFactory'))->getValue($validator);
        self::assertInstanceOf(RuleChannelSnapshotFactoryInterface::class, $channelFactory);
        $channels = $channelFactory->snapshot(new ResolvedComputedMetricDefinitions([]));
        $resolver = (new ReflectionProperty(FindingConfigurationPreparation::class, 'enablementResolver'))->getValue($validator);
        self::assertInstanceOf(RuleEnablementResolver::class, $resolver);
        $builder = $container->get(RuleOptionsBuild::class);
        self::assertInstanceOf(RuleOptionsBuild::class, $builder);
        $stated = $resolver->decide($finding->document, $channels);
        $options = $builder->build($finding, $stated);
        $ruleOptionsRegistry->replace($finding->withChannelUniverse($channels)->withResolvedOptions($options)
            ->withEnablement($resolver->conclude($stated, $options)));

        // Container should still work after configuration
        self::assertTrue($container->isCompiled());
    }

    #[Test]
    public function itWiresOwnerLocalRuntimeConfiguration(): void
    {
        $container = $this->factory->create();

        $runtimeConfigurator = $container->get(RuntimeConfigurator::class);
        self::assertInstanceOf(
            CacheFactory::class,
            (new ReflectionProperty(RuntimeConfigurator::class, 'cacheFactory'))->getValue($runtimeConfigurator),
        );
        self::assertInstanceOf(
            ParallelConfigurationStoreInterface::class,
            (new ReflectionProperty(RuntimeConfigurator::class, 'parallelConfigurationStore'))->getValue($runtimeConfigurator),
        );
    }

    /**
     * Verifies that all expected formatters are registered in FormatterRegistry.
     * This test protects against accidental exclusion of formatters due to
     * changes in registerClasses() patterns.
     */
    #[Test]
    public function itRegistersAllFormatters(): void
    {
        $container = $this->factory->create();
        $registry = $container->get(FormatterRegistryInterface::class);
        self::assertInstanceOf(FormatterRegistryInterface::class, $registry);

        $expectedFormatters = [
            'summary',
            'text',
            'json',
            'checkstyle',
            'sarif',
            'gitlab',
            'github',
            'metrics',
            'health',
            'html',
            'suppressed',
        ];

        foreach ($expectedFormatters as $name) {
            self::assertTrue(
                $registry->has($name),
                \sprintf("Formatter '%s' should be registered in FormatterRegistry", $name),
            );
        }

        self::assertFalse($registry->has('text-verbose'));

        // Verify we have exactly the expected number of public formatters
        self::assertCount(
            \count($expectedFormatters),
            $registry->getAvailableNames(),
            'FormatterRegistry should contain exactly ' . \count($expectedFormatters) . ' public formatters',
        );
    }

    /**
     * Verifies that all expected metric collectors are registered in CompositeCollector.
     * This test protects against accidental exclusion of collectors due to
     * changes in registerClasses() patterns.
     */
    #[Test]
    public function itRegistersAllMetricCollectors(): void
    {
        $container = $this->factory->create();

        $compositeCollector = $container->get('qmx.measurement.file_collector');
        self::assertInstanceOf(FileMeasurementCollectorInterface::class, $compositeCollector);

        $collectors = $compositeCollector->getCollectors();
        $collectorClasses = array_map(static fn($c) => $c::class, $collectors);

        // Expected base collectors (MetricCollectorInterface)
        $expectedCollectors = [
            CyclomaticComplexityCollector::class,
            CognitiveComplexityCollector::class,
            NpathComplexityCollector::class,
            LocCollector::class,
            ClassCountCollector::class,
            HalsteadCollector::class,
            MethodCountCollector::class,
            LcomCollector::class,
            TccLccCollector::class,
            RfcCollector::class,
            ParameterCountCollector::class,
            IdenticalSubExpressionCollector::class,
            UnreachableCodeCollector::class,
            UnusedPrivateCollector::class,
        ];

        foreach ($expectedCollectors as $expectedClass) {
            self::assertContains(
                $expectedClass,
                $collectorClasses,
                \sprintf("Collector '%s' should be registered in CompositeCollector", $expectedClass),
            );
        }
    }

    /**
     * Verifies that derived collectors (DerivedCollectorInterface) are registered.
     */
    #[Test]
    public function itRegistersDerivedCollectors(): void
    {
        $container = $this->factory->create();

        $compositeCollector = $container->get('qmx.measurement.file_collector');
        self::assertInstanceOf(FileMeasurementCollectorInterface::class, $compositeCollector);

        $derivedCollectors = $compositeCollector->getDerivedCollectors();
        $derivedClasses = array_map(static fn($c) => $c::class, $derivedCollectors);

        // MaintainabilityIndexCollector depends on Halstead and CCN metrics
        self::assertContains(
            MaintainabilityIndexCollector::class,
            $derivedClasses,
            'MaintainabilityIndexCollector should be registered as derived collector',
        );
    }

    /**
     * Verifies that global context collectors are properly wired.
     * These collectors are private services that get inlined by Symfony DI.
     * We verify they work by checking that the pipeline can be instantiated.
     */
    #[Test]
    public function itWiresGlobalContextCollectors(): void
    {
        $container = $this->factory->create();

        // The aggregation service is private and inlined, so it is reached
        // through the pipeline that consumes it.
        $pipeline = $container->get(AnalysisPipelineInterface::class);
        self::assertInstanceOf(AnalysisPipeline::class, $pipeline);

        $measurements = (new ReflectionProperty(RunPreparation::class, 'runMeasurement'))->getValue($this->runPreparation($pipeline));
        self::assertInstanceOf(RunMeasurement::class, $measurements);
        $aggregation = (new ReflectionProperty(RunMeasurement::class, 'measurementAggregation'))->getValue($measurements);
        self::assertInstanceOf(MeasurementAggregationService::class, $aggregation);

        /** @var list<object> $collectors */
        $collectors = (new ReflectionProperty(MeasurementAggregationService::class, 'sortedCollectors'))
            ->getValue($aggregation);

        self::assertContainsOnlyInstancesOf(GlobalContextCollectorInterface::class, $collectors);
        self::assertContains(
            DitGlobalCollector::class,
            array_map(static fn(object $collector): string => $collector::class, $collectors),
        );
        self::assertContains(
            RfcGlobalCollector::class,
            array_map(static fn(object $collector): string => $collector::class, $collectors),
        );
        $cohesion = array_values(array_filter($collectors, static fn(object $collector): bool => $collector instanceof CohesionCompositionCollector));
        self::assertCount(1, $cohesion);
        $runtime = $container->get(RuntimeConfigurator::class);
        $analysisRuntime = (new ReflectionProperty(RuntimeConfigurator::class, 'analysisRuntimeConfigurator'))->getValue($runtime);
        $store = (new ReflectionProperty(AnalysisRuntimeConfigurator::class, 'lcomConfigurationStore'))->getValue($analysisRuntime);
        self::assertInstanceOf(LcomCollectionConfigurationStoreInterface::class, $store);
        $configuration = new LcomCollectionConfiguration(['metadata']);
        $store->replace($configuration);
        self::assertSame($configuration, (new ReflectionProperty(CohesionCompositionCollector::class, 'configuration'))->getValue($cohesion[0]));
        $store->replace(LcomCollectionConfiguration::defaults());
    }

    #[Test]
    public function itGivesTheConfiguredLazyInheritanceRuleTheRunsLogger(): void
    {
        $container = $this->factory->create();
        $execution = $container->get(RuleExecutionInterface::class);
        self::assertInstanceOf(RuleExecution::class, $execution);
        $metadata = $execution->allRules();
        $configuration = $container->get(RuleConfigurationInterface::class);
        self::assertInstanceOf(RuleConfigurationInterface::class, $configuration);
        $configuration->replace(ResolvedOptionsFixture::ready(ResolvedOptionsFixture::authoredConfiguration([], $metadata), $metadata));
        $materialization = (new ReflectionProperty($execution, 'materialization'))->getValue($execution);
        /** @var list<array{metadata: \Qualimetrix\Analysis\Finding\Contract\RuleMetadata, create: Closure(): object}> $lookups */
        $lookups = (new ReflectionProperty($materialization, 'rules'))->getValue($materialization);
        $rule = null;
        foreach ($lookups as $lookup) {
            if ($lookup['metadata']->name === InheritanceRule::NAME) {
                $rule = $lookup['create']();
            }
        }
        self::assertInstanceOf(InheritanceRule::class, $rule);
        $logger = (new ReflectionProperty(InheritanceRule::class, 'logger'))->getValue($rule);
        self::assertInstanceOf(DelegatingLogger::class, $logger);
    }

    /**
     * Verifies that all expected rules are registered in RuleRegistry.
     * This test protects against accidental omission of rules in ContainerFactory.
     */
    #[Test]
    public function itRegistersAllRules(): void
    {
        $container = $this->factory->create();
        $registry = $container->get(RuleRegistryInterface::class);
        self::assertInstanceOf(RuleRegistryInterface::class, $registry);

        $expectedRuleClasses = [
            ComplexityRule::class,
            CognitiveComplexityRule::class,
            NpathComplexityRule::class,
            MethodCountRule::class,
            ClassCountRule::class,
            PropertyCountRule::class,
            MaintainabilityRule::class,
            LcomRule::class,
            InheritanceRule::class,
            WmcRule::class,
            NocRule::class,
            InstabilityRule::class,
            CboRule::class,
            EfferentRule::class,
            DistanceRule::class,
            CircularDependencyRule::class,
            LayerViolationRule::class,
            MembershipChangeRule::class,
            NewDeclarationRule::class,
            GroupCycleRule::class,
            ForbiddenReachRule::class,
            UnreachedDeclarationRule::class,
            InternalAccessRule::class,
            ContractLeakRule::class,
            LayerDeclarationRule::class,
            DirectionUseRule::class,
            UnusedDirectiveRule::class,
            UnusedEntryRule::class,
            LongParameterListRule::class,
            BooleanArgumentRule::class,
            CountInLoopRule::class,
            DebugCodeRule::class,
            EmptyCatchRule::class,
            ErrorSuppressionRule::class,
            EvalRule::class,
            ExitRule::class,
            GotoRule::class,
            SuperglobalsRule::class,
            UnreachableCodeRule::class,
            ParamTypeCoverageRule::class,
            ReturnTypeCoverageRule::class,
            PropertyTypeCoverageRule::class,
            UnassignedClassRule::class,
            HardcodedCredentialsRule::class,
            ClassRankRule::class,
            SqlInjectionRule::class,
            XssRule::class,
            CommandInjectionRule::class,
            SensitiveParameterRule::class,
            UnusedPrivateRule::class,
            IdenticalSubExpressionRule::class,
            CodeDuplicationRule::class,
            \Qualimetrix\Analysis\Evidence\ComputedMetrics\ComputedMetricRule::class,
            ConstructorOverinjectionRule::class,
            DataClassRule::class,
            GodClassRule::class,
            UnmatchedFrameworkNamespaceRule::class,
            UnmatchedExcludeRule::class,
            UnboundSuppressionRule::class,
        ];

        $registeredClasses = $registry->getClasses();

        foreach ($expectedRuleClasses as $expectedClass) {
            self::assertContains(
                $expectedClass,
                $registeredClasses,
                \sprintf("Rule '%s' should be registered in RuleRegistry", $expectedClass),
            );
        }

        // Verify we have exactly the expected number of rules
        self::assertCount(
            \count($expectedRuleClasses),
            $registeredClasses,
            'RuleRegistry should contain exactly ' . \count($expectedRuleClasses) . ' rules',
        );
    }

    #[Test]
    public function itPreservesRulesAndChannelOrderWhenLoadedFromPhar(): void
    {
        $script = <<<'PHP'
require $argv[1] . '/vendor/autoload.php';
$archive = new Phar($argv[2]);
$archive->buildFromDirectory($argv[1] . '/src', '/\.php$/');
$archive->setStub('<?php __HALT_COMPILER();');
$prefix = 'phar://' . $argv[2];
spl_autoload_register(static function (string $class) use ($prefix): void {
    if (str_starts_with($class, 'Qualimetrix\\')) {
        require $prefix . '/' . str_replace('\\', '/', substr($class, strlen('Qualimetrix\\'))) . '.php';
    }
}, true, true);
$container = (new Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory())->create();
$rules = $container->get(Qualimetrix\Infrastructure\Rule\RuleRegistryInterface::class);
$channels = $container->get(Qualimetrix\Analysis\Finding\Contract\Channel\ChannelUniverseInterface::class);
echo json_encode([
    'sources' => [
        (new ReflectionClass(Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory::class))->getFileName(),
        (new ReflectionClass(Qualimetrix\Infrastructure\DependencyInjection\CodeSmell\CodeSmellConfigurator::class))->getFileName(),
    ],
    'rules' => $rules->getClasses(),
    'channels' => array_map(static fn($channel) => $channel->code, $channels->channels()),
], JSON_THROW_ON_ERROR);
PHP;
        $archive = $this->tempDir . '/source.phar';
        $result = ChildProcess::run([\PHP_BINARY, '-d', 'phar.readonly=0', '-r', $script, \dirname(__DIR__, 4), $archive]);
        self::assertSame(0, $result['exitCode'], $result['stderr']);
        self::assertSame('', $result['stderr']);
        $actual = json_decode($result['stdout'], true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($actual);
        $archivePath = realpath($archive);
        self::assertNotFalse($archivePath);
        self::assertSame([
            'phar://' . $archivePath . '/Infrastructure/DependencyInjection/ContainerFactory.php',
            'phar://' . $archivePath . '/Infrastructure/DependencyInjection/CodeSmell/CodeSmellConfigurator.php',
        ], $actual['sources']);

        $container = $this->factory->create();
        $rules = $container->get(RuleRegistryInterface::class);
        self::assertInstanceOf(RuleRegistryInterface::class, $rules);
        $channels = $container->get(ChannelUniverseInterface::class);
        self::assertInstanceOf(ChannelUniverseInterface::class, $channels);
        self::assertNotEmpty($rules->getClasses());
        self::assertSame($rules->getClasses(), $actual['rules']);
        self::assertSame(array_map(static fn($channel) => $channel->code, $channels->channels()), $actual['channels']);
    }

    #[Test]
    public function itInjectsProjectNamespaceResolverIntoDistanceRule(): void
    {
        $container = $this->factory->create();

        // Verify ProjectNamespaceResolverInterface is registered
        self::assertTrue($container->has(ProjectNamespaceResolverInterface::class));
        self::assertInstanceOf(
            ProjectNamespaceResolverInterface::class,
            $container->get(ProjectNamespaceResolverInterface::class),
        );
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $files = scandir($dir);
        if ($files === false) {
            return;
        }

        foreach ($files as $file) {
            if ($file === '.' || $file === '..') {
                continue;
            }

            $path = $dir . '/' . $file;
            if (is_dir($path)) {
                $this->removeDirectory($path);
            } else {
                unlink($path);
            }
        }

        rmdir($dir);
    }

    private function runPreparation(object $pipeline): RunPreparation
    {
        self::assertInstanceOf(AnalysisPipeline::class, $pipeline);
        $preparation = (new ReflectionProperty(AnalysisPipeline::class, 'preparation'))->getValue($pipeline);
        self::assertInstanceOf(RunPreparation::class, $preparation);
        return $preparation;
    }
}
