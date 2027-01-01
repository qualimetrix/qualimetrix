<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Run\Unit;

use Closure;
use LogicException;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\CircularDependency\CircularDependencyOptions;
use Qualimetrix\Analysis\Evidence\CircularDependency\CircularDependencyRule;
use Qualimetrix\Analysis\Evidence\CircularDependency\Contract\CircularDependencyPreparationInterface;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Definition\ResolvedComputedMetricDefinitions;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphInterface;
use Qualimetrix\Analysis\Evidence\Duplication\CodeDuplicationOptions;
use Qualimetrix\Analysis\Evidence\Duplication\CodeDuplicationRule;
use Qualimetrix\Analysis\Evidence\Measurement\Repository\InMemoryMetricRepository;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelPublication;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelSelectionRole;
use Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel;
use Qualimetrix\Analysis\Finding\Contract\Channel\LevelActivity;
use Qualimetrix\Analysis\Finding\Contract\Configuration\FindingConfiguration;
use Qualimetrix\Analysis\Finding\Contract\EnablementDecision;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ProjectScopeJudgement;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Finding\Contract\Rule\RuleExecutionIdentity;
use Qualimetrix\Analysis\Finding\Contract\RuleEnablement;
use Qualimetrix\Analysis\Finding\Contract\RuleExclusionStats;
use Qualimetrix\Analysis\Finding\Contract\RuleExecutionInterface;
use Qualimetrix\Analysis\Finding\Contract\RuleExecutionResult;
use Qualimetrix\Analysis\Finding\Contract\RuleMetadata;
use Qualimetrix\Analysis\Finding\Contract\Selection\AuthoredCellDecision;
use Qualimetrix\Analysis\Finding\Contract\Selection\CellAdmission;
use Qualimetrix\Analysis\Finding\Contract\Selection\CellSwitch;
use Qualimetrix\Analysis\Finding\Contract\Selection\SelectionCellAddress;
use Qualimetrix\Analysis\Finding\RuleConfiguration\RuleOptionsRegistry;
use Qualimetrix\Analysis\Policy\Architecture\ArchitecturePolicy;
use Qualimetrix\Analysis\Policy\Architecture\Configuration\ArchitectureFactoryResult;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitectureChannels;
use Qualimetrix\Analysis\Policy\Architecture\Contract\LayerPolicyPreparationInterface;
use Qualimetrix\Analysis\Policy\Architecture\ContractLeak\ContractLeakOptions;
use Qualimetrix\Analysis\Policy\Architecture\ContractLeak\ContractLeakRule;
use Qualimetrix\Analysis\Policy\Architecture\DirectionUse\DirectionUseOptions;
use Qualimetrix\Analysis\Policy\Architecture\DirectionUse\DirectionUseValidator;
use Qualimetrix\Analysis\Policy\Architecture\EntryPoint\UnreachedDeclarationOptions;
use Qualimetrix\Analysis\Policy\Architecture\EntryPoint\UnreachedDeclarationRule;
use Qualimetrix\Analysis\Policy\Architecture\GroupCycle\GroupCycleOptions;
use Qualimetrix\Analysis\Policy\Architecture\GroupCycle\GroupCycleRule;
use Qualimetrix\Analysis\Policy\Architecture\InternalAccess\InternalAccessOptions;
use Qualimetrix\Analysis\Policy\Architecture\InternalAccess\InternalAccessRule;
use Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\LayerDeclarationOptions;
use Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\LayerDeclarationRule;
use Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\LayerDeclarationValidator;
use Qualimetrix\Analysis\Policy\Architecture\LayerViolation\LayerViolationOptions;
use Qualimetrix\Analysis\Policy\Architecture\LayerViolation\LayerViolationRule;
use Qualimetrix\Analysis\Policy\Architecture\Movement\MembershipChangeOptions;
use Qualimetrix\Analysis\Policy\Architecture\Movement\MembershipChangeRule;
use Qualimetrix\Analysis\Policy\Architecture\Movement\NewDeclarationOptions;
use Qualimetrix\Analysis\Policy\Architecture\Movement\NewDeclarationRule;
use Qualimetrix\Analysis\Policy\Architecture\Reach\ForbiddenReachOptions;
use Qualimetrix\Analysis\Policy\Architecture\Reach\ForbiddenReachRule;
use Qualimetrix\Analysis\Policy\Architecture\UnassignedClass\UnassignedClassOptions;
use Qualimetrix\Analysis\Policy\Architecture\UnassignedClass\UnassignedClassRule;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewSet;
use Qualimetrix\Analysis\Policy\Inline\Contract\Directive\DirectiveSweepScope;
use Qualimetrix\Analysis\Policy\Inline\Contract\Directive\InlineDirectivePolicyInterface;
use Qualimetrix\Analysis\Policy\Inline\Contract\Directive\ThresholdDirectiveAuditInput;
use Qualimetrix\Analysis\Policy\Inline\Contract\Directive\ThresholdDirectiveAuditInterface;
use Qualimetrix\Analysis\Run\Contract\Configuration\AutoloadDevPolicy;
use Qualimetrix\Analysis\Run\Contract\Configuration\GeneratedFilePolicy;
use Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeMeasurement;
use Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeState;
use Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeUniverse;
use Qualimetrix\Analysis\Run\Contract\Configuration\RunConfiguration;
use Qualimetrix\Analysis\Run\Contract\FileSetInspectionParticipantInterface;
use Qualimetrix\Analysis\Run\Contract\Observation\DeclarationAttemptsInterface;
use Qualimetrix\Analysis\Run\FileSetInspection\FileSetInspectionComposite;
use Qualimetrix\Analysis\Run\FileSetInspection\RuleSelectorProducerGate;
use Qualimetrix\Analysis\Run\InlineDirectiveRun;
use Qualimetrix\Analysis\Run\Observation\ObservedPreparation;
use Qualimetrix\Analysis\Run\RuleProducerPreparation;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Profiler\Contract\ProfilerInterface;
use Qualimetrix\Core\Symbol\ClassType;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\SymbolLevel;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Infrastructure\Composer\ComposerManifestReader;
use Qualimetrix\Infrastructure\Rule\ChannelUniverse;
use Qualimetrix\Tests\Analysis\Finding\Support\ResolvedOptionsFixture;
use stdClass;

#[CoversClass(RuleProducerPreparation::class)]
#[CoversClass(ObservedPreparation::class)]
#[CoversClass(InlineDirectiveRun::class)]
final class RuleProducerPreparationTest extends TestCase
{
    #[Test]
    #[TestWith([false, false])]
    #[TestWith([true, false])]
    #[TestWith([true, true])]
    public function itUnionsDirectionAndRootDemandBeforeDiscovery(bool $configured, bool $stale): void
    {
        $root = AbsolutePath::fromString(__DIR__);
        $universe = new ProjectScopeUniverse($root, true, [], [], [], true, [], (new ComposerManifestReader())->read($root));
        $scope = new ProjectScopeMeasurement($universe, [$root], ProjectScopeState::Covered, []);
        $run = new RunConfiguration([], $root, GeneratedFilePolicy::Include, $scope, [], AutoloadDevPolicy::Exclude);
        $policy = self::createStub(LayerPolicyPreparationInterface::class);
        $policy->method('requiredRootPaths')->willReturn(['missing']);
        $policy->method('hasDirectionUses')->willReturn($configured);
        $preparation = $this->preparation(architecture: $policy);
        $decisions = [];
        if ($stale) {
            $decisions[] = new EnablementDecision(
                new SelectionCellAddress(ArchitectureChannels::LAYER_DECLARATION_PRODUCER_NAME, new FindingChannel(ArchitectureChannels::STALE_ROOT_EXCEPTION), SymbolLevel::Project, ChannelSelectionRole::Selectable),
                new AuthoredCellDecision(CellSwitch::On, CellAdmission::Direct),
            );
        }
        $decisions[] = new EnablementDecision(
            new SelectionCellAddress(ArchitectureChannels::DIRECTION_USE, new FindingChannel(ArchitectureChannels::DIRECTION_USE), SymbolLevel::Project, ChannelSelectionRole::Selectable),
            new AuthoredCellDecision(CellSwitch::On, CellAdmission::Direct),
        );
        foreach ([$decisions, array_reverse($decisions)] as $ordered) {
            $check = $preparation->requiredRoots(new ChannelPublication(new RuleEnablement($ordered, null)), $run);
            self::assertSame($configured, $check?->passes()?->direction !== null);
        }
    }

    #[Test]
    public function itRequestsSupportingInputsOnlyForPublishedPlacementWithRoots(): void
    {
        $root = AbsolutePath::fromString(__DIR__);
        $universe = new ProjectScopeUniverse($root, true, [], [], [], true, [], (new ComposerManifestReader())->read($root));
        $scope = new ProjectScopeMeasurement($universe, [$root], ProjectScopeState::Covered, []);
        $run = new RunConfiguration([], $root, GeneratedFilePolicy::Include, $scope, [], AutoloadDevPolicy::Exclude);
        $policy = self::createStub(LayerPolicyPreparationInterface::class);
        $policy->method('requiredRootPaths')->willReturn(['missing']);
        $preparation = $this->preparation(architecture: $policy);
        self::assertNull($preparation->requiredRoots(new ChannelPublication(new RuleEnablement([], null)), $run));
        foreach ([ArchitectureChannels::STALE_ROOT_EXCEPTION, ArchitectureChannels::REQUIRED_ROOT] as $channel) {
            $decision = new EnablementDecision(
                new SelectionCellAddress(ArchitectureChannels::LAYER_DECLARATION_PRODUCER_NAME, new FindingChannel($channel), SymbolLevel::Project, ChannelSelectionRole::Selectable),
                new AuthoredCellDecision(CellSwitch::On, CellAdmission::Direct),
            );
            $publication = new ChannelPublication(new RuleEnablement([$decision], null));
            $check = $preparation->requiredRoots($publication, $run);
            self::assertNotNull($check);
            self::assertSame($channel === ArchitectureChannels::REQUIRED_ROOT, $check->passes() !== null);
            self::assertNull($this->preparation(architecture: new ArchitecturePolicy())->requiredRoots($publication, $run));
        }
    }

    #[Test]
    #[TestWith([false, true, false])]
    #[TestWith([true, false, false])]
    #[TestWith([true, true, true])]
    #[TestWith([true, true, false])]
    public function itRequiresConfigurationIdentityAndQueryAgreementEvenWhenDisabled(bool $configured, bool $identified, bool $query): void
    {
        $policy = new ArchitecturePolicy();
        if ($configured) {
            $policy->replace(new ArchitectureFactoryResult(new ViewSet([])));
        }
        $controller = self::createStub(DeclarationAttemptsInterface::class);
        $controller->method('begin')->willReturn(true);
        $observation = new ObservedPreparation($controller, 10);
        self::assertTrue($observation->begin());
        $this->preparation(architecture: $policy, disabled: ArchitectureChannels::HEAD_PRODUCERS)
            ->prepareArchitecture(self::createStub(DependencyGraphInterface::class), self::createStub(ProfilerInterface::class), observation: $observation);
        $scope = new ProjectScopeJudgement();
        $observation->startSchedule($scope);
        if ($query) {
            $observation->expectQuery();
        }
        $facts = $observation->finish($scope, $identified ? new RuleExecutionIdentity() : null);
        if (!$configured || !$identified || $query) {
            self::assertNull($facts);

            return;
        }
        self::assertNotNull($facts);
        self::assertTrue($policy->isCurrentBinding($facts['binding']));
        self::assertSame(['binding' => $facts['binding'], 'prepared' => false, 'queried' => false, 'paths' => null], $facts);
    }

    #[Test]
    public function itRestrictsTheClassWalkToThePhysicalDeclarationCount(): void
    {
        $policy = $this->createMock(LayerPolicyPreparationInterface::class);
        $policy->method('isConfigured')->willReturn(true);
        $policy->method('isCurrentBinding')->willReturn(true);
        $scope = new ProjectScopeJudgement();
        $binding = new stdClass();
        $policy->expects(self::once())->method('startAssignmentSchedule')->with($binding, $scope, 2)->willReturn(true);
        $controller = self::createStub(DeclarationAttemptsInterface::class);
        $controller->method('begin')->willReturn(true);
        $observation = new ObservedPreparation($controller, 10);
        self::assertTrue($observation->begin());
        $graph = self::createStub(DependencyGraphInterface::class);
        $name = SymbolPath::fromClassFqn('Repeated');
        $file = RelativePath::fromString('Repeated.php');
        $graph->method('getClassLikeDeclarations')->willReturn([
            ClassLikeDeclaration::of(DeclarationPath::of($name, $file, DeclarationOrdinal::fromRank(0)), ClassType::Class_, false, false),
            ClassLikeDeclaration::of(DeclarationPath::of($name, $file, DeclarationOrdinal::fromRank(1)), ClassType::Class_, false, false),
        ]);
        $policy->expects(self::once())->method('prepare')->with($graph, [$name])->willReturn($binding);
        $this->preparation(architecture: $policy)->prepareArchitecture($graph, self::createStub(ProfilerInterface::class), observation: $observation);
        $observation->startSchedule($scope);
    }

    #[Test]
    public function itSkipsCircularDependencyDetectionWhenRuleDisabled(): void
    {
        $circular = $this->createMock(CircularDependencyPreparationInterface::class);
        $circular->expects(self::never())->method('prepare');
        $circular->expects(self::once())->method('reset');
        $participant = new class implements FileSetInspectionParticipantInterface {
            public int $resetCalls = 0;
            public int $inspectCalls = 0;

            public static function participantId(): string
            {
                return 'circular-test-participant';
            }

            public static function producerRuleName(): string
            {
                return CircularDependencyPreparationInterface::PRODUCER_RULE_NAME;
            }

            public function resetForRun(): void
            {
                ++$this->resetCalls;
            }

            public function inspect(array $eligibleFiles, AbsolutePath $projectRoot, ?Closure $observeSource = null): void
            {
                ++$this->inspectCalls;
            }
        };

        $preparation = $this->preparation(
            circular: $circular,
            disabled: [CircularDependencyPreparationInterface::PRODUCER_RULE_NAME],
            participants: [$participant],
        );
        $preparation->prepareCircularDependencies(
            self::createStub(DependencyGraphInterface::class),
            self::createStub(ProfilerInterface::class),
        );
        $inspection = $preparation->inspectFiles([], AbsolutePath::fromString('/project'), [], [], []);
        self::assertSame(['failures' => [], 'matchedVersions' => []], $inspection);

        self::assertSame(1, $participant->resetCalls);
        self::assertSame(0, $participant->inspectCalls);
    }

    /**
     * Every producer that reads the policy has to be off, not just the first
     * one. Asking about one of two is exactly the bug the split introduced:
     * `--only-rule=architecture.unassigned-class` left the policy unprepared
     * and the rule reached an unprepared collector.
     */
    #[Test]
    public function itResetsArchitecturePreparationWithoutDoingWorkWhenEveryLayerPolicyProducerIsDisabled(): void
    {
        $architecture = $this->architectureMock();
        $architecture->expects(self::never())->method('prepare');
        $architecture->expects(self::once())->method('reset');
        $profiler = $this->createMock(ProfilerInterface::class);
        $profiler->expects(self::never())->method('start');

        $this->preparation(
            architecture: $architecture,
            disabled: ArchitectureChannels::PRODUCERS,
        )->prepareArchitecture(
            self::createStub(DependencyGraphInterface::class),
            $profiler,
        );
    }

    /**
     * @param list<string> $only
     */
    #[Test]
    #[TestWith([[ArchitectureChannels::PRODUCER_RULE_NAME]])]
    #[TestWith([[ArchitectureChannels::INTERNAL_ACCESS]])]
    #[TestWith([[ArchitectureChannels::CONTRACT_LEAK]])]
    #[TestWith([[ArchitectureChannels::GROUP_CYCLE]])]
    #[TestWith([[ArchitectureChannels::FORBIDDEN_REACH]])]
    #[TestWith([[ArchitectureChannels::UNREACHED_DECLARATION]])]
    #[TestWith([[ArchitectureChannels::UNASSIGNED_CLASS_DIAGNOSTIC_NAME]])]
    #[TestWith([[ArchitectureChannels::LAYER_DECLARATION_PRODUCER_NAME]])]
    public function itPreparesArchitecturePolicyForEachHeadProducerAlone(array $only): void
    {
        $graph = self::createStub(DependencyGraphInterface::class);
        $architecture = $this->architectureMock();
        $architecture->method('hasEncapsulation')->willReturn(true);
        $architecture->expects(self::once())->method('prepare')->with($graph, []);
        $architecture->expects(self::never())->method('reset');

        $this->preparation(
            architecture: $architecture,
            only: $only,
            ruleOptions: [
                ArchitectureChannels::UNASSIGNED_CLASS_DIAGNOSTIC_NAME => ['mode' => 'warn'],
                ArchitectureChannels::UNREACHED_DECLARATION => ['enabled' => $only === [ArchitectureChannels::UNREACHED_DECLARATION]],
            ],
        )->prepareArchitecture($graph, self::createStub(ProfilerInterface::class));
    }

    #[Test]
    public function itSkipsPreparationWithoutAGitComparisonWhenHeadProducersAreDisabled(): void
    {
        $architecture = $this->architectureMock();
        $architecture->expects(self::never())->method('prepare');
        $architecture->expects(self::once())->method('reset');
        $this->preparation(architecture: $architecture, disabled: ArchitectureChannels::HEAD_PRODUCERS)
            ->prepareArchitecture(self::createStub(DependencyGraphInterface::class), self::createStub(ProfilerInterface::class));
    }

    #[Test]
    public function itPreparesArchitecturePolicyWhenLayerViolationRuleIsEnabled(): void
    {
        $graph = self::createStub(DependencyGraphInterface::class);
        $architecture = $this->architectureMock();
        $architecture->expects(self::once())->method('prepare')->with($graph, []);
        $architecture->expects(self::never())->method('reset');
        $profiler = $this->createMock(ProfilerInterface::class);
        $profiler->expects(self::once())->method('start')->with('architecture-prepare', 'pipeline');
        $profiler->expects(self::once())->method('stop')->with('architecture-prepare');

        $this->preparation(architecture: $architecture)->prepareArchitecture($graph, $profiler);
    }

    #[Test]
    public function itResetsCircularDependencyPreparationWithoutDoingWorkWhenRuleIsDisabled(): void
    {
        $circular = $this->createMock(CircularDependencyPreparationInterface::class);
        $circular->expects(self::never())->method('prepare');
        $circular->expects(self::once())->method('reset');
        $profiler = $this->createMock(ProfilerInterface::class);
        $profiler->expects(self::never())->method('start');

        $this->preparation(
            circular: $circular,
            disabled: [CircularDependencyPreparationInterface::PRODUCER_RULE_NAME],
        )->prepareCircularDependencies(
            self::createStub(DependencyGraphInterface::class),
            $profiler,
        );
    }

    /**
     * A rule switched off by its own options produced nothing and was prepared
     * in full anyway: the gate read the selectors alone, so `--disable-rule`
     * skipped the traversal and `rules: {…: {enabled: false}}` paid for it.
     *
     * @param array<string, mixed> $ruleOptions
     */
    #[Test]
    #[TestWith([[CircularDependencyPreparationInterface::PRODUCER_RULE_NAME => ['enabled' => false]]])]
    #[TestWith([[CircularDependencyPreparationInterface::PRODUCER_RULE_NAME => false]])]
    public function itSkipsCircularDependencyPreparationWhenItsOwnOptionsSwitchTheRuleOff(array $ruleOptions): void
    {
        $circular = $this->createMock(CircularDependencyPreparationInterface::class);
        $circular->expects(self::never())->method('prepare');
        $circular->expects(self::once())->method('reset');
        $profiler = $this->createMock(ProfilerInterface::class);
        $profiler->expects(self::never())->method('start');

        $this->preparation(circular: $circular, ruleOptions: $ruleOptions)->prepareCircularDependencies(
            self::createStub(DependencyGraphInterface::class),
            $profiler,
        );
    }

    /**
     * @param array<string, mixed> $ruleOptions
     */
    #[Test]
    #[TestWith([[
        ArchitectureChannels::PRODUCER_RULE_NAME => ['enabled' => false],
        ArchitectureChannels::INTERNAL_ACCESS => false,
        ArchitectureChannels::GROUP_CYCLE => false,
        ArchitectureChannels::FORBIDDEN_REACH => false,
        ArchitectureChannels::UNREACHED_DECLARATION => false,
        ArchitectureChannels::MEMBERSHIP_CHANGE => false,
        ArchitectureChannels::NEW_DECLARATION => false,
        ArchitectureChannels::UNASSIGNED_CLASS_DIAGNOSTIC_NAME => false,
        ArchitectureChannels::LAYER_DECLARATION_PRODUCER_NAME => false,
    ]])]
    #[TestWith([[
        ArchitectureChannels::PRODUCER_RULE_NAME => false,
        ArchitectureChannels::INTERNAL_ACCESS => ['enabled' => false],
        ArchitectureChannels::CONTRACT_LEAK => ['enabled' => false],
        ArchitectureChannels::GROUP_CYCLE => ['enabled' => false],
        ArchitectureChannels::FORBIDDEN_REACH => ['enabled' => false],
        ArchitectureChannels::UNREACHED_DECLARATION => ['enabled' => false],
        ArchitectureChannels::MEMBERSHIP_CHANGE => ['enabled' => false],
        ArchitectureChannels::NEW_DECLARATION => ['enabled' => false],
        ArchitectureChannels::UNASSIGNED_CLASS_DIAGNOSTIC_NAME => ['enabled' => false],
        ArchitectureChannels::LAYER_DECLARATION_PRODUCER_NAME => ['enabled' => false],
    ]])]
    public function itSkipsArchitecturePreparationWhenAllLayerProducersAreSwitchedOffByTheirOptions(array $ruleOptions): void
    {
        $architecture = $this->architectureMock();
        $architecture->expects(self::never())->method('prepare');
        $architecture->expects(self::once())->method('reset');
        $profiler = $this->createMock(ProfilerInterface::class);
        $profiler->expects(self::never())->method('start');

        $this->preparation(architecture: $architecture, ruleOptions: $ruleOptions)->prepareArchitecture(
            self::createStub(DependencyGraphInterface::class),
            $profiler,
        );
    }

    #[Test]
    public function itPreparesArchitecturePolicyForDeclarationWhenTheOldProducersAreInactive(): void
    {
        $architecture = $this->architectureMock();
        $architecture->expects(self::once())->method('prepare');
        $architecture->expects(self::never())->method('reset');

        $this->preparation(
            architecture: $architecture,
            ruleOptions: [ArchitectureChannels::PRODUCER_RULE_NAME => ['enabled' => false]],
        )->prepareArchitecture(
            self::createStub(DependencyGraphInterface::class),
            self::createStub(ProfilerInterface::class),
        );
    }

    #[Test]
    public function itSkipsFileSetInspectionWhenTheParticipantsOwnOptionsSwitchTheProducerOff(): void
    {
        $participant = new class implements FileSetInspectionParticipantInterface {
            public int $resetCalls = 0;
            public int $inspectCalls = 0;

            public static function participantId(): string
            {
                return 'options-gated-participant';
            }

            public static function producerRuleName(): string
            {
                return 'duplication.clone';
            }

            public function resetForRun(): void
            {
                ++$this->resetCalls;
            }

            public function inspect(array $eligibleFiles, AbsolutePath $projectRoot, ?Closure $observeSource = null): void
            {
                ++$this->inspectCalls;
            }
        };

        $this->preparation(
            participants: [$participant],
            ruleOptions: ['duplication.clone' => ['enabled' => false]],
        )->inspectFiles([], AbsolutePath::fromString('/project'), [], [], []);

        self::assertSame(1, $participant->resetCalls);
        self::assertSame(0, $participant->inspectCalls);
    }

    #[Test]
    public function itPreparesTheArchitectureProducerWhenOnlyADiagnosticChannelIsSelected(): void
    {
        $architecture = $this->architectureMock();
        $architecture->expects(self::once())->method('prepare');
        $this->preparation(
            architecture: $architecture,
            only: ['architecture.coverage-gap'],
        )->prepareArchitecture(
            self::createStub(DependencyGraphInterface::class),
            self::createStub(ProfilerInterface::class),
        );
    }

    /**
     * `InlineDirectiveRun::verdicts()` is the last hop of a value that also lands,
     * independently, in `DirectiveAuditReport::$sweep`
     * ({@see \Qualimetrix\Analysis\Run\Pipeline\AnalysisPipeline::auditDirectives()}).
     * A mutation that hardcodes the scope passed into the audit — while
     * leaving the report field alone — would keep that field correct and
     * every verdict self-consistent, so nothing downstream would catch it.
     * This spies on the actual {@see ThresholdDirectiveAuditInput} the
     * interface receives, which a `createStub()` double (unable to observe
     * its own arguments) cannot do.
     */
    #[Test]
    #[TestWith([DirectiveSweepScope::Narrow])]
    #[TestWith([DirectiveSweepScope::Full])]
    public function itPassesTheRequestedSweepScopeThroughToTheThresholdAudit(DirectiveSweepScope $sweep): void
    {
        $spy = new class implements ThresholdDirectiveAuditInterface {
            public ?ThresholdDirectiveAuditInput $received = null;

            public function verdicts(ThresholdDirectiveAuditInput $input): array
            {
                $this->received = $input;

                return [];
            }
        };

        $context = new AnalysisContext(metrics: new InMemoryMetricRepository());
        $executor = self::createStub(RuleExecutionInterface::class);
        $baseline = new RuleExecutionResult([], [], new RuleExclusionStats(), LevelActivity::empty());

        (new InlineDirectiveRun(self::createStub(InlineDirectivePolicyInterface::class), $spy))
            ->verdicts([], LevelActivity::empty(), \Qualimetrix\Analysis\Finding\Contract\ProjectScope\SubjectCoverageFacts::fromMeasured(new \Qualimetrix\Analysis\Finding\Contract\ProjectScope\ProjectScopeJudgement(), [], []), $context, $executor, $baseline, $sweep);

        self::assertSame($sweep, $spy->received?->sweep);
    }

    /**
     * @param (CircularDependencyPreparationInterface&MockObject)|null $circular
     * @param list<string> $only
     * @param list<string> $disabled
     * @param list<FileSetInspectionParticipantInterface> $participants
     * @param array<string, mixed> $ruleOptions
     */
    private function preparation(
        ?LayerPolicyPreparationInterface $architecture = null,
        ?CircularDependencyPreparationInterface $circular = null,
        array $only = [],
        array $disabled = [],
        array $participants = [],
        array $ruleOptions = [],
    ): RuleProducerPreparation {
        $metadata = [
            new RuleMetadata(ArchitectureChannels::DIRECTION_USE, DirectionUseOptions::class, '', [], false),
            new RuleMetadata(ArchitectureChannels::LAYER_DECLARATION_PRODUCER_NAME, LayerDeclarationOptions::class, '', [], false),
            new RuleMetadata(ArchitectureChannels::PRODUCER_RULE_NAME, LayerViolationOptions::class, '', [], false),
            new RuleMetadata(ArchitectureChannels::INTERNAL_ACCESS, InternalAccessOptions::class, '', [], false),
            new RuleMetadata(ArchitectureChannels::CONTRACT_LEAK, ContractLeakOptions::class, '', [], false),
            new RuleMetadata(ArchitectureChannels::GROUP_CYCLE, GroupCycleOptions::class, '', [], false),
            new RuleMetadata(ArchitectureChannels::FORBIDDEN_REACH, ForbiddenReachOptions::class, '', [], false),
            new RuleMetadata(ArchitectureChannels::UNREACHED_DECLARATION, UnreachedDeclarationOptions::class, '', [], false),
            new RuleMetadata(ArchitectureChannels::MEMBERSHIP_CHANGE, MembershipChangeOptions::class, '', [], false),
            new RuleMetadata(ArchitectureChannels::NEW_DECLARATION, NewDeclarationOptions::class, '', [], false),
            new RuleMetadata(ArchitectureChannels::UNASSIGNED_CLASS_DIAGNOSTIC_NAME, UnassignedClassOptions::class, '', [], false),
            new RuleMetadata(CircularDependencyPreparationInterface::PRODUCER_RULE_NAME, CircularDependencyOptions::class, '', [], false),
            new RuleMetadata('duplication.clone', CodeDuplicationOptions::class, '', [], false),
        ];
        $channelsByProducer = [
            ArchitectureChannels::DIRECTION_USE => DirectionUseValidator::channelDeclarations(),
            ArchitectureChannels::PRODUCER_RULE_NAME => LayerViolationRule::channelDeclarations(),
            ArchitectureChannels::INTERNAL_ACCESS => InternalAccessRule::channelDeclarations(),
            ArchitectureChannels::CONTRACT_LEAK => ContractLeakRule::channelDeclarations(),
            ArchitectureChannels::GROUP_CYCLE => GroupCycleRule::channelDeclarations(),
            ArchitectureChannels::FORBIDDEN_REACH => ForbiddenReachRule::channelDeclarations(),
            ArchitectureChannels::UNREACHED_DECLARATION => UnreachedDeclarationRule::channelDeclarations(),
            ArchitectureChannels::MEMBERSHIP_CHANGE => MembershipChangeRule::channelDeclarations(),
            ArchitectureChannels::NEW_DECLARATION => NewDeclarationRule::channelDeclarations(),
            ArchitectureChannels::LAYER_DECLARATION_PRODUCER_NAME => [
                ...LayerDeclarationRule::channelDeclarations(),
                ...LayerDeclarationValidator::channelDeclarations(),
            ],
            ArchitectureChannels::UNASSIGNED_CLASS_DIAGNOSTIC_NAME => UnassignedClassRule::channelDeclarations(),
            CircularDependencyPreparationInterface::PRODUCER_RULE_NAME => CircularDependencyRule::channelDeclarations(),
            'duplication.clone' => CodeDuplicationRule::channelDeclarations(),
        ];
        $declarations = [];
        $channelKeys = [];
        $support = [];
        foreach ($channelsByProducer as $producer => $channels) {
            $declarations = [...$declarations, ...$channels];
            $channelKeys[$producer] = array_keys($channels);
            $support[$producer] = false;
        }
        $universe = new ChannelUniverse($declarations, $channelKeys, $support, new ResolvedComputedMetricDefinitions([]), ...self::unusedReachPorts());
        $document = ResolvedOptionsFixture::document([['source' => 'config', 'values' => [
            'rules' => $ruleOptions,
            'only_rules' => $only,
            'disabled_rules' => $disabled,
        ]]], AbsolutePath::fromString('/project'), $metadata);
        $registry = new RuleOptionsRegistry();
        $registry->replace(ResolvedOptionsFixture::ready(FindingConfiguration::fromDocument($document), $metadata, channels: $universe));

        $producerGate = new RuleSelectorProducerGate($registry);

        return new RuleProducerPreparation(
            $architecture ?? self::createStub(LayerPolicyPreparationInterface::class),
            $circular ?? self::createStub(CircularDependencyPreparationInterface::class),
            new FileSetInspectionComposite(
                $participants,
                $producerGate,
                self::createStub(ProfilerInterface::class),
            ),
            $producerGate,
        );
    }

    private function architectureMock(): LayerPolicyPreparationInterface&MockObject
    {
        return $this->createMock(LayerPolicyPreparationInterface::class);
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
