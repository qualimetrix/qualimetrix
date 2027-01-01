<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Finding\Unit;

use Closure;
use LogicException;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationSource;
use Qualimetrix\Analysis\Evidence\Complexity\Cognitive\CognitiveComplexityOptions;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Definition\ResolvedComputedMetricDefinitions;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelDeclaration;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelShape;
use Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel;
use Qualimetrix\Analysis\Finding\Contract\Channel\ProducerDeclaration;
use Qualimetrix\Analysis\Finding\Contract\ConfigurationValidatorInterface;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Location;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Finding\Contract\Rule\Attribute\CliAlias;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\ResolvedRuleOptionValues;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\RuleOptionKeySet;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\RuleOptionSurface;
use Qualimetrix\Analysis\Finding\Contract\Rule\RuleExecutionIdentity;
use Qualimetrix\Analysis\Finding\Contract\Rule\RuleOptionsInterface;
use Qualimetrix\Analysis\Finding\Contract\RuleExecutionInterface;
use Qualimetrix\Analysis\Finding\Contract\RuleMetadata;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Analysis\Finding\Exclusion\RuleNamespaceExclusionProvider;
use Qualimetrix\Analysis\Finding\Exclusion\RulePathExclusionProvider;
use Qualimetrix\Analysis\Finding\FindingPublication;
use Qualimetrix\Analysis\Finding\Rule\RuleInterface;
use Qualimetrix\Analysis\Finding\RuleConfiguration\RuleOptionsRegistry;
use Qualimetrix\Analysis\Finding\RuleExecution;
use Qualimetrix\Analysis\Finding\RuleMaterialization;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Pattern\NamespacePattern;
use Qualimetrix\Core\Pattern\PathPattern;
use Qualimetrix\Core\Pattern\SelectorDefinition;
use Qualimetrix\Core\Pattern\SelectorKind;
use Qualimetrix\Core\Profiler\Contract\ProfilerInterface;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\MetricSubject;
use Qualimetrix\Core\Symbol\SymbolLevel;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Infrastructure\Rule\ChannelUniverse;
use Qualimetrix\Tests\Analysis\Finding\Support\ResolvedOptionsFixture;
use WeakReference;

#[CoversClass(RuleExecution::class)]
#[CoversClass(RuleMaterialization::class)]
#[CoversClass(FindingPublication::class)]
final class RuleExecutionTest extends TestCase
{
    private bool $captureExcludedFindings = true;

    /**
     * Every existing test in this class predates the capture toggle and
     * asserts on `$stats->excludedFindings` directly, so it is enabled by
     * default here; the dedicated toggle tests below explicitly disable it.
     */
    protected function setUp(): void
    {
        $this->captureExcludedFindings = true;
    }

    #[Test]
    public function itAllowsOnlyTheRegisteredHostToAnswerForAClasslessProducer(): void
    {
        $hosted = new ProducerDeclaration('fixture.policy', 'fixture.host', PolicyFixtureOptions::class, 'Hosted measurement');
        $host = $this->createRule('fixture.host', [], observe: static function (AnalysisContext $context): void {
            if ($context->executionIdentity !== null) {
                self::assertTrue($context->expectsPolicy('fixture.policy', 'measurement'));
                $context->recordPolicy('fixture.policy', 'measurement');
            }
        });
        $other = $this->createRule('fixture.other', [], observe: static function (AnalysisContext $context): void {
            self::assertFalse($context->expectsPolicy('fixture.policy', 'measurement'));
        });
        foreach ([[$host, $other], [$other, $host]] as $rules) {
            $execution = $this->createExecution($rules, classlessProducers: [$hosted]);
            self::assertTrue($execution->execute($this->createMinimalContext())->population->policy?->complete);
        }
        $intruder = $this->createRule('fixture.intruder', [], observe: static function (AnalysisContext $context): void {
            if ($context->executionIdentity !== null) {
                $context->recordPolicy('fixture.policy', 'measurement');
            }
        });
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('fixture.policy / measurement');
        $this->createExecution([$intruder, $host], classlessProducers: [$hosted])->execute($this->createMinimalContext());
    }

    #[Test]
    public function itJudgesExplicitPolicyOncePerHeadEvenWithNoPopulationMembers(): void
    {
        $rule = new class implements RuleInterface {
            public ?Closure $during = null;

            public function getName(): string
            {
                return 'fixture.policy';
            }

            public static function getDescription(): string
            {
                return 'Explicit policy test';
            }

            public static function shape(): ChannelShape
            {
                return ChannelShape::Occurrence;
            }

            public static function getOptionsClass(): string
            {
                return PolicyFixtureOptions::class;
            }

            public function analyze(AnalysisContext $context): array
            {
                if ($this->during !== null && $context->expectsPolicy('fixture.policy', 'measurement')) {
                    ($this->during)($context);
                }
                return [];
            }
        };
        $context = $this->createMinimalContext();
        $execution = $this->createExecution([$rule]);
        $missing = $execution->execute($context);
        self::assertTrue($missing->population->isEmpty());
        self::assertSame(1, $missing->population->policy?->unjudged);
        self::assertNull($execution->execute($context, 'fixture.policy')->population->policy);
        $evidence = ['view' => 'api', 'root' => 'src', 'file' => 'src/A.php', 'reason' => 'Generated', 'source' => 'policy.yaml', 'status' => 'active'];
        $rule->during = static function (AnalysisContext $outer) use ($rule, $execution, $evidence): void {
            $rule->during = static fn(AnalysisContext $inner) => $inner->recordPolicy('fixture.policy', 'measurement', ['Gap']);
            $nested = $execution->execute($outer);
            self::assertSame(1, $nested->population->policy?->unjudged);
            $reason = $evidence['reason'];
            $evidence['reason'] = &$reason;
            $outer->recordPolicy('fixture.policy', 'measurement', evidence: [$evidence]);
            $reason = 'Changed after recording';
        };
        $complete = $execution->execute($context);
        self::assertTrue($complete->population->policy?->complete);
        self::assertSame($missing->population->policy, $missing->merge($complete)->population->policy);
        self::assertSame($complete->population->policy, $complete->merge($missing)->population->policy);
        self::assertSame([$evidence], $complete->merge($missing)->population->policy->answers[0]['evidence'] ?? []);
        self::assertSame(1, $execution->execute($context)->population->policy?->unjudged);

        $control = $this->createRule('fixture.control', []);
        $filtered = $this->createExecution([$rule, $control], $this->createConfiguredProvider(['only' => ['fixture.control']]));
        $policy = $filtered->execute($context)->population->policy;
        self::assertNotNull($policy);
        self::assertSame(1, $policy->skipped);
        self::assertStringContainsString('fixture.policy:namespace', $policy->conflicts()[0]);
        self::assertStringContainsString('fixture.control', $policy->conflicts()[0]);
        foreach (['unknown', 'measurement'] as $key) {
            $rule->during = static function (AnalysisContext $context) use ($key): void {
                $context->recordPolicy('fixture.policy', 'measurement');
                $context->recordPolicy('fixture.policy', $key);
            };
            try {
                $execution->execute($context);
                self::fail('Unexpected or duplicate answer accepted.');
            } catch (LogicException $exception) {
                self::assertStringContainsString('fixture.policy / ' . $key, $exception->getMessage());
            }
        }
    }

    #[Test]
    public function itCountsRegisteredUngatedWritersFromEntriesAndCopiesIncludingShortCopies(): void
    {
        $provider = new \Qualimetrix\Analysis\Evidence\Duplication\DuplicationResultProvider();
        $blocks = (new \Qualimetrix\Analysis\Evidence\Duplication\Matching\DuplicateBlockFinder())->find(\Qualimetrix\Tests\Analysis\Evidence\Duplication\Support\SplitSameContentFixture::request());
        self::assertNotEmpty($blocks);
        $provider->replace([...$blocks, new \Qualimetrix\Analysis\Evidence\Duplication\Matching\DuplicateBlock([
            new \Qualimetrix\Analysis\Evidence\Duplication\Matching\DuplicateLocation(RelativePath::fromString('a.php'), 1, 40, 5, 'long'),
            new \Qualimetrix\Analysis\Evidence\Duplication\Matching\DuplicateLocation(RelativePath::fromString('b.php'), 2, 60, 2, 'short'),
        ], 80, str_repeat('a', 64))]);
        $rules = [
            new \Qualimetrix\Analysis\Evidence\Security\DirectSinks\SqlInjectionRule(new \Qualimetrix\Analysis\Evidence\Security\DirectSinks\SecurityPatternOptions()),
            new \Qualimetrix\Analysis\Evidence\Security\HardcodedCredentialsRule(new \Qualimetrix\Analysis\Evidence\Security\HardcodedCredentialsOptions()),
            new \Qualimetrix\Analysis\Evidence\Security\SensitiveParameterRule(new \Qualimetrix\Analysis\Evidence\Security\SensitiveParameterOptions()),
            new \Qualimetrix\Analysis\Evidence\Duplication\CodeDuplicationRule(new \Qualimetrix\Analysis\Evidence\Duplication\CodeDuplicationOptions(error: 5), $provider),
        ];
        $execution = $this->nativePopulationExecution($rules);
        $file = RelativePath::fromString('src/Native.php');
        $repository = new \Qualimetrix\Analysis\Evidence\Measurement\Repository\InMemoryMetricRepository();
        $bag = new \Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag();
        foreach (range(1, 2) as $ordinal) {
            $bag = $bag->withEntry('security.sql_injection', ['subjectKind' => 'file', 'line' => $ordinal, 'superglobal' => ''])->withEntry('security.hardcoded-credentials', ['subjectKind' => 'file', 'line' => $ordinal, 'pattern' => 'variable'])->withEntry('security.sensitive-parameter', ['subjectKind' => 'file', 'line' => $ordinal, 'paramName' => 'password']);
        }
        $repository->add(SymbolPath::forFile($file), $bag, $file, 1);
        $result = $execution->execute(new AnalysisContext($repository));
        $copies = array_sum(array_map(static fn($block): int => \count($block->locations), $provider->all()));
        self::assertSame(6 + $copies, $result->population->judgedCount());
        self::assertSame(0, $result->population->unjudgedCount());
        $covered = array_sum(array_map(static fn($block): int => \count(array_filter($block->locations, static fn($copy): bool => $copy->covered)), $provider->all()));
        self::assertGreaterThan(0, $covered, 'a covered copy is judged without producing a finding');
        self::assertCount(6 + $copies - $covered, $result->produced);
        self::assertSame(['copy-occurrence', 'occurrence', 'occurrence', 'occurrence'], array_column($result->population->judgedCounts(), 'unit'));
        $short = array_values(array_filter($result->produced, static fn(Finding $finding): bool => $finding->location->pathString() === 'b.php'));
        self::assertCount(1, $short);
        self::assertSame(2, $short[0]->metricValue);
        self::assertSame(Severity::Warning, $short[0]->severity);
        $provider->reset();
        $empty = $execution->execute(new AnalysisContext(new \Qualimetrix\Analysis\Evidence\Measurement\Repository\InMemoryMetricRepository()));
        self::assertTrue($empty->population->isEmpty());
        self::assertSame([], $empty->produced);
    }

    #[Test]
    public function itSharesOneDerivedContextAcrossArchitectureConsumersAndFreshExecutions(): void
    {
        $repository = new \Qualimetrix\Analysis\Evidence\Measurement\Repository\InMemoryMetricRepository();
        $nativeGraph = (new \Qualimetrix\Analysis\Evidence\DependencyModel\DependencyGraphBuilder(new \Qualimetrix\Analysis\Evidence\DependencyModel\UnplacedExternalClassSpelling()))->build([], [])->graph;
        $graph = self::createMock(\Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphInterface::class);
        $graph->expects(self::exactly(2))->method('getAllDependencies')->willReturn([]);
        $graph->method('getClassLikeDeclarations')->willReturn([]);
        $configuration = new \Qualimetrix\Analysis\Policy\Architecture\View\ViewDefinition(new \Qualimetrix\Analysis\Policy\Architecture\Layer\LayerRegistry([new \Qualimetrix\Analysis\Policy\Architecture\Layer\LayerDefinition('app', new \Qualimetrix\Analysis\Policy\Architecture\Layer\MembershipSpec(patterns: ['App']))]), new \Qualimetrix\Analysis\Policy\Architecture\Layer\LayerPolicy([]), \Qualimetrix\Analysis\Policy\Architecture\View\CoverageMode::Ignore);
        $processor = \Qualimetrix\Tests\Analysis\Policy\Architecture\Support\ProcessorBuilder::prepared($configuration, $nativeGraph, $repository);
        $lv = new \Qualimetrix\Analysis\Policy\Architecture\LayerViolation\LayerViolationOptions();
        $ua = new \Qualimetrix\Analysis\Policy\Architecture\UnassignedClass\UnassignedClassOptions(\Qualimetrix\Analysis\Policy\Architecture\UnassignedClass\UnassignedClassMode::Warn);
        $ld = new \Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\LayerDeclarationOptions();
        $collector = new \Qualimetrix\Analysis\Policy\Architecture\Observation\LayerEvidenceCollector(static fn() => $lv, static fn() => $ua, static fn() => $ld, $processor, static fn() => new \Qualimetrix\Analysis\Policy\Architecture\InternalAccess\InternalAccessOptions(enabled: false), static fn() => new \Qualimetrix\Analysis\Policy\Architecture\GroupCycle\GroupCycleOptions(enabled: false), static fn() => new \Qualimetrix\Analysis\Policy\Architecture\ContractLeak\ContractLeakOptions(enabled: false));
        $validator = new class implements ConfigurationValidatorInterface {
            /** @var WeakReference<AnalysisContext>|null */
            public ?WeakReference $child = null;
            public ?RuleExecutionIdentity $identity = null;
            public bool $interrupt = false;

            public static function producerRuleName(): string
            {
                return 'architecture.layer-violation';
            }

            public static function shape(): ChannelShape
            {
                return ChannelShape::Occurrence;
            }

            public static function channelDeclarations(): array
            {
                return [];
            }

            public function validate(AnalysisContext $context): array
            {
                $this->child = WeakReference::create($context);
                $this->identity = $context->executionIdentity;
                if ($this->interrupt) {
                    throw new LogicException('Validator failed after collection.');
                }

                return [];
            }
        };
        $execution = $this->nativePopulationExecution([
            new \Qualimetrix\Analysis\Policy\Architecture\LayerViolation\LayerViolationRule($lv, $collector),
            new \Qualimetrix\Analysis\Policy\Architecture\UnassignedClass\UnassignedClassRule($ua, $collector),
            new \Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\LayerDeclarationRule($ld, $collector),
        ], [['producer' => $validator::producerRuleName(), 'create' => static fn() => $validator]]);
        $context = new AnalysisContext($repository, $graph);
        $weak = WeakReference::create($context);
        $views = $processor->getPreparedConfiguration();
        self::assertNotNull($views);
        self::assertTrue($views->startSchedule($context->projectScope, 1));
        $first = $execution->execute($context);
        self::assertNotNull($validator->child);
        self::assertNull($validator->child->get());
        self::assertNotNull($first->executionIdentity);
        self::assertSame($first->executionIdentity, $validator->identity);
        self::assertNull($context->executionIdentity);
        self::assertSame(['queried' => false, 'paths' => []], $views->finishSchedule($context->projectScope, $first->executionIdentity));
        $second = $execution->execute($context);
        self::assertNotNull($second->executionIdentity);
        self::assertNotSame($first->executionIdentity, $second->executionIdentity);
        self::assertNull($first->merge($second)->executionIdentity);
        self::assertNull($views->beginEvidence($context->projectScope, $second->executionIdentity));
        self::assertSame([], $first->produced);
        self::assertSame(1, $first->population->judgedCount());
        self::assertSame(0, $first->population->unjudgedCount());
        self::assertSame('project', $first->population->judgedCounts()[0]['unit']);
        self::assertSame(2, $first->merge($second)->population->judgedCount());
        unset($context);
        gc_collect_cycles();
        self::assertNull($weak->get());

        $processor->prepare($nativeGraph, []);
        $current = $processor->getPreparedConfiguration();
        self::assertNotNull($current);
        $next = new AnalysisContext($repository, $nativeGraph);
        self::assertTrue($current->startSchedule($next->projectScope, 1));
        $validator->interrupt = true;
        try {
            $execution->execute($next);
            self::fail('The failing validator must interrupt execution.');
        } catch (LogicException $failure) {
            $current->abortSchedule();
            self::assertSame('Validator failed after collection.', $failure->getMessage());
        }
        self::assertNotNull($validator->identity);
        self::assertNotSame($second->executionIdentity, $validator->identity);
        self::assertNull($current->finishSchedule($next->projectScope, $validator->identity));
    }

    /**
     * @param list<RuleInterface> $rules
     * @param list<array{producer: string, create: Closure(): ConfigurationValidatorInterface}> $validators
     */
    private function nativePopulationExecution(array $rules, array $validators = []): RuleExecution
    {
        $lookups = array_map(ResolvedOptionsFixture::lookup(...), $rules);
        $metadata = array_column($lookups, 'metadata');
        $declarations = [];
        $channelsByProducer = [];
        foreach ($rules as $rule) {
            $declared = \Qualimetrix\Analysis\Finding\Contract\Rule\ChannelDeclarationReader::read($rule::class);
            $declarations = [...$declarations, ...$declared];
            $channelsByProducer[$rule->getName()] = array_keys($declared);
        }
        $channels = new ChannelUniverse($declarations, $channelsByProducer, array_fill_keys(array_keys($channelsByProducer), false), new ResolvedComputedMetricDefinitions([]), ...self::unusedReachPorts());
        $registry = new RuleOptionsRegistry();
        $registry->replace(ResolvedOptionsFixture::ready(ResolvedOptionsFixture::authoredConfiguration([], $metadata), $metadata, channels: $channels));
        return ResolvedOptionsFixture::executionFromLookups($lookups, self::createStub(ProfilerInterface::class), $registry, $validators);
    }

    #[Test]
    public function itKeepsFreshExecutionPartitionsAndNativeProducedOccurrencesAcrossSelection(): void
    {
        $rules = [new \Qualimetrix\Analysis\Evidence\Security\DirectSinks\SqlInjectionRule(new \Qualimetrix\Analysis\Evidence\Security\DirectSinks\SecurityPatternOptions()), new \Qualimetrix\Analysis\Evidence\CodeSmell\ErrorSuppressionRule(new \Qualimetrix\Analysis\Evidence\CodeSmell\ErrorSuppressionOptions())];
        $lookups = array_map(ResolvedOptionsFixture::lookup(...), $rules);
        $metadata = array_column($lookups, 'metadata');
        $declarations = [];
        $channelsByProducer = [];
        foreach ($rules as $rule) {
            $declarations = [...$declarations, ...$rule::channelDeclarations()];
            $channelsByProducer[$rule->getName()] = [$rule->getName()];
        }
        $channels = new ChannelUniverse($declarations, $channelsByProducer, array_fill_keys(array_keys($channelsByProducer), false), new ResolvedComputedMetricDefinitions([]), ...self::unusedReachPorts());
        $registry = new RuleOptionsRegistry();
        $registry->replace(ResolvedOptionsFixture::ready(ResolvedOptionsFixture::authoredConfiguration([], $metadata), $metadata, channels: $channels));
        $execution = ResolvedOptionsFixture::executionFromLookups($lookups, self::createStub(ProfilerInterface::class), $registry);
        $file = RelativePath::fromString('src/Native.php');
        $repository = new \Qualimetrix\Analysis\Evidence\Measurement\Repository\InMemoryMetricRepository();
        $repository->add(SymbolPath::forFile($file), (new \Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag())->withEntry('security.sql_injection', ['subjectKind' => 'file', 'line' => 1, 'superglobal' => ''])->withEntry('codeSmell.error_suppression', ['subjectKind' => 'file', 'line' => 2]), $file, 1);
        $context = new AnalysisContext($repository);
        $first = $execution->execute($context);
        $second = $execution->execute($context);
        $counterfactual = $execution->execute($context, 'security.sql-injection');
        self::assertCount(2, $first->produced);
        self::assertCount(2, $first->published);
        self::assertSame(2, $first->population->judgedCount());
        self::assertSame(4, $first->merge($second)->population->judgedCount());
        self::assertSame(2, $first->merge($first)->population->judgedCount());
        self::assertCount(1, $counterfactual->produced);
        self::assertSame(1, $counterfactual->population->judgedCount());
        self::assertSame(2, $first->population->judgedCount());
        self::assertSame($repository, $context->metrics);
        $registry->replace(ResolvedOptionsFixture::ready(ResolvedOptionsFixture::authoredConfiguration([], $metadata, disabled: ['security.sql-injection']), $metadata, channels: $channels));
        $disabled = $execution->execute($context);
        self::assertCount(1, $disabled->produced);
        self::assertSame(1, $disabled->population->judgedCount());
        self::assertSame('code-smell.error-suppression', $disabled->population->judgedCounts()[0]['producer']);
    }

    #[Test]
    public function itExecutesWithNoRules(): void
    {
        $provider = $this->createConfiguredProvider();
        $executor = $this->createExecution([], $provider);

        $context = $this->createMinimalContext();

        $result = $executor->execute($context);

        self::assertNotNull($result->executionIdentity);
        self::assertNotSame($result->executionIdentity, $executor->execute($context)->executionIdentity);
        self::assertSame([], $result->published);
        self::assertSame([], $result->produced);
        self::assertTrue($result->exclusions->isEmpty());
        self::assertSame([], self::activeRules($executor));
        self::assertCount(0, $executor->allRules());
    }

    #[Test]
    public function itPublishesRuleMetadataWithExactAliasMappingWithoutConcreteRuleInstances(): void
    {
        $execution = $this->createExecution([new RuleMetadataFixtureRule()]);

        self::assertEquals([
            new \Qualimetrix\Analysis\Finding\Contract\RuleMetadata(
                name: 'fixture.metadata',
                optionsClass: RuleExecutionFixtureOptions::class,
                description: 'Metadata fixture',
                aliases: ['fixture-threshold' => 'warning'],
                active: true,
            ),
        ], $execution->allRules());
    }

    #[Test]
    public function itExclusionStatsAreEmptyWhenNoRulesRan(): void
    {
        $provider = $this->createConfiguredProvider();
        $executor = $this->createExecution([], $provider);

        $stats = $executor->execute($this->createMinimalContext())->exclusions;

        self::assertTrue($stats->isEmpty());
        self::assertSame(0, $stats->totalNamespaceExclusions());
        self::assertSame(0, $stats->totalPathExclusions());
        self::assertSame([], $stats->excludedFindings);
    }

    #[Test]
    public function itExclusionStatsAreZeroWhenNoExclusionsConfigured(): void
    {
        $finding = $this->createFindingWithNamespace('rule1', 'App\\Core');
        $rule = $this->createRule('rule1', [$finding]);

        $provider = $this->createConfiguredProvider();
        $executor = $this->createExecution([$rule], $provider);

        $result = $executor->execute($this->createMinimalContext());
        $findings = $result->published;
        $stats = $result->exclusions;

        self::assertCount(1, $findings);
        self::assertTrue($stats->isEmpty());
        self::assertSame([], $stats->excludedFindings);
    }

    #[Test]
    public function itNamespaceExclusionIncrementsStatsPerRule(): void
    {
        $excludedFinding = $this->createFindingWithNamespace('rule1', 'App\\Tests');
        $includedFinding = $this->createFindingWithNamespace('rule1', 'App\\Core');

        $rule = $this->createRule('rule1', [$excludedFinding, $includedFinding]);

        $exclusionProvider = new RuleNamespaceExclusionProvider();
        $exclusionProvider->setExclusions('rule1', [$this->namespaceSubtree('App\\Tests')]);

        $registry = new RuleOptionsRegistry(exclusionProvider: $exclusionProvider);
        $provider = $this->createConfiguredProvider();
        $executor = $this->createExecution([$rule], $registry);

        $result = $executor->execute($this->createMinimalContext());
        $findings = $result->published;
        $stats = $result->exclusions;

        self::assertCount(1, $findings);
        self::assertFalse($stats->isEmpty());
        self::assertSame(['rule1' => 1], $stats->namespaceExclusionsByRule);
        self::assertSame([], $stats->pathExclusionsByRule);
        self::assertSame(1, $stats->totalNamespaceExclusions());
        self::assertSame(0, $stats->totalPathExclusions());
        self::assertSame([$excludedFinding], $stats->excludedFindings);
    }

    #[Test]
    public function itPathExclusionIncrementsStatsPerRule(): void
    {
        $excludedFinding = $this->createFindingWithFile('rule1', 'src/Generated/Model.php');
        $includedFinding = $this->createFindingWithFile('rule1', 'src/Core/Service.php');

        $rule = $this->createRule('rule1', [$excludedFinding, $includedFinding]);

        $pathExclusionProvider = new RulePathExclusionProvider();
        $pathExclusionProvider->setExclusions('rule1', [$this->pathSubtree('src/Generated')]);

        $registry = new RuleOptionsRegistry(pathExclusionProvider: $pathExclusionProvider);
        $provider = $this->createConfiguredProvider();
        $executor = $this->createExecution([$rule], $registry);

        $result = $executor->execute($this->createMinimalContext());
        $findings = $result->published;
        $stats = $result->exclusions;

        self::assertCount(1, $findings);
        self::assertSame(['rule1' => 1], $stats->pathExclusionsByRule);
        self::assertSame([], $stats->namespaceExclusionsByRule);
        self::assertSame(1, $stats->totalPathExclusions());
        self::assertSame([$excludedFinding], $stats->excludedFindings);
    }

    #[Test]
    public function itExclusionStatsBreakDownByRuleNameSeparately(): void
    {
        $v1 = $this->createFindingWithNamespace('rule1', 'App\\Tests');
        $v2 = $this->createFindingWithNamespace('rule2', 'App\\Tests');

        $rule1 = $this->createRule('rule1', [$v1]);
        $rule2 = $this->createRule('rule2', [$v2]);

        $exclusionProvider = new RuleNamespaceExclusionProvider();
        $exclusionProvider->setExclusions('rule1', [$this->namespaceSubtree('App\\Tests')]);
        $exclusionProvider->setExclusions('rule2', [$this->namespaceSubtree('App\\Tests')]);

        $registry = new RuleOptionsRegistry(exclusionProvider: $exclusionProvider);
        $provider = $this->createConfiguredProvider();
        $executor = $this->createExecution([$rule1, $rule2], $registry);

        $stats = $executor->execute($this->createMinimalContext())->exclusions;

        self::assertSame(['rule1' => 1, 'rule2' => 1], $stats->namespaceExclusionsByRule);
        self::assertSame(2, $stats->totalNamespaceExclusions());
    }

    #[Test]
    public function itExclusionStatsAreResetOnEachExecuteCall(): void
    {
        $excludedFinding = $this->createFindingWithNamespace('rule1', 'App\\Tests');
        $rule = $this->createRule('rule1', [$excludedFinding]);

        $exclusionProvider = new RuleNamespaceExclusionProvider();
        $exclusionProvider->setExclusions('rule1', [$this->namespaceSubtree('App\\Tests')]);

        $registry = new RuleOptionsRegistry(exclusionProvider: $exclusionProvider);
        $provider = $this->createConfiguredProvider();
        $executor = $this->createExecution([$rule], $registry);

        // Two consecutive execute() calls on the same executor: if the running
        // executor accumulated counts instead of resetting them, the second
        // call would report 2 instead of 1.
        $first = $executor->execute($this->createMinimalContext());
        self::assertSame(1, $first->exclusions->totalNamespaceExclusions());

        $second = $executor->execute($this->createMinimalContext());
        self::assertSame(1, $second->exclusions->totalNamespaceExclusions());
        self::assertCount(1, $second->exclusions->excludedFindings);
    }

    #[Test]
    public function itExecutesWithAllRulesEnabled(): void
    {
        $finding1 = $this->createFinding('rule1');
        $finding2 = $this->createFinding('rule2');

        $rule1 = $this->createRule('rule1', [$finding1]);
        $rule2 = $this->createRule('rule2', [$finding2]);

        $provider = $this->createConfiguredProvider();
        $executor = $this->createExecution([$rule1, $rule2], $provider);

        $context = $this->createMinimalContext();
        $findings = $executor->execute($context)->published;

        self::assertCount(2, $findings);
        self::assertSame($finding1, $findings[0]);
        self::assertSame($finding2, $findings[1]);
        self::assertCount(2, $executor->allRules());
    }

    #[Test]
    public function itFiltersDisabledRulesDuringExecute(): void
    {
        $finding1 = $this->createFinding('rule1');
        $finding2 = $this->createFinding('rule2');

        $rule1 = $this->createRule('rule1', [$finding1]);
        $rule2 = $this->createRule('rule2', [$finding2]);

        $config = ['disabled' => ['rule1']];
        $provider = $this->createConfiguredProvider($config);
        $executor = $this->createExecution([$rule1, $rule2], $provider);

        $context = $this->createMinimalContext();
        $findings = $executor->execute($context)->published;

        self::assertCount(1, $findings);
        self::assertSame($finding2, $findings[0]);
    }

    #[Test]
    public function itExecutesWithOnlyRulesFilter(): void
    {
        $finding1 = $this->createFinding('rule1');
        $finding2 = $this->createFinding('rule2');
        $finding3 = $this->createFinding('rule3');

        $rule1 = $this->createRule('rule1', [$finding1]);
        $rule2 = $this->createRule('rule2', [$finding2]);
        $rule3 = $this->createRule('rule3', [$finding3]);

        $config = ['only' => ['rule1', 'rule3']];
        $provider = $this->createConfiguredProvider($config);
        $executor = $this->createExecution([$rule1, $rule2, $rule3], $provider);

        $context = $this->createMinimalContext();
        $findings = $executor->execute($context)->published;

        self::assertCount(2, $findings);
        self::assertSame($finding1, $findings[0]);
        self::assertSame($finding3, $findings[1]);
    }

    #[Test]
    public function itGetActiveRulesReturnsOnlyEnabled(): void
    {
        $rule1 = $this->createRule('enabled-rule', []);
        $rule2 = $this->createRule('disabled-rule', []);

        $config = ['disabled' => ['disabled-rule']];
        $provider = $this->createConfiguredProvider($config);
        $executor = $this->createExecution([$rule1, $rule2], $provider);

        $activeRules = self::activeRules($executor);

        self::assertCount(1, $activeRules);
        self::assertSame('enabled-rule', $activeRules[0]->name);
    }

    #[Test]
    public function itGetTotalRulesCountIncludesDisabled(): void
    {
        $rule1 = $this->createRule('rule1', []);
        $rule2 = $this->createRule('rule2', []);

        $config = ['disabled' => ['rule1']];
        $provider = $this->createConfiguredProvider($config);
        $executor = $this->createExecution([$rule1, $rule2], $provider);

        self::assertCount(2, $executor->allRules());
        self::assertCount(1, self::activeRules($executor));
    }

    #[Test]
    public function itExecutesWithIterableRules(): void
    {
        $finding = $this->createFinding('rule1');
        $rule = $this->createRule('rule1', [$finding]);

        $generator = (function () use ($rule) {
            yield $rule;
        })();

        $provider = $this->createConfiguredProvider();
        $executor = $this->createExecution($generator, $provider);

        $context = $this->createMinimalContext();
        $findings = $executor->execute($context)->published;

        self::assertCount(1, $findings);
        self::assertCount(1, $executor->allRules());
    }

    #[Test]
    public function itRefusesAnOnlyFilterWhoseOnlyProducerWasDisabled(): void
    {
        $finding = $this->createFinding('rule1');
        $rule = $this->createRule('rule1', [$finding]);

        $config = ['disabled' => ['rule1'], 'only' => ['rule1']];
        $provider = $this->createConfiguredProvider($config);
        try {
            $this->createExecution([$rule], $provider);
            self::fail('An only filter with no live cell must be refused.');
        } catch (ConfigurationRefusal $refusal) {
            self::assertSame(
                'Rule selection is empty: "rule1": disabled_rules[0]: rule1 (configuration file "/project/qmx.yaml"); only_rules / --only-rule narrows and does not enable.',
                $refusal->summary(),
            );
            self::assertSame(ConfigurationSource::ConfigFile, $refusal->sources()[0]->source());
            self::assertSame('/project/qmx.yaml', $refusal->sources()[0]->locator());
            self::assertSame(['only_rules'], $refusal->position()?->segments);
        }
    }

    // --- Narrowed execution tests ($restrictToProducer) ---

    /**
     * `$restrictToProducer` intersects the run's own selection; it never
     * overrides it. A producer the configuration disabled must stay silent
     * even when the narrowing names it by its exact name — otherwise a
     * threshold audit's counterfactual could re-enable a rule the run itself
     * turned off.
     */
    #[Test]
    public function itDoesNotExecuteAProducerDisabledByConfigurationEvenWhenNarrowingNamesIt(): void
    {
        $finding = $this->createFinding('rule1');
        $rule = $this->createRule('rule1', [$finding]);

        $provider = $this->createConfiguredProvider(['disabled' => ['rule1']]);
        $executor = $this->createExecution([$rule], $provider);

        $result = $executor->execute($this->createMinimalContext(), 'rule1');

        self::assertSame([], $result->produced);
        self::assertSame([], $result->published);
    }

    /**
     * Narrowing also filters `published()`, not only which rule instances
     * run: a rule sharing one class across several classless producers keeps
     * running because one of them is the restricted producer, but only that
     * producer's findings may come out the other end.
     *
     * Modelled with two declared classless producers hosted by the same
     * instance — the computed-metric family's actual shape — rather than
     * through a `RuleChannelRegistryInterface` that maps the instance's own
     * name to those channels: {@see RuleMaterialization::activeRules()} narrows by
     * exact producer-name equality, so an instance runs under narrowing only
     * through its own name or {@see RuleMaterialization::hostsAnEnabledProducer()}.
     *
     * A `$channelIdentity` is wired for the same reason `FindingConfigurator`
     * wires one in production: {@see FindingPublication::published()} narrows by
     * comparing `$producer` — resolved through
     * {@see FindingPublication::producerOf()} — against the restricted name, and
     * without an identity view `producerOf()` falls back to the *instance's*
     * name (`computed.health`), which would never equal either classless
     * producer and silently empty `published` regardless of which one was
     * asked for.
     */
    #[Test]
    public function itRestrictsPublishedFindingsToTheNarrowedProducerNotJustWhichRulesRun(): void
    {
        $complexity = $this->createFinding('computed.health', code: 'health.complexity');
        $cohesion = $this->createFinding('computed.health', code: 'health.cohesion');
        $rule = $this->createRule('computed.health', [$complexity, $cohesion]);

        $executor = $this->createExecution(
            [$rule],
            $this->createConfiguredProvider(),
            classlessProducers: [
                new ProducerDeclaration(
                    name: 'health.complexity',
                    hostRuleName: 'computed.health',
                    optionsClass: RuleExecutionFixtureOptions::class,
                    description: 'Complexity health, hosted by computed.health',
                ),
                new ProducerDeclaration(
                    name: 'health.cohesion',
                    hostRuleName: 'computed.health',
                    optionsClass: RuleExecutionFixtureOptions::class,
                    description: 'Cohesion health, hosted by computed.health',
                ),
            ],
        );

        $result = $executor->execute($this->createMinimalContext(), 'health.complexity');

        // produced is untouched by narrowing — it is what the rule instance
        // that ran actually returned, both channels included.
        self::assertSame([$complexity, $cohesion], $result->produced);
        self::assertSame([$complexity], $result->published);
    }

    /**
     * The `published()` half of the same guarantee {@see RuleMaterialization::activeRules()}
     * gives {@see itDoesNotExecuteAProducerWhoseChannelCodeCollidesWithTheNarrowedName()}:
     * a configuration validator can legitimately publish a finding whose true
     * producer differs from the rule instance it ran inside
     * ({@see FindingPublication::published()}'s own docblock), so `$producer` here
     * is not always `$ruleName`. Narrowing to `ruleA` must not keep a finding
     * whose real producer is `ruleB`, even when `ruleB`'s channel happens to
     * be coded `ruleA`.
     */
    #[Test]
    public function itDoesNotPublishAFindingWhoseProducerCollidesWithTheNarrowedNameByChannelCodeAlone(): void
    {
        $finding = $this->createFinding('ruleB', code: 'ruleA');
        $rule = $this->createRule('ruleA', [$finding]);

        $executor = $this->createExecution(
            [$rule],
            $this->createConfiguredProvider(),
            classlessProducers: [new ProducerDeclaration(
                name: 'ruleB',
                hostRuleName: 'ruleA',
                optionsClass: RuleExecutionFixtureOptions::class,
                description: 'Channel owner',
            )],
            producerByChannel: ['ruleA' => 'ruleB'],
        );

        $result = $executor->execute($this->createMinimalContext(), 'ruleA');

        self::assertSame(
            [],
            $result->published,
            'a finding whose true producer is "ruleB" must not publish under a sweep narrowed to "ruleA",'
            . ' even though the finding\'s own channel is coded "ruleA"',
        );
    }

    /**
     * `--only-rule health.typing` names a producer with no rule class of its
     * own; the instance that hosts it must still run, and an unrelated
     * instance must not, which is the pair of facts a single-instance fixture
     * cannot show.
     */
    #[Test]
    public function itExecutesTheHostOfAClasslessProducerWhenNarrowingNamesThatProducer(): void
    {
        $typingFinding = $this->createFinding('typing.health', code: 'health.typing');
        $host = $this->createRule('typing.health', [$typingFinding]);

        $otherFinding = $this->createFinding('other.rule');
        $other = $this->createRule('other.rule', [$otherFinding]);

        $classlessProducer = new ProducerDeclaration(
            name: 'health.typing',
            hostRuleName: 'typing.health',
            optionsClass: RuleExecutionFixtureOptions::class,
            description: 'Typing health, hosted by typing.health',
        );

        $executor = $this->createExecution(
            [$host, $other],
            $this->createConfiguredProvider(),
            classlessProducers: [$classlessProducer],
        );

        $result = $executor->execute($this->createMinimalContext(), 'health.typing');

        self::assertSame([$typingFinding], $result->produced);
    }

    /**
     * The narrowing addresses one producer by exact name, not by the broader
     * "selector" grammar `--only-rule` accepts: a selector also matches a
     * producer by any channel it publishes, and `ruleB` here publishes a
     * channel coded exactly `ruleA`. Narrowing to `ruleA` must run only
     * `ruleA`, never `ruleB` on account of that channel-code coincidence.
     */
    #[Test]
    public function itDoesNotExecuteAProducerWhoseChannelCodeCollidesWithTheNarrowedName(): void
    {
        $findingA = $this->createFinding('ruleA');
        $ruleA = $this->createRule('ruleA', [$findingA]);

        $findingB = $this->createFinding('ruleB', code: 'ruleA');
        $ruleB = $this->createRule('ruleB', [$findingB]);

        $executor = $this->createExecution([$ruleA, $ruleB], $this->createConfiguredProvider());

        $result = $executor->execute($this->createMinimalContext(), 'ruleA');

        self::assertSame(
            [$findingA],
            $result->produced,
            'narrowing to "ruleA" must not run "ruleB" merely because it publishes a channel coded "ruleA"',
        );
    }

    // --- Group selector tests ---

    #[Test]
    public function itExecutesWithGroupDisable(): void
    {
        $v1 = $this->createFinding('complexity.ccn', code: 'complexity.ccn');
        $v2 = $this->createFinding('complexity.cognitive', code: 'complexity.cognitive');
        $v3 = $this->createFinding('size.method-count', code: 'size.method-count');

        $rule1 = $this->createRule('complexity.ccn', [$v1]);
        $rule2 = $this->createRule('complexity.cognitive', [$v2]);
        $rule3 = $this->createRule('size.method-count', [$v3]);

        // Disable the whole complexity group — the group form is explicit now
        $config = ['disabled' => ['complexity.*']];
        $provider = $this->createConfiguredProvider($config);
        $executor = $this->createExecution([$rule1, $rule2, $rule3], $provider);

        $context = $this->createMinimalContext();
        $findings = $executor->execute($context)->published;

        self::assertCount(1, $findings);
        self::assertSame('size.method-count', $findings[0]->ruleName);
    }

    #[Test]
    public function itFiltersFindingsByCodeDuringExecute(): void
    {
        $methodFinding = $this->createFinding('complexity.ccn', code: 'complexity.cyclomatic.callable');
        $classFinding = $this->createFinding('complexity.ccn', code: 'complexity.cyclomatic.class');

        $rule = $this->createHierarchicalRule(
            'complexity.ccn',
            [SymbolLevel::Callable, SymbolLevel::Class_],
            [
                SymbolLevel::Callable->value => [$methodFinding],
                SymbolLevel::Class_->value => [$classFinding],
            ],
        );

        // Disable only class-level findings
        $config = ['disabled' => ['complexity.cyclomatic.class']];
        $provider = $this->createConfiguredProvider($config);
        $executor = $this->createExecution([$rule], $provider);

        $context = $this->createMinimalContext();
        $findings = $executor->execute($context)->published;

        self::assertCount(1, $findings);
        self::assertSame($methodFinding, $findings[0]);
    }

    #[Test]
    public function itGetActiveRulesWithAGroupOnlySelector(): void
    {
        $rule1 = $this->createRule('complexity.ccn', []);
        $rule2 = $this->createRule('complexity.cognitive', []);
        $rule3 = $this->createRule('size.method-count', []);

        $config = ['only' => ['complexity.*']];
        $provider = $this->createConfiguredProvider($config);
        $executor = $this->createExecution([$rule1, $rule2, $rule3], $provider);

        $activeRules = self::activeRules($executor);

        self::assertCount(2, $activeRules);
    }

    #[Test]
    public function itRefusesABarePrefixInsteadOfTreatingItAsAGroup(): void
    {
        $rule1 = $this->createRule('complexity.ccn', []);
        $rule2 = $this->createRule('complexity.cognitive', []);

        $provider = $this->createConfiguredProvider(['only' => ['complexity']]);
        try {
            $this->createExecution([$rule1, $rule2], $provider);
            self::fail('A bare prefix is not a group selector.');
        } catch (ConfigurationRefusal $refusal) {
            self::assertSame('Rule selector "complexity" does not match any registered producer or channel. Write "complexity.*" to select its descendants.', $refusal->summary());
        }
    }

    #[Test]
    public function itKeepsComputedFindingsWhenOnlyTheProducerRuleIsSelected(): void
    {
        $finding = $this->createFinding('computed.health', code: 'health.complexity');
        $rule = $this->createRule('computed.health', [$finding]);
        $executor = $this->createExecution(
            [$rule],
            $this->createConfiguredProvider(['only' => ['computed.health']]),
        );

        self::assertSame([$finding], $executor->execute($this->createMinimalContext())->published);
    }

    #[Test]
    public function itRunsTheComputedProducerWhenOnlyItsCodeIsSelected(): void
    {
        $complexity = $this->createFinding('computed.health', code: 'health.complexity');
        $cohesion = $this->createFinding('computed.health', code: 'health.cohesion');
        $rule = $this->createRule('computed.health', [$complexity, $cohesion]);
        $provider = $this->createConfiguredProvider(['only' => ['health.complexity']]);
        $executor = $this->createExecution(
            [$rule],
            $provider,
        );

        self::assertSame([$complexity], $executor->execute($this->createMinimalContext())->published);
        self::assertSame(['computed.health'], array_map(
            static fn($metadata): string => $metadata->name,
            self::activeRules($executor),
        ));
    }

    // --- Hierarchical rules tests ---

    #[Test]
    public function itExecutesHierarchicalRuleWithAllLevelsEnabled(): void
    {
        $methodFinding = $this->createFinding('complexity', code: 'complexity.callable');
        $classFinding = $this->createFinding('complexity', code: 'complexity.class');

        $rule = $this->createHierarchicalRule(
            'complexity',
            [SymbolLevel::Callable, SymbolLevel::Class_],
            [
                SymbolLevel::Callable->value => [$methodFinding],
                SymbolLevel::Class_->value => [$classFinding],
            ],
        );

        $provider = $this->createConfiguredProvider();
        $executor = $this->createExecution([$rule], $provider);

        $context = $this->createMinimalContext();
        $findings = $executor->execute($context)->published;

        self::assertCount(2, $findings);
        self::assertContains($methodFinding, $findings);
        self::assertContains($classFinding, $findings);
    }

    #[Test]
    public function itExecutesHierarchicalRuleWithSpecificCodeDisabled(): void
    {
        $methodFinding = $this->createFinding('complexity', code: 'complexity.callable');
        $classFinding = $this->createFinding('complexity', code: 'complexity.class');

        $rule = $this->createHierarchicalRule(
            'complexity',
            [SymbolLevel::Callable, SymbolLevel::Class_],
            [
                SymbolLevel::Callable->value => [$methodFinding],
                SymbolLevel::Class_->value => [$classFinding],
            ],
        );

        // Disable class-level findings via code filtering
        $config = ['disabled' => ['complexity.class']];
        $provider = $this->createConfiguredProvider($config);
        $executor = $this->createExecution([$rule], $provider);

        $context = $this->createMinimalContext();
        $findings = $executor->execute($context)->published;

        // Only method level should pass through
        self::assertCount(1, $findings);
        self::assertSame($methodFinding, $findings[0]);
    }

    /**
     * Channel selection is outside the exclusion account by decision, not by
     * omission: a finding the selection removed stays in `$produced`, leaves
     * `$published`, and is booked nowhere in `$exclusions` — even when the
     * account is capturing, so that the two removal paths of one loop cannot
     * be read as one.
     */
    #[Test]
    public function itKeepsASelectedOutFindingInProducedAndOutOfTheExclusionAccount(): void
    {
        $this->captureExcludedFindings = true;
        $methodFinding = $this->createFinding('complexity', code: 'complexity.callable');
        $classFinding = $this->createFinding('complexity', code: 'complexity.class');

        $rule = $this->createHierarchicalRule(
            'complexity',
            [SymbolLevel::Callable, SymbolLevel::Class_],
            [
                SymbolLevel::Callable->value => [$methodFinding],
                SymbolLevel::Class_->value => [$classFinding],
            ],
        );

        $result = $this->createExecution([$rule], $this->createConfiguredProvider(['disabled' => ['complexity.class']]))
            ->execute($this->createMinimalContext());

        self::assertContains($classFinding, $result->produced);
        self::assertNotContains($classFinding, $result->published);
        self::assertTrue($result->exclusions->isEmpty());
        self::assertSame([], $result->exclusions->excludedFindings);
        self::assertSame([], $result->exclusions->attributions);
        self::assertSame([[
            'finding' => $classFinding,
            'suppressor' => 'disabled_rules[0]: complexity.class (configuration file "/project/qmx.yaml")',
        ]], $result->selection->removed);
    }

    #[Test]
    public function itExecutesHierarchicalRuleWithEntireRuleDisabled(): void
    {
        $rule = $this->createHierarchicalRule(
            'complexity',
            [SymbolLevel::Callable, SymbolLevel::Class_],
            [
                SymbolLevel::Callable->value => [$this->createFinding('complexity', code: 'complexity.callable')],
                SymbolLevel::Class_->value => [$this->createFinding('complexity', code: 'complexity.class')],
            ],
        );

        // Disable entire rule
        $config = ['disabled' => ['complexity']];
        $provider = $this->createConfiguredProvider($config);
        $executor = $this->createExecution([$rule], $provider);

        $context = $this->createMinimalContext();
        $findings = $executor->execute($context)->published;

        self::assertSame([], $findings);
    }

    #[Test]
    public function itAppliesOnlyRulesFilterToHierarchicalRule(): void
    {
        $methodFinding = $this->createFinding('complexity', code: 'complexity.callable');
        $classFinding = $this->createFinding('complexity', code: 'complexity.class');

        $rule = $this->createHierarchicalRule(
            'complexity',
            [SymbolLevel::Callable, SymbolLevel::Class_],
            [
                SymbolLevel::Callable->value => [$methodFinding],
                SymbolLevel::Class_->value => [$classFinding],
            ],
        );

        // Only enable callable-level findings, addressed by their exact
        // channel. A channel selector reaches its producer through the channel
        // registry — never by the producer name happening to be a prefix of
        // the selector, which is the reverse match this substrate removes.
        $config = ['only' => ['complexity.callable']];
        $provider = $this->createConfiguredProvider($config);
        $executor = $this->createExecution(
            [$rule],
            $provider,
        );

        $context = $this->createMinimalContext();
        $result = $executor->execute($context);
        $findings = $result->published;

        self::assertCount(1, $findings);
        self::assertSame($methodFinding, $findings[0]);
        self::assertSame([[
            'finding' => $classFinding,
            'suppressor' => 'only_rules: [complexity.callable] (configuration file "/project/qmx.yaml")',
        ]], $result->selection->removed);
    }

    // --- Publication of one channel at one level ---

    /**
     * A selector narrowed to one level stops that level and leaves the rule
     * running at the others; the producer-wide answer would say "published"
     * for both.
     */
    #[Test]
    public function itDoesNotPublishTheLevelASelectorNarrowedOut(): void
    {
        $channel = new FindingChannel('complexity');
        $executor = $this->createExecution(
            [$this->createRule('complexity', [], ['complexity' => ['callable' => true, 'class' => true]])],
            $this->createConfiguredProvider(['disabled' => ['complexity:class']]),
        );

        self::assertFalse(ResolvedOptionsFixture::publicationFor($executor)->publication()->publishes('complexity', $channel, SymbolLevel::Class_));
        self::assertTrue(ResolvedOptionsFixture::publicationFor($executor)->publication()->publishes('complexity', $channel, SymbolLevel::Callable));
    }

    /**
     * The other switch: the rule's own configuration turned a level off,
     * which no selector knows about.
     */
    #[Test]
    public function itDoesNotPublishTheLevelConfigurationSwitchedOff(): void
    {
        $channel = new FindingChannel('complexity.cognitive');
        $rule = new class implements RuleInterface {
            public function getName(): string
            {
                return 'complexity.cognitive';
            }
            public static function getDescription(): string
            {
                return 'Fixture rule';
            }
            public static function shape(): ChannelShape
            {
                return ChannelShape::Occurrence;
            }
            public static function getOptionsClass(): string
            {
                return CognitiveComplexityOptions::class;
            }
            public function analyze(AnalysisContext $context): array
            {
                return [];
            }
            /** @return array<string, array<string, bool>> */
            public function levelActivity(): array
            {
                return [];
            }
        };
        $registry = new RuleOptionsRegistry();
        $fileRules = ['complexity.cognitive' => ['class' => ['enabled' => false]]];
        $executor = $this->createExecution(
            [$rule],
            $registry,
            fileRules: $fileRules,
        );

        self::assertFalse(ResolvedOptionsFixture::publicationFor($executor)->publication()->publishes('complexity.cognitive', $channel, SymbolLevel::Class_));
        self::assertTrue(ResolvedOptionsFixture::publicationFor($executor)->publication()->publishes('complexity.cognitive', $channel, SymbolLevel::Callable));
    }

    #[Test]
    public function itPublishesNoLevelOfAProducerTheSelectionLeftOut(): void
    {
        $channel = new FindingChannel('complexity');
        $rules = [$this->createRule('complexity', [], ['complexity' => ['callable' => true]])];

        $disabled = $this->createExecution($rules, $this->createConfiguredProvider(['disabled' => ['complexity']]));
        self::assertFalse(ResolvedOptionsFixture::publicationFor($disabled)->publication()->publishes('complexity', $channel, SymbolLevel::Callable));
        $otherOnly = $this->createExecution(
            $rules,
            $this->createConfiguredProvider(['only' => ['other']]),
            classlessProducers: [new ProducerDeclaration('other', 'complexity', RuleExecutionFixtureOptions::class, 'Other producer')],
        );
        self::assertFalse(ResolvedOptionsFixture::publicationFor($otherOnly)->publication()->publishes('complexity', $channel, SymbolLevel::Callable));
    }

    /**
     * A classless producer has no instance to report its levels, and that
     * absence is not a disablement.
     */
    #[Test]
    public function itPublishesAClasslessProducerTheSelectionLeftIn(): void
    {
        $executor = $this->createExecution(
            [$this->createRule('computed.health', [])],
            $this->createConfiguredProvider(),
            classlessProducers: [new ProducerDeclaration(
                name: 'health.complexity',
                hostRuleName: 'computed.health',
                optionsClass: RuleExecutionFixtureOptions::class,
                description: 'Complexity health, hosted by computed.health',
            )],
        );

        self::assertTrue(ResolvedOptionsFixture::publicationFor($executor)->publication()->publishes('health.complexity', new FindingChannel('health.complexity'), SymbolLevel::Namespace_));
    }

    // --- Namespace exclusion tests ---

    #[Test]
    public function itFiltersFindingsByNamespaceExclusion(): void
    {
        $excludedFinding = $this->createFindingWithNamespace('rule1', 'App\\Tests');
        $includedFinding = $this->createFindingWithNamespace('rule1', 'App\\Core');

        $rule = $this->createRule('rule1', [$excludedFinding, $includedFinding]);

        $exclusionProvider = new RuleNamespaceExclusionProvider();
        $exclusionProvider->setExclusions('rule1', [$this->namespaceSubtree('App\\Tests')]);

        $registry = new RuleOptionsRegistry(exclusionProvider: $exclusionProvider);
        $provider = $this->createConfiguredProvider();
        $executor = $this->createExecution([$rule], $registry);

        $findings = $executor->execute($this->createMinimalContext())->published;

        self::assertCount(1, $findings);
        self::assertSame($includedFinding, $findings[0]);
    }

    /**
     * `produced()` must hold a per-rule `suppress_namespaces` casualty that
     * `published()` drops. This preserves the finding observed before the
     * exclusion ledger runs, even though it is not returned as published.
     *
     * Killed by collecting `produced` from {@see FindingPublication::published()}'s
     * `$kept` accumulator instead of from the pre-ledger `$ruleFindings`: the
     * excluded finding then vanishes from `produced()` too and this assertion
     * goes red.
     */
    #[Test]
    public function itKeepsAPerRuleNamespaceExclusionCasualtyInProducedButNotInPublished(): void
    {
        $excludedFinding = $this->createFindingWithNamespace('rule1', 'App\\Tests');
        $includedFinding = $this->createFindingWithNamespace('rule1', 'App\\Core');

        $rule = $this->createRule('rule1', [$excludedFinding, $includedFinding]);

        $exclusionProvider = new RuleNamespaceExclusionProvider();
        $exclusionProvider->setExclusions('rule1', [$this->namespaceSubtree('App\\Tests')]);

        $registry = new RuleOptionsRegistry(exclusionProvider: $exclusionProvider);
        $executor = $this->createExecution([$rule], $registry);

        $result = $executor->execute($this->createMinimalContext());

        self::assertSame([$excludedFinding, $includedFinding], $result->produced);
        self::assertSame([$includedFinding], $result->published);
    }

    #[Test]
    public function itFiltersFileSymbolFindingsBySubjectNamespaceExclusion(): void
    {
        $excludedFinding = $this->createFileSymbolFindingWithSubjectNamespace('rule1', 'App\\Tests');
        $includedFinding = $this->createFileSymbolFindingWithSubjectNamespace('rule1', 'App\\Core');

        $rule = $this->createRule('rule1', [$excludedFinding, $includedFinding]);

        $exclusionProvider = new RuleNamespaceExclusionProvider();
        $exclusionProvider->setExclusions('rule1', [$this->namespaceSubtree('App\\Tests')]);

        $registry = new RuleOptionsRegistry(exclusionProvider: $exclusionProvider);
        $provider = $this->createConfiguredProvider();
        $executor = $this->createExecution([$rule], $registry);

        $findings = $executor->execute($this->createMinimalContext())->published;

        self::assertCount(1, $findings);
        self::assertSame($includedFinding, $findings[0]);
    }

    #[Test]
    public function itNamespaceExclusionPassesThroughNullNamespace(): void
    {
        $fileFinding = $this->createFinding('rule1');
        $rule = $this->createRule('rule1', [$fileFinding]);

        $exclusionProvider = new RuleNamespaceExclusionProvider();
        $exclusionProvider->setExclusions('rule1', [$this->namespaceSubtree('App\\Tests')]);

        $registry = new RuleOptionsRegistry(exclusionProvider: $exclusionProvider);
        $provider = $this->createConfiguredProvider();
        $executor = $this->createExecution([$rule], $registry);

        $findings = $executor->execute($this->createMinimalContext())->published;

        self::assertCount(1, $findings);
    }

    #[Test]
    public function itNamespaceExclusionPassesThroughEmptyNamespace(): void
    {
        $globalFinding = $this->createFindingWithNamespace('rule1', '');
        $rule = $this->createRule('rule1', [$globalFinding]);

        $exclusionProvider = new RuleNamespaceExclusionProvider();
        $exclusionProvider->setExclusions('rule1', [$this->namespaceSubtree('App\\Tests')]);

        $registry = new RuleOptionsRegistry(exclusionProvider: $exclusionProvider);
        $provider = $this->createConfiguredProvider();
        $executor = $this->createExecution([$rule], $registry);

        $findings = $executor->execute($this->createMinimalContext())->published;

        self::assertCount(1, $findings);
    }

    #[Test]
    public function itNamespaceExclusionDoesNotAffectOtherRules(): void
    {
        $v1 = $this->createFindingWithNamespace('rule1', 'App\\Tests');
        $v2 = $this->createFindingWithNamespace('rule2', 'App\\Tests');

        $rule1 = $this->createRule('rule1', [$v1]);
        $rule2 = $this->createRule('rule2', [$v2]);

        $exclusionProvider = new RuleNamespaceExclusionProvider();
        $exclusionProvider->setExclusions('rule1', [$this->namespaceSubtree('App\\Tests')]);

        $registry = new RuleOptionsRegistry(exclusionProvider: $exclusionProvider);
        $provider = $this->createConfiguredProvider();
        $executor = $this->createExecution([$rule1, $rule2], $registry);

        $findings = $executor->execute($this->createMinimalContext())->published;

        self::assertCount(1, $findings);
        self::assertSame($v2, $findings[0]);
    }

    #[Test]
    public function itChannelNamespaceExclusionLeavesSiblingCodesActive(): void
    {
        $cohesion = $this->createFindingWithNamespace(
            'computed.health',
            'App\\Metrics',
            'health.cohesion',
        );
        $coupling = $this->createFindingWithNamespace(
            'computed.health',
            'App\\Metrics',
            'health.coupling',
        );
        $rule = $this->createRule('computed.health', [$cohesion, $coupling]);

        $exclusionProvider = new RuleNamespaceExclusionProvider();
        $exclusionProvider->setChannelExclusions(
            'computed.health',
            'health.cohesion',
            [$this->namespaceSubtree('App\\Metrics')],
        );

        $registry = new RuleOptionsRegistry(exclusionProvider: $exclusionProvider);
        $executor = $this->createExecution(
            [$rule],
            $registry,
        );

        $result = $executor->execute($this->createMinimalContext());

        self::assertSame([$coupling], $result->published);
        self::assertSame(
            [$cohesion],
            $result->exclusions->excludedFindings,
        );
    }

    #[Test]
    public function itChannelNamespaceExclusionDoesNotHideClassFindingsInThatNamespace(): void
    {
        $namespaceCohesion = $this->createFindingWithNamespace(
            'computed.health',
            'App\\Metrics',
            'health.cohesion',
        );
        $classCohesion = new Finding(
            location: new Location(RelativePath::fromString('src/Metrics/Collector.php'), 10),
            symbolPath: SymbolPath::forClass('App\\Metrics', 'Collector'),
            subject: MetricSubject::declaration(DeclarationPath::of(SymbolPath::forClass('App\\Metrics', 'Collector'), RelativePath::fromString('src/Metrics/Collector.php'), DeclarationOrdinal::fromRank(0))),
            ruleName: 'computed.health',
            code: 'health.cohesion',
            message: 'Class cohesion health is low',
            severity: Severity::Warning,
        );
        $rule = $this->createRule('computed.health', [$namespaceCohesion, $classCohesion]);

        $exclusionProvider = new RuleNamespaceExclusionProvider();
        $exclusionProvider->setChannelExclusions(
            'computed.health',
            'health.cohesion',
            [$this->namespaceSubtree('App\\Metrics')],
        );

        $registry = new RuleOptionsRegistry(exclusionProvider: $exclusionProvider);
        $executor = $this->createExecution(
            [$rule],
            $registry,
        );

        self::assertSame([$classCohesion], $executor->execute($this->createMinimalContext())->published);
    }

    #[Test]
    public function itChannelNamespaceWildcardDoesNotHideProjectFindings(): void
    {
        $namespaceCohesion = $this->createFindingWithNamespace(
            'computed.health',
            'App\\Metrics',
            'health.cohesion',
        );
        $projectCohesion = new Finding(
            location: Location::none(),
            symbolPath: SymbolPath::forProject(),
            subject: MetricSubject::aggregate(SymbolPath::forProject()),
            ruleName: 'computed.health',
            code: 'health.cohesion',
            message: 'Project cohesion health is low',
            severity: Severity::Warning,
        );
        $rule = $this->createRule('computed.health', [$namespaceCohesion, $projectCohesion]);

        $exclusionProvider = new RuleNamespaceExclusionProvider();
        $exclusionProvider->setChannelExclusions(
            'computed.health',
            'health.*',
            [new NamespacePattern(new SelectorDefinition(SelectorKind::Regex, '.*'))],
        );

        $registry = new RuleOptionsRegistry(exclusionProvider: $exclusionProvider);
        $executor = $this->createExecution(
            [$rule],
            $registry,
        );

        $result = $executor->execute($this->createMinimalContext());

        self::assertSame([$projectCohesion], $result->published);
        self::assertSame(
            [$namespaceCohesion],
            $result->exclusions->excludedFindings,
        );
    }

    #[Test]
    public function itAttributesALedgerExclusionToTheChannelIdentityProducerNotTheFindingsRuleName(): void
    {
        // Mirrors the computed-metric family {@see FindingPublication::producerOf()}
        // describes: one rule instance publishes under $ruleName
        // 'computed.health', but the channel below has its own exclusion
        // configuration. A consumer that re-derives "who excluded this" from
        // Finding::$ruleName instead of reading the recorded attribution
        // would name the wrong producer.
        $channel = 'health.cohesion';
        $excludedFinding = $this->createFindingWithNamespace('computed.health', 'App\\Metrics', $channel);
        $rule = $this->createRule('computed.health', [$excludedFinding]);

        $registry = new RuleOptionsRegistry();
        $fileRules = [$channel => [
            'suppress_namespaces' => [['subtree' => 'App\\Metrics']],
        ]];
        $registry->configureNamespaceExclusions($channel, [$this->namespaceSubtree('App\\Metrics')]);

        $executor = $this->createExecution([$rule], $registry, classlessProducers: [new ProducerDeclaration(name: $channel, hostRuleName: 'computed.health', optionsClass: RuleExecutionFixtureOptions::class, description: 'Cohesion health, hosted by computed.health')], fileRules: $fileRules);

        $stats = $executor->execute($this->createMinimalContext())->exclusions;

        self::assertCount(1, $stats->attributions);
        self::assertSame($channel, $stats->attributions[0]->producerRuleName);
        self::assertNotSame($excludedFinding->ruleName, $stats->attributions[0]->producerRuleName);
        self::assertSame(
            ['subtree:App\\Metrics'],
            array_map(static fn(SelectorDefinition $pattern): string => $pattern->display(), $stats->attributions[0]->matchedPatterns),
        );
    }

    #[Test]
    public function itRecordsTheFiringNamespaceChannelSelectorAndPatternInTheAttribution(): void
    {
        $channel = 'health.cohesion';
        $cohesion = $this->createFindingWithNamespace('computed.health', 'App\\Metrics', $channel);
        $rule = $this->createRule('computed.health', [$cohesion]);

        $exclusionProvider = new RuleNamespaceExclusionProvider();
        $exclusionProvider->setChannelExclusions(
            'computed.health',
            $channel,
            [$this->namespaceSubtree('App\\Metrics')],
        );

        $registry = new RuleOptionsRegistry(exclusionProvider: $exclusionProvider);
        $fileRules = ['computed.health' => [
            'suppress_namespace_channels' => [$channel => [['subtree' => 'App\\Metrics']]],
        ]];

        $executor = $this->createExecution([$rule], $registry, fileRules: $fileRules);

        $stats = $executor->execute($this->createMinimalContext())->exclusions;

        self::assertCount(1, $stats->attributions);
        self::assertSame([], $stats->attributions[0]->matchedPatterns);
        self::assertSame([$channel], array_column($stats->attributions[0]->matchedChannelPatterns, 'selector'));
        self::assertSame(
            ['subtree:App\\Metrics'],
            array_map(
                static fn(array $match): string => $match['pattern']->display(),
                $stats->attributions[0]->matchedChannelPatterns,
            ),
        );
    }

    /**
     * Two overlapping `suppress_paths` entries both independently match the
     * same file. The ledger must record both as fired, not only the one its
     * own short-circuiting lookup happens to reach first — a consumer
     * computing "which configured pattern fired nothing" needs every pattern
     * that could have fired, or it misreports the second as dead.
     */
    #[Test]
    public function itRecordsEveryConfiguredPathPatternThatIndependentlyMatchesTheExcludedFinding(): void
    {
        $excludedFinding = $this->createFindingWithFile('rule1', 'src/Excluded/Deep/Foo.php');
        $rule = $this->createRule('rule1', [$excludedFinding]);

        $pathExclusionProvider = new RulePathExclusionProvider();
        $pathExclusionProvider->setExclusions('rule1', [
            $this->pathSubtree('src/Excluded'),
            $this->pathSubtree('src/Excluded/Deep'),
        ]);

        $registry = new RuleOptionsRegistry(pathExclusionProvider: $pathExclusionProvider);
        $fileRules = ['rule1' => ['suppress_paths' => [
            ['subtree' => 'src/Excluded'],
            ['subtree' => 'src/Excluded/Deep'],
        ]]];

        $executor = $this->createExecution([$rule], $registry, fileRules: $fileRules);

        $stats = $executor->execute($this->createMinimalContext())->exclusions;

        self::assertCount(1, $stats->attributions);
        self::assertSame(
            ['subtree:src/Excluded', 'subtree:src/Excluded/Deep'],
            array_map(static fn(SelectorDefinition $pattern): string => $pattern->display(), $stats->attributions[0]->matchedPatterns),
        );
    }

    // --- Finding-owned excluded-finding capture policy tests ---

    #[Test]
    public function itDoesNotCaptureExcludedFindingsWhenCaptureHolderIsDisabled(): void
    {
        $this->captureExcludedFindings = false;

        $excludedFinding = $this->createFindingWithNamespace('rule1', 'App\\Tests');
        $rule = $this->createRule('rule1', [$excludedFinding]);

        $exclusionProvider = new RuleNamespaceExclusionProvider();
        $exclusionProvider->setExclusions('rule1', [$this->namespaceSubtree('App\\Tests')]);

        $registry = new RuleOptionsRegistry(exclusionProvider: $exclusionProvider);
        $provider = $this->createConfiguredProvider();
        $executor = $this->createExecution([$rule], $registry);

        $stats = $executor->execute($this->createMinimalContext())->exclusions;

        // Counts are collected regardless of the capture toggle.
        self::assertSame(['rule1' => 1], $stats->namespaceExclusionsByRule);
        self::assertSame(1, $stats->totalNamespaceExclusions());
        // But the heavy Finding objects are not retained when disabled.
        self::assertSame([], $stats->excludedFindings);
    }

    #[Test]
    public function itDoesNotCaptureExcludedPathFindingsWhenCaptureHolderIsDisabled(): void
    {
        $this->captureExcludedFindings = false;

        $excludedFinding = $this->createFindingWithFile('rule1', 'src/Generated/Model.php');
        $rule = $this->createRule('rule1', [$excludedFinding]);

        $pathExclusionProvider = new RulePathExclusionProvider();
        $pathExclusionProvider->setExclusions('rule1', [$this->pathSubtree('src/Generated')]);

        $registry = new RuleOptionsRegistry(pathExclusionProvider: $pathExclusionProvider);
        $provider = $this->createConfiguredProvider();
        $executor = $this->createExecution([$rule], $registry);

        $stats = $executor->execute($this->createMinimalContext())->exclusions;

        self::assertSame(['rule1' => 1], $stats->pathExclusionsByRule);
        self::assertSame(1, $stats->totalPathExclusions());
        self::assertSame([], $stats->excludedFindings);
    }

    #[Test]
    public function itCapturesExcludedFindingsWhenCaptureHolderIsEnabled(): void
    {
        $this->captureExcludedFindings = true;

        $excludedFinding = $this->createFindingWithNamespace('rule1', 'App\\Tests');
        $rule = $this->createRule('rule1', [$excludedFinding]);

        $exclusionProvider = new RuleNamespaceExclusionProvider();
        $exclusionProvider->setExclusions('rule1', [$this->namespaceSubtree('App\\Tests')]);

        $registry = new RuleOptionsRegistry(exclusionProvider: $exclusionProvider);
        $provider = $this->createConfiguredProvider();
        $executor = $this->createExecution([$rule], $registry);

        $stats = $executor->execute($this->createMinimalContext())->exclusions;

        self::assertSame([$excludedFinding], $stats->excludedFindings);
    }

    /**
     * @param array{only?: list<string>, disabled?: list<string>} $selection
     *
     * @return array{registry: RuleOptionsRegistry, only: list<string>, disabled: list<string>}
     */
    private function createConfiguredProvider(array $selection = []): array
    {
        return ['registry' => new RuleOptionsRegistry(), 'only' => $selection['only'] ?? [], 'disabled' => $selection['disabled'] ?? []];
    }

    /**
     * @param iterable<RuleInterface> $rules
     * @param iterable<ProducerDeclaration> $classlessProducers
     * @param array<string, string> $producerByChannel
     * @param array<string, mixed> $fileRules
     * @param RuleOptionsRegistry|array{registry: RuleOptionsRegistry, only: list<string>, disabled: list<string>}|null $registry
     */
    private function createExecution(
        iterable $rules,
        RuleOptionsRegistry|array|null $registry = null,
        iterable $classlessProducers = [],
        array $producerByChannel = [],
        array $fileRules = [],
    ): RuleExecution {
        $only = [];
        $disabled = [];
        if (\is_array($registry)) {
            $only = $registry['only'];
            $disabled = $registry['disabled'];
            $registry = $registry['registry'];
        }
        $registry ??= new RuleOptionsRegistry();
        if ($this->captureExcludedFindings) {
            $registry->captureExcludedFindings();
        }

        $rules = \is_array($rules) ? $rules : iterator_to_array($rules, false);
        $lookups = array_map(ResolvedOptionsFixture::lookup(...), $rules);
        $metadata = array_column($lookups, 'metadata');
        foreach ($classlessProducers as $producer) {
            $metadata[] = new \Qualimetrix\Analysis\Finding\Contract\RuleMetadata($producer->name, $producer->optionsClass, $producer->description, $producer->aliases, false);
        }
        $manual = [];
        foreach (array_unique([...array_column($metadata, 'name'), ...array_keys($fileRules)]) as $producerName) {
            $manual[$producerName] = [$registry->namespaceExclusions($producerName), $registry->namespaceChannelExclusions($producerName), $registry->pathExclusions($producerName)];
        }
        $declarations = [];
        $produced = [];
        $supports = [];
        $levelsByProducer = [];
        foreach ($metadata as $producer) {
            $levels = array_values(array_filter(array_map(
                static fn(string $slot): ?SymbolLevel => SymbolLevel::tryFrom($slot),
                RuleOptionSurface::of($producer->optionsClass)->levels(),
            )));
            $levelsByProducer[$producer->name] = $levels === [] ? SymbolLevel::cases() : $levels;
            $declarations[$producer->name] = ChannelDeclaration::occurrence(...$levelsByProducer[$producer->name]);
            $produced[$producer->name] = [$producer->name];
            $supports[$producer->name] = false;
        }
        foreach ($rules as $rule) {
            foreach ($rule->analyze($this->createMinimalContext()) as $finding) {
                $code = $finding->channel()->code;
                $producer = $producerByChannel[$code] ?? $rule->getName();
                $declarations[$code] ??= ChannelDeclaration::occurrence(...$levelsByProducer[$producer]);
                if (!\in_array($code, $produced[$producer], true)) {
                    $produced[$producer][] = $code;
                }
            }
        }
        $channels = new ChannelUniverse($declarations, $produced, $supports, new ResolvedComputedMetricDefinitions([]), ...self::unusedReachPorts());
        $configuration = ResolvedOptionsFixture::authoredConfiguration(['rules' => $fileRules], $metadata, only: $only, disabled: $disabled);
        $registry->replace(ResolvedOptionsFixture::ready($configuration, $metadata, channels: $channels));
        foreach ($manual as $producer => [$namespaces, $channelExclusions, $paths]) {
            if ($namespaces !== []) {
                $registry->configureNamespaceExclusions($producer, $namespaces);
            }
            if ($channelExclusions !== []) {
                $registry->configureNamespaceChannelExclusions($producer, $channelExclusions);
            }
            if ($paths !== []) {
                $registry->configurePathExclusions($producer, $paths);
            }
        }
        return ResolvedOptionsFixture::executionFromLookups(
            $lookups,
            self::createStub(ProfilerInterface::class),
            $registry,
            classlessProducers: $classlessProducers,
        );
    }

    /**
     * @param list<Finding> $findings
     * @param ?Closure(AnalysisContext): void $observe
     * @param array<string, array<string, bool>> $levelActivity what the rule says its configuration lets run
     */
    private function createRule(string $name, array $findings, array $levelActivity = [], ?Closure $observe = null): RuleInterface
    {
        return new class ($name, $findings, $levelActivity, $observe) implements RuleInterface {
            /**
             * @param list<Finding> $findings
             * @param array<string, array<string, bool>> $activity
             */
            public function __construct(
                private readonly string $name,
                private readonly array $findings,
                private readonly array $activity,
                private readonly ?Closure $observe,
            ) {}

            public function getName(): string
            {
                return $this->name;
            }
            public static function getDescription(): string
            {
                return 'Fixture rule';
            }
            public static function shape(): ChannelShape
            {
                return ChannelShape::Occurrence;
            }
            /**
             * Empty unless a test scripts it: an empty activity declares
             * nothing, and absence is not disablement.
             *
             * @return array<string, array<string, bool>>
             */
            public function levelActivity(): array
            {
                return $this->activity;
            }

            public function analyze(AnalysisContext $context): array
            {
                if ($this->observe !== null) {
                    ($this->observe)($context);
                }
                return $this->findings;
            }
            public static function getOptionsClass(): string
            {
                return RuleExecutionFixtureOptions::class;
            }
        };
    }

    private function createMinimalContext(): AnalysisContext
    {
        $repository = self::createStub(\Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricRepositoryInterface::class);
        $repository->method('all')->willReturn([]);

        return new AnalysisContext($repository);
    }

    /**
     * @param list<SymbolLevel> $supportedLevels
     * @param array<string, list<Finding>> $findingsByLevel
     */
    private function createHierarchicalRule(
        string $name,
        array $supportedLevels,
        array $findingsByLevel,
    ): RuleInterface {
        // RuleExecution now calls analyze() for all rules uniformly.
        // Flatten all level findings into a single list for analyze().
        $allFindings = array_merge(...array_values($findingsByLevel));

        return $this->createRule($name, $allFindings);
    }

    private function createFinding(string $ruleName, ?string $code = null): Finding
    {
        return new Finding(
            location: new Location(
                file: RelativePath::fromString('test/file.php'),
                line: 1,
            ),
            symbolPath: SymbolPath::forFile(RelativePath::fromString('test/file.php')),
            subject: MetricSubject::aggregate(SymbolPath::forFile(RelativePath::fromString('test/file.php'))),
            ruleName: $ruleName,
            code: $code ?? $ruleName,
            message: "Violation from $ruleName",
            severity: Severity::Warning,
        );
    }

    private function createFindingWithNamespace(
        string $ruleName,
        string $namespace,
        ?string $code = null,
    ): Finding {
        return new Finding(
            location: new Location(
                file: RelativePath::fromString('test/file.php'),
                line: 1,
            ),
            symbolPath: SymbolPath::forNamespace($namespace),
            subject: MetricSubject::aggregate(SymbolPath::forNamespace($namespace)),
            ruleName: $ruleName,
            code: $code ?? $ruleName,
            message: "Violation from $ruleName in $namespace",
            severity: Severity::Warning,
        );
    }

    private function createFileSymbolFindingWithSubjectNamespace(string $ruleName, string $namespace): Finding
    {
        $file = RelativePath::fromString('test/file.php');

        return new Finding(
            location: new Location(
                file: $file,
                line: 1,
            ),
            symbolPath: SymbolPath::forFile($file),
            subject: MetricSubject::declaration(DeclarationPath::of(SymbolPath::forClass($namespace, 'Helper'), $file, DeclarationOrdinal::fromRank(0))),
            ruleName: $ruleName,
            code: $ruleName,
            message: "Violation from $ruleName in $namespace",
            severity: Severity::Warning,
        );
    }

    // --- Path exclusion tests ---

    #[Test]
    public function itFiltersFindingsByExcludePaths(): void
    {
        $excludedFinding = $this->createFindingWithFile('rule1', 'src/Generated/Model.php');
        $includedFinding = $this->createFindingWithFile('rule1', 'src/Core/Service.php');

        $rule = $this->createRule('rule1', [$excludedFinding, $includedFinding]);

        $pathExclusionProvider = new RulePathExclusionProvider();
        $pathExclusionProvider->setExclusions('rule1', [$this->pathSubtree('src/Generated')]);

        $registry = new RuleOptionsRegistry(pathExclusionProvider: $pathExclusionProvider);
        $provider = $this->createConfiguredProvider();
        $executor = $this->createExecution([$rule], $registry);

        $findings = $executor->execute($this->createMinimalContext())->published;

        self::assertCount(1, $findings);
        self::assertSame($includedFinding, $findings[0]);
    }

    #[Test]
    public function itExcludePathsAreIsolatedPerRule(): void
    {
        $v1 = $this->createFindingWithFile('rule1', 'src/Generated/Model.php');
        $v2 = $this->createFindingWithFile('rule2', 'src/Generated/Model.php');

        $rule1 = $this->createRule('rule1', [$v1]);
        $rule2 = $this->createRule('rule2', [$v2]);

        $pathExclusionProvider = new RulePathExclusionProvider();
        $pathExclusionProvider->setExclusions('rule1', [$this->pathSubtree('src/Generated')]);

        $registry = new RuleOptionsRegistry(pathExclusionProvider: $pathExclusionProvider);
        $provider = $this->createConfiguredProvider();
        $executor = $this->createExecution([$rule1, $rule2], $registry);

        $findings = $executor->execute($this->createMinimalContext())->published;

        self::assertCount(1, $findings);
        self::assertSame($v2, $findings[0]);
    }

    #[Test]
    public function itExcludePathsWithEmptyFilePassesThrough(): void
    {
        $finding = $this->createFindingWithFile('rule1', '');

        $rule = $this->createRule('rule1', [$finding]);

        $pathExclusionProvider = new RulePathExclusionProvider();
        $pathExclusionProvider->setExclusions('rule1', [$this->pathSubtree('src/Generated')]);

        $registry = new RuleOptionsRegistry(pathExclusionProvider: $pathExclusionProvider);
        $provider = $this->createConfiguredProvider();
        $executor = $this->createExecution([$rule], $registry);

        $findings = $executor->execute($this->createMinimalContext())->published;

        self::assertCount(1, $findings);
        self::assertSame($finding, $findings[0]);
    }

    /**
     * Both halves of the per-rule exclusion account pass a configuration error
     * by, while an ordinary finding of the same producer is still removed.
     */
    #[Test]
    public function itKeepsConfigurationErrorsThroughPathAndNamespaceExclusionsOfTheirRule(): void
    {
        $debt = $this->createFindingWithNamespace('demo.controls', 'App');
        $error = $this->createFindingWithNamespace('demo.controls', 'App', 'demo.broken-control');
        foreach ([[[$this->namespaceSubtree('App')], []], [[], [$this->pathSubtree('test')]]] as [$namespaces, $paths]) {
            $result = $this->controlsExecution($debt, $error, $namespaces, $paths)->execute($this->createMinimalContext());

            self::assertSame([$debt, $error], $result->produced);
            self::assertSame([$error], $result->published);
            self::assertSame(1, $result->exclusions->totalNamespaceExclusions() + $result->exclusions->totalPathExclusions());
        }
    }

    /** The load refuses suppression by this declaration, so a finding emitted against it must not pass unnoticed. */
    #[Test]
    public function itRefusesARunAuditFindingEmittedDuringRuleExecution(): void
    {
        $audit = $this->createFinding('demo.controls', 'demo.idle-control');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Channel "demo.idle-control" is declared as assembled after rule execution.');

        $this->controlsExecution($audit, null)->execute($this->createMinimalContext());
    }

    /**
     * One producer with an ordinary channel, a validator's configuration error and a run audit.
     *
     * @param list<NamespacePattern> $namespaces
     * @param list<PathPattern> $paths
     */
    private function controlsExecution(
        Finding $ruleFinding,
        ?Finding $error,
        array $namespaces = [],
        array $paths = [],
    ): RuleExecution {
        $validator = new class ($error) implements ConfigurationValidatorInterface {
            public function __construct(private readonly ?Finding $error) {}

            public static function producerRuleName(): string
            {
                return 'demo.controls';
            }

            public static function shape(): ChannelShape
            {
                return ChannelShape::Occurrence;
            }

            public static function channelDeclarations(): array
            {
                return ['demo.broken-control' => ChannelDeclaration::occurrence(SymbolLevel::Namespace_)];
            }

            public function validate(AnalysisContext $context): array
            {
                return $this->error === null ? [] : [$this->error];
            }
        };
        $lookups = [ResolvedOptionsFixture::lookup($this->createRule('demo.controls', [$ruleFinding]))];
        $metadata = array_column($lookups, 'metadata');
        $channels = new ChannelUniverse([
            'demo.controls' => ChannelDeclaration::occurrence(SymbolLevel::Namespace_),
            'demo.broken-control' => ChannelDeclaration::occurrence(SymbolLevel::Namespace_)->asConfigurationError(),
            'demo.idle-control' => ChannelDeclaration::runAudit(SymbolLevel::File),
        ], ['demo.controls' => ['demo.controls', 'demo.broken-control', 'demo.idle-control']], ['demo.controls' => false], new ResolvedComputedMetricDefinitions([]), ...self::unusedReachPorts());
        $registry = new RuleOptionsRegistry();
        $registry->replace(ResolvedOptionsFixture::ready(ResolvedOptionsFixture::authoredConfiguration([], $metadata), $metadata, channels: $channels));
        if ($namespaces !== []) {
            $registry->configureNamespaceExclusions('demo.controls', $namespaces);
        }
        if ($paths !== []) {
            $registry->configurePathExclusions('demo.controls', $paths);
        }

        return ResolvedOptionsFixture::executionFromLookups($lookups, self::createStub(ProfilerInterface::class), $registry, [['producer' => $validator::producerRuleName(), 'create' => static fn() => $validator]]);
    }

    private function createFindingWithFile(string $ruleName, string $file): Finding
    {
        $symbolPathFile = RelativePath::fromString($file !== '' ? $file : 'unknown');

        return new Finding(
            location: new Location(
                file: $file !== '' ? RelativePath::fromString($file) : null,
                line: 1,
            ),
            symbolPath: SymbolPath::forFile($symbolPathFile),
            subject: MetricSubject::aggregate(SymbolPath::forFile($symbolPathFile)),
            ruleName: $ruleName,
            code: $ruleName,
            message: "Violation from $ruleName in $file",
            severity: Severity::Warning,
        );
    }

    private function namespaceSubtree(string $namespace): NamespacePattern
    {
        return new NamespacePattern(new SelectorDefinition(SelectorKind::Subtree, $namespace));
    }

    private function pathSubtree(string $path): PathPattern
    {
        return new PathPattern(new SelectorDefinition(SelectorKind::Subtree, $path));
    }

    /**
     * The enabled subset of the registry, filtered from the one enumeration
     * {@see RuleExecutionInterface::allRules()} publishes.
     *
     * The executor used to answer this itself. Nothing outside these tests ever
     * asked, so the operation was removed rather than kept as a third
     * enumeration of "every registered rule" — filtering here is what a real
     * caller would have had to do anyway.
     *
     * @return list<RuleMetadata>
     */
    private static function activeRules(RuleExecutionInterface $executor): array
    {
        return array_values(array_filter(
            $executor->allRules(),
            static fn(RuleMetadata $metadata): bool => $metadata->active,
        ));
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

final readonly class RuleExecutionFixtureOptions implements RuleOptionsInterface
{
    public static function fromResolved(ResolvedRuleOptionValues $config): self
    {
        return new self();
    }
    public function isEnabled(): bool
    {
        return true;
    }
    public function getSeverity(int|float $value): ?Severity
    {
        return null;
    }
    public static function acceptedOptionKeys(): RuleOptionKeySet
    {
        return RuleOptionKeySet::of([]);
    }
}

#[CliAlias('fixture-threshold', 'warning')]
final readonly class RuleMetadataFixtureRule implements RuleInterface
{
    public function getName(): string
    {
        return 'fixture.metadata';
    }
    public static function getDescription(): string
    {
        return 'Metadata fixture';
    }
    public static function shape(): ChannelShape
    {
        return ChannelShape::Occurrence;
    }
    /**
     * A double with no producers of its own: an empty activity declares
     * nothing, and absence is not disablement.
     *
     * @return array<string, array<string, bool>>
     */
    public function levelActivity(): array
    {
        return [];
    }

    public function analyze(AnalysisContext $context): array
    {
        return [];
    }
    public static function getOptionsClass(): string
    {
        return RuleExecutionFixtureOptions::class;
    }

}

final readonly class PolicyFixtureOptions implements RuleOptionsInterface, \Qualimetrix\Analysis\Finding\Contract\Configuration\PolicyOptionsInterface
{
    public static function fromResolved(ResolvedRuleOptionValues $config): self
    {
        return new self();
    }
    public function isEnabled(): bool
    {
        return true;
    }
    public function getSeverity(int|float $value): ?Severity
    {
        return null;
    }
    public static function acceptedOptionKeys(): RuleOptionKeySet
    {
        return RuleOptionKeySet::of([]);
    }

    public function policyObligations(): array
    {
        return [new \Qualimetrix\Analysis\Finding\Contract\Population\PolicyObligation('fixture.policy', 'measurement', new FindingChannel('fixture.policy'), SymbolLevel::Namespace_, 'Project measurement')];
    }
}
