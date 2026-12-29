<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Baseline\Functional;

use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Qualimetrix\Analysis\Configuration\Contract\Pipeline\ConfigurationPipelineInterface;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationOrigin;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationSource;
use Qualimetrix\Analysis\Evidence\Cohesion\Configuration\LcomCollectionConfigurationResolver;
use Qualimetrix\Analysis\Evidence\Cohesion\Runtime\LcomCollectionConfigurationStore;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Configuration\ComputedMetricConfiguratorInterface;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Definition\ResolvedComputedMetricDefinitions;
use Qualimetrix\Analysis\Evidence\Coupling\Contract\Configuration\CouplingConfiguratorInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricDefinitionCatalogInterface;
use Qualimetrix\Analysis\Finding\Contract\Configuration\FindingConfiguration;
use Qualimetrix\Analysis\Finding\Contract\Configuration\RuleOptionsBuild;
use Qualimetrix\Analysis\Finding\Contract\RuleExecutionInterface;
use Qualimetrix\Analysis\Finding\RuleConfiguration\OptionForms\RuleOptionDocumentForms;
use Qualimetrix\Analysis\Finding\RuleConfiguration\RuleOptionsRegistry;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitecturePolicyConfiguratorInterface;
use Qualimetrix\Analysis\Policy\Baseline\Document\BaselineConflictException;
use Qualimetrix\Analysis\Run\Contract\Configuration\RunConfigurationResolverInterface;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Cache\CacheConfigurationStore;
use Qualimetrix\Infrastructure\Cache\CacheFactory;
use Qualimetrix\Infrastructure\Cache\Contract\CacheConfiguration;
use Qualimetrix\Infrastructure\Cache\Contract\CacheConfigurationResolverInterface;
use Qualimetrix\Infrastructure\Composer\ComposerAutoloadMap;
use Qualimetrix\Infrastructure\Console\Baseline\BaselineCommand;
use Qualimetrix\Infrastructure\Console\Baseline\Coverage\BaselineProjectionCoverage;
use Qualimetrix\Infrastructure\Console\Baseline\Measurement\BaselineRun;
use Qualimetrix\Infrastructure\Console\Baseline\Measurement\MeasuredFindingSet;
use Qualimetrix\Infrastructure\Console\Invocation\Configuration\ConfigurationInputAdapter;
use Qualimetrix\Infrastructure\Console\Progress\ProgressConfigurator;
use Qualimetrix\Infrastructure\Console\Progress\SwitchableProgressReporter;
use Qualimetrix\Infrastructure\Console\Refusal\RefusalPresenter;
use Qualimetrix\Infrastructure\Console\RunSetup\CapabilityState\AnalysisRuntimeConfigurator;
use Qualimetrix\Infrastructure\Console\RunSetup\Finding\FindingConfigurationPreparation;
use Qualimetrix\Infrastructure\Console\RunSetup\RuntimeConfigurator;
use Qualimetrix\Infrastructure\Console\RunTarget\RunTargets;
use Qualimetrix\Infrastructure\Console\RuntimePolicy\RuntimeLimitsController;
use Qualimetrix\Infrastructure\Console\RuntimePolicy\RuntimeLoggerConfigurator;
use Qualimetrix\Infrastructure\Console\Terminal\Diagnostics\ErrorStream;
use Qualimetrix\Infrastructure\Logging\Contract\LoggerFactoryInterface;
use Qualimetrix\Infrastructure\Logging\LoggerHolder;
use Qualimetrix\Infrastructure\Parallel\Contract\ParallelConfiguration;
use Qualimetrix\Infrastructure\Parallel\Contract\ParallelConfigurationResolverInterface;
use Qualimetrix\Infrastructure\Parallel\Runtime\ParallelConfigurationStore;
use Qualimetrix\Infrastructure\Profiler\ProfileSession;
use Qualimetrix\Infrastructure\Rule\ChannelUniverse;
use Qualimetrix\Infrastructure\Rule\RuleRegistryInterface;
use Qualimetrix\Reporting\FindingProjection\Contract\ConfiguredFindingExclusionsResolverInterface;
use Qualimetrix\Tests\Analysis\Finding\Support\ResolvedOptionsFixture;
use ReflectionClass;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Throwable;

/**
 * What a baseline command says when it fails, and what `-v` adds to it.
 *
 * Every one of these exceptions used to be turned into its message and
 * nothing else, on the reasoning that they are the user's to fix. That
 * classification is a guess, and it is wrong exactly when a trace is worth
 * most: a `RuntimeException` can be raised from anywhere in the analysis the
 * command runs, and its message names a symptom rather than a site. So the
 * default output stays a single sentence — nobody wants a trace for a typo'd
 * path — and `-v` is what it was asked for.
 *
 * {@see self::provideRefusals()} covers the command's refusal carrier and its
 * named secondary signal separately: both give code 3 on stderr, and neither
 * ever carries a trace, which is the opposite trade from the rest of this
 * file's cases.
 */
#[CoversClass(BaselineCommand::class)]
final class BaselineCommandFailureReportingTest extends TestCase
{
    #[Test]
    public function itKeepsASuccessfulBaselineCommandSuccessfulWithoutRequiringSignalSupport(): void
    {
        $command = new class ('baseline:probe') extends BaselineCommand {
            protected function doExecute(InputInterface $input, OutputInterface $output): int
            {
                return 0;
            }
        };
        $command->setRefusalPresenter(new RefusalPresenter(new ErrorStream()));
        $tester = new CommandTester($command);

        $tester->execute([]);

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringNotContainsString('Internal error:', $tester->getDisplay());
    }

    /**
     * @return iterable<string, array{Throwable, string, int}>
     */
    public static function provideFailures(): iterable
    {
        yield 'an unreadable baseline envelope' => [
            new RuntimeException('Baseline file not found: b.json'),
            'Baseline file not found: b.json',
            5,
        ];

        yield 'a defect in the tool itself' => [
            new LogicException('the invariant nobody expected to break'),
            'Internal error: the invariant nobody expected to break',
            5,
        ];
    }

    /**
     * The default: one sentence, no trace, and a failing exit code.
     */
    #[Test]
    #[DataProvider('provideFailures')]
    public function itReportsAFailureAsOneSentence(Throwable $thrown, string $expected, int $expectedExit): void
    {
        $tester = self::execute($thrown, verbose: false);

        self::assertSame($expectedExit, $tester->getStatusCode());
        $reported = $tester->getDisplay() . $tester->getErrorOutput();
        self::assertStringContainsString($expected, $reported);
        self::assertStringNotContainsString('Stack trace:', $reported);
    }

    /**
     * Under `-v` the same failure carries the trace.
     */
    #[Test]
    #[DataProvider('provideFailures')]
    public function itAddsTheTraceWhenTheUserAsksForVerbosity(Throwable $thrown, string $expected, int $expectedExit): void
    {
        $tester = self::execute($thrown, verbose: true);

        self::assertSame($expectedExit, $tester->getStatusCode());
        $reported = $tester->getDisplay() . $tester->getErrorOutput();
        self::assertStringContainsString($expected, $reported);
        self::assertStringContainsString('Stack trace:', $reported);
        self::assertStringContainsString(self::class, $reported);
    }

    /**
     * The command's refusal carrier and its named secondary signal both give
     * code 3 on stderr, and neither ever carries a trace — a refusal is the
     * user's to fix, not ours to explain with a stack.
     *
     * @return iterable<string, array{Throwable, string}>
     */
    public static function provideRefusals(): iterable
    {
        yield 'an InvalidArgumentException nothing normalized' => [
            new InvalidArgumentException('Path(s) do not exist: src'),
            'Path(s) do not exist: src',
        ];

        yield 'a configuration that will not load' => [
            ConfigurationRefusal::aboutDocument(
                ConfigurationOrigin::of(ConfigurationSource::ConfigFile, 'qmx.yaml'),
                'qmx.yaml was not found',
            ),
            'Configuration error: qmx.yaml was not found',
        ];
        yield 'a file somebody else rewrote' => [
            new BaselineConflictException('Baseline file b.json changed since it was read'),
            'Environment error: Baseline file b.json changed since it was read',
        ];

    }

    #[Test]
    #[DataProvider('provideRefusals')]
    public function itAnswersARefusalOnStderrWithExitThreeAndNoTrace(Throwable $thrown, string $expected): void
    {
        $tester = self::execute($thrown, verbose: true);

        self::assertSame(3, $tester->getStatusCode());
        self::assertSame('', $tester->getDisplay());
        self::assertStringContainsString($expected, $tester->getErrorOutput());
        self::assertStringNotContainsString('Stack trace:', $tester->getErrorOutput());
    }

    #[Test]
    public function itResetsSharedBaselineRuntimeBeforeConfigurationLoadingFails(): void
    {
        $runtime = self::runtimeConfigurator();
        $runtimeReflection = new ReflectionClass($runtime);
        $analysisRuntime = $runtimeReflection->getProperty('analysisRuntimeConfigurator')->getValue($runtime);
        self::assertInstanceOf(AnalysisRuntimeConfigurator::class, $analysisRuntime);
        $ruleOptions = (new ReflectionClass($analysisRuntime))->getProperty('ruleOptionsRegistry')->getValue($analysisRuntime);
        self::assertInstanceOf(RuleOptionsRegistry::class, $ruleOptions);
        $ruleOptions->replace(ResolvedOptionsFixture::ready(FindingConfiguration::none(), []));
        self::assertNotNull($ruleOptions->enablement());

        $cacheFactory = $runtimeReflection->getProperty('cacheFactory')->getValue($runtime);
        self::assertInstanceOf(CacheFactory::class, $cacheFactory);
        $cacheStore = (new ReflectionClass($cacheFactory))->getProperty('configurationStore')->getValue($cacheFactory);
        self::assertInstanceOf(CacheConfigurationStore::class, $cacheStore);
        $cacheFactory->replaceConfiguration(new CacheConfiguration(AbsolutePath::fromString('/custom-cache'), false));
        $parallelStore = $runtimeReflection->getProperty('parallelConfigurationStore')->getValue($runtime);
        self::assertInstanceOf(ParallelConfigurationStore::class, $parallelStore);
        $parallelStore->replace(new ParallelConfiguration(3));
        $effects = $runtimeReflection->getProperty('effects')->getValue($runtime);
        $profile = (new ReflectionClass($effects))->getProperty('profileSession')->getValue($effects);
        self::assertInstanceOf(ProfileSession::class, $profile);
        $profile->enable();

        $pipeline = self::createStub(ConfigurationPipelineInterface::class);
        $pipeline->method('resolve')->willThrowException(ConfigurationRefusal::aboutDocument(
            ConfigurationOrigin::of(ConfigurationSource::ConfigFile, 'qmx.yaml'),
            'qmx.yaml was not found',
        ));
        $baselineRun = new BaselineRun($runtime, self::withoutConstructor(MeasuredFindingSet::class), self::ruleInputValidator(self::createStub(RuleRegistryInterface::class)), self::configurationInputAdapter($pipeline), new \Qualimetrix\Infrastructure\Console\RunSetup\Execution\RunConfigurationPreparation(self::createStub(RunConfigurationResolverInterface::class), self::createStub(CacheConfigurationResolverInterface::class), self::createStub(ParallelConfigurationResolverInterface::class), self::createStub(\Qualimetrix\Analysis\Run\Contract\Discovery\ProjectFilesInterface::class)), self::createStub(ConfiguredFindingExclusionsResolverInterface::class), new ErrorStream(), self::withoutConstructor(BaselineProjectionCoverage::class));

        try {
            $baselineRun->measure(new ArrayInput([]), new BufferedOutput(), static function (): void {});
            self::fail('Configuration loading must fail.');
        } catch (ConfigurationRefusal) {
            self::assertNull($ruleOptions->enablement());
            self::assertTrue($cacheStore->current()->enabled);
            self::assertNull($parallelStore->current()->workers);
            self::assertFalse($profile->isEnabled());
        }
    }

    private static function execute(Throwable $thrown, bool $verbose): CommandTester
    {
        $command = new class ($thrown) extends BaselineCommand {
            public function __construct(private readonly Throwable $thrown)
            {
                parent::__construct('baseline:throwing-stub');
            }

            protected function doExecute(InputInterface $input, OutputInterface $output): int
            {
                throw $this->thrown;
            }
        };
        $command->setRefusalPresenter(self::refusalPresenter());

        $tester = new CommandTester($command);
        $tester->execute(
            [],
            [
                'capture_stderr_separately' => true,
                ...($verbose ? ['verbosity' => OutputInterface::VERBOSITY_VERBOSE] : []),
            ],
        );

        return $tester;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private static function withoutConstructor(string $class): object
    {
        return (new ReflectionClass($class))->newInstanceWithoutConstructor();
    }

    private static function runtimeConfigurator(): RuntimeConfigurator
    {
        $cacheStore = new CacheConfigurationStore();
        $parallelStore = new ParallelConfigurationStore();
        $ruleOptions = new RuleOptionsRegistry();
        $loggerFactory = self::createStub(LoggerFactoryInterface::class);
        $loggerFactory->method('create')->willReturn(new NullLogger());
        $architecture = self::createStub(ArchitecturePolicyConfiguratorInterface::class);
        $ruleRegistry = self::createStub(RuleRegistryInterface::class);
        $staticChannels = new ChannelUniverse([], [], [], new ResolvedComputedMetricDefinitions([]), ...self::unusedReachPorts());
        $ruleInputValidator = new FindingConfigurationPreparation(
            $staticChannels,
            new RuleOptionsBuild(self::createStub(RuleExecutionInterface::class)),
            self::createStub(ComputedMetricConfiguratorInterface::class),
            ResolvedOptionsFixture::resolver(),
            self::createStub(\Qualimetrix\Analysis\Policy\Architecture\Contract\UnassignedClassLayerRequirementInterface::class),
        );

        $errorStream = new ErrorStream();

        $cacheFactory = new CacheFactory($cacheStore);
        return new RuntimeConfigurator(
            new AnalysisRuntimeConfigurator(
                $ruleOptions,
                new LcomCollectionConfigurationResolver(),
                new LcomCollectionConfigurationStore(),
                $architecture,
                self::createStub(ComputedMetricConfiguratorInterface::class),
                self::createStub(CouplingConfiguratorInterface::class),
                self::createStub(MetricDefinitionCatalogInterface::class),
            ),
            $cacheFactory,
            $parallelStore,
            new \Qualimetrix\Infrastructure\Console\RunSetup\ProjectSourceConfigurator(
                new \Qualimetrix\Infrastructure\Composer\ComposerManifestReader(),
                new \Qualimetrix\Analysis\Evidence\Measurement\Namespace_\ProjectNamespaceResolver(),
                new ComposerAutoloadMap(new \Qualimetrix\Infrastructure\Composer\ComposerManifestReader()),
            ),
            new \Qualimetrix\Infrastructure\Console\RuntimePolicy\RuntimeEffects(new RuntimeLoggerConfigurator($loggerFactory, new LoggerHolder(), $errorStream, new RunTargets($loggerFactory, \Qualimetrix\Infrastructure\Console\Exhaustion\OutOfMemoryHint::register())), new ProgressConfigurator(new SwitchableProgressReporter(), $errorStream), new ProfileSession(), new RuntimeLimitsController(\Qualimetrix\Infrastructure\Console\Exhaustion\OutOfMemoryHint::register()), $cacheFactory),
            new \Qualimetrix\Infrastructure\Console\CacheLifecycle\CacheRunLifecycle($cacheFactory),
        );
    }

    private static function ruleInputValidator(RuleRegistryInterface $rules): FindingConfigurationPreparation
    {
        $staticChannels = new ChannelUniverse([], [], [], new ResolvedComputedMetricDefinitions([]), ...self::unusedReachPorts());

        return new FindingConfigurationPreparation(
            $staticChannels,
            new RuleOptionsBuild(self::createStub(RuleExecutionInterface::class)),
            self::createStub(ComputedMetricConfiguratorInterface::class),
            ResolvedOptionsFixture::resolver(),
            self::createStub(\Qualimetrix\Analysis\Policy\Architecture\Contract\UnassignedClassLayerRequirementInterface::class),
        );
    }

    private static function configurationInputAdapter(
        ConfigurationPipelineInterface $pipeline,
    ): ConfigurationInputAdapter {
        return new ConfigurationInputAdapter(
            new RuleOptionDocumentForms(),
            $pipeline,
            new ErrorStream(),
            self::createStub(\Qualimetrix\Analysis\Finding\Contract\RuleExecutionInterface::class),
        );
    }

    private static function refusalPresenter(): RefusalPresenter
    {
        return new RefusalPresenter(new ErrorStream());
    }

    /** @return array{\Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricReachCatalogInterface, \Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Definition\ComputedMetricReachInterface} */
    private static function unusedReachPorts(): array
    {
        return [
            new class implements \Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricReachCatalogInterface {
                public function metricReach(string $metricKey): \Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricReach
                {
                    throw new LogicException('This fixture does not query measured-metric reach.');
                }
            },
            new class implements \Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Definition\ComputedMetricReachInterface {
                public function reachAt(
                    string $metricName,
                    \Qualimetrix\Core\Symbol\SymbolLevel $level,
                    \Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Definition\ComputedMetricDefinitionCatalogInterface $definitions,
                ): \Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricReach {
                    throw new LogicException('This fixture does not query computed-metric reach.');
                }
            },
        ];
    }
}
