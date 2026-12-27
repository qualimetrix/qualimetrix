<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Architecture\Unit;

use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyLocationInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Evidence\DependencyModel\DependencyGraphBuilder;
use Qualimetrix\Analysis\Evidence\DependencyModel\UnplacedExternalClassSpelling;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag;
use Qualimetrix\Analysis\Evidence\Measurement\Repository\InMemoryMetricRepository;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelPublication;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelSelectionRole;
use Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel;
use Qualimetrix\Analysis\Finding\Contract\Control\ControlScope;
use Qualimetrix\Analysis\Finding\Contract\EnablementDecision;
use Qualimetrix\Analysis\Finding\Contract\Location;
use Qualimetrix\Analysis\Finding\Contract\OccurrenceKey;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ProjectScopeDoor;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ProjectScopeJudgement;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Finding\Contract\Rule\CliAliasReader;
use Qualimetrix\Analysis\Finding\Contract\RuleEnablement;
use Qualimetrix\Analysis\Finding\Contract\Selection\AuthoredCellDecision;
use Qualimetrix\Analysis\Finding\Contract\Selection\CellAdmission;
use Qualimetrix\Analysis\Finding\Contract\Selection\CellSwitch;
use Qualimetrix\Analysis\Finding\Contract\Selection\SelectionCellAddress;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Analysis\Finding\Population\PopulationSession;
use Qualimetrix\Analysis\Policy\Architecture\ArchitecturePolicy;
use Qualimetrix\Analysis\Policy\Architecture\InternalAccess\InternalAccessOptions;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ExcludeSpec;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerDefinition;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerLifecycle;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerPolicy;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerRegistry;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MembershipSpec;
use Qualimetrix\Analysis\Policy\Architecture\Layer\TemplateLayerDefinition;
use Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\LayerDeclarationOptions;
use Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\LayerDeclarationRule;
use Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\LayerDeclarationValidator;
use Qualimetrix\Analysis\Policy\Architecture\LayerEdge\OwnedLayerTargets;
use Qualimetrix\Analysis\Policy\Architecture\LayerViolation\LayerViolationFinding;
use Qualimetrix\Analysis\Policy\Architecture\LayerViolation\LayerViolationOptions;
use Qualimetrix\Analysis\Policy\Architecture\LayerViolation\LayerViolationRule;
use Qualimetrix\Analysis\Policy\Architecture\Observation\LayerEdge;
use Qualimetrix\Analysis\Policy\Architecture\Observation\LayerEvidenceCollector;
use Qualimetrix\Analysis\Policy\Architecture\UnassignedClass\UnassignedClassOptions;
use Qualimetrix\Analysis\Policy\Architecture\View\CoverageMode;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewDefinition;
use Qualimetrix\Analysis\Policy\Inline\Contract\Directive\DeclarationBinding;
use Qualimetrix\Analysis\Policy\Inline\Contract\Directive\DeclarationReach;
use Qualimetrix\Analysis\Policy\Inline\Contract\Suppression\Suppression;
use Qualimetrix\Analysis\Policy\Inline\Contract\Suppression\SuppressionType;
use Qualimetrix\Analysis\Policy\Inline\Suppression\SuppressionFilter;
use Qualimetrix\Analysis\Run\Pipeline\AnalysisPipeline;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\LogicalClassPath;
use Qualimetrix\Core\Symbol\MetricSubject;
use Qualimetrix\Core\Symbol\SymbolLevel;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Tests\Analysis\Policy\Architecture\Support\AllowListBuilder;
use Qualimetrix\Tests\Analysis\Policy\Architecture\Support\LayerVerdicts;
use Qualimetrix\Tests\Analysis\Policy\Architecture\Support\ProcessorBuilder;

#[CoversClass(LayerViolationRule::class)]
#[CoversClass(LayerViolationFinding::class)]
#[CoversClass(OwnedLayerTargets::class)]
final class LayerViolationRuleTest extends TestCase
{
    /**
     * Per-test scratch processor shared between {@see buildRule()} and
     * {@see buildContext()}. {@see buildContext()} primes the processor
     * with the architecture under test so the rule under test reads the
     * prepared configuration through the injected processor instance.
     */
    private ArchitecturePolicy $processor;

    protected function setUp(): void
    {
        $this->processor = new ArchitecturePolicy();
    }

    #[Test]
    public function itExposesItsNameCliAliasesChannelsAndDescriptionPerContract(): void
    {
        $options = new LayerViolationOptions();
        $rule = new LayerViolationRule($options, new LayerEvidenceCollector(static fn() => $options, static fn() => new UnassignedClassOptions(), static fn() => new LayerDeclarationOptions(), $this->processor, static fn() => new InternalAccessOptions(enabled: false), static fn() => new \Qualimetrix\Analysis\Policy\Architecture\GroupCycle\GroupCycleOptions(enabled: false), static fn() => new \Qualimetrix\Analysis\Policy\Architecture\ContractLeak\ContractLeakOptions(enabled: false)));

        self::assertSame('architecture.layer-violation', $rule->getName());
        self::assertSame(LayerViolationOptions::class, LayerViolationRule::getOptionsClass());
        // Two aliases, not three: the unassigned-class gate went with the
        // producer that owns it.
        self::assertSame([
            'layer-violation' => 'enabled',
            'layer-violation-severity' => 'severity',
        ], CliAliasReader::read(LayerViolationRule::class));
        self::assertSame(
            ['architecture.layer-violation'],
            array_keys(LayerViolationRule::channelDeclarations()),
        );
        self::assertStringContainsString('layer', strtolower($rule::getDescription()));
    }

    #[Test]
    public function itReturnsNoFindingsWhenDisabled(): void
    {
        $rule = $this->buildRule(new LayerViolationOptions(enabled: false));

        $arch = $this->buildArchitecture(
            layers: [
                'controller' => ['App\\Controller'],
                'repository' => ['App\\Repository'],
            ],
            allow: ['controller' => []],
        );

        $graph = $this->buildGraph([
            $this->buildDependency('App\\Controller', 'UserController', 'App\\Repository', 'UserRepository'),
        ]);

        self::assertSame([], $rule->analyze($this->buildContext($graph, $arch)));
    }

    /**
     * The shared walk memoises per context, so an answer given before the run
     * primed the policy would be pinned for the rest of that run — both
     * verdicts silently reporting nothing. Refusing the state is what keeps
     * the memo honest; the second half is the part that goes red if the refusal
     * is replaced by a `return null`.
     */
    #[Test]
    public function itRefusesAnUnpreparedPolicyRatherThanMemoizingAbsentEvidence(): void
    {
        $rule = $this->buildRule(new LayerViolationOptions(severity: Severity::Error));

        $arch = $this->buildArchitecture(
            layers: [
                'controller' => ['App\\Controller'],
                'repository' => ['App\\Repository'],
            ],
            allow: ['controller' => []],
        );

        $repo = new InMemoryMetricRepository();
        $this->registerClass($repo, 'App\\Controller', 'UserController');
        $this->registerClass($repo, 'App\\Repository', 'UserRepository');

        $graph = $this->buildGraph([
            $this->buildDependency('App\\Controller', 'UserController', 'App\\Repository', 'UserRepository'),
        ]);

        $context = $this->buildContext($graph, null, $repo);

        try {
            $rule->analyze($context);
            self::fail('An unprepared ArchitecturePolicy must be refused, not answered with absent evidence.');
        } catch (LogicException $exception) {
            self::assertStringContainsString('unprepared ArchitecturePolicy', $exception->getMessage());
        }

        ProcessorBuilder::prepared($arch, $graph, $repo, $this->processor);

        self::assertNotSame(
            [],
            $this->filterByRule($rule->analyze($context), LayerViolationRule::NAME),
            'The refusal must leave nothing memoised: once the run prepares the policy, the same context has to'
            . ' yield the real verdict.',
        );
    }

    #[Test]
    public function itReturnsNoFindingsForAnEmptyArchitecture(): void
    {
        $rule = $this->buildRule(new LayerViolationOptions());

        $arch = new ViewDefinition(
            new LayerRegistry([]),
            new LayerPolicy([]),
            CoverageMode::Ignore,
        );

        $graph = $this->buildGraph([
            $this->buildDependency('App\\Controller', 'UserController', 'App\\Repository', 'UserRepository'),
        ]);

        self::assertSame([], $rule->analyze($this->buildContext($graph, $arch)));
    }

    #[Test]
    public function itProducesOnlyLayerDiagnosticsWhenTheDependencyGraphIsNull(): void
    {
        // With no graph, layer-violation cannot fire, but the per-class iteration
        // still drives unreachable-layer / potential-shadow.
        $rule = $this->buildRule(new LayerViolationOptions());

        $arch = $this->buildArchitecture(
            layers: ['controller' => ['App\\Controller']],
            allow: [],
        );

        // No classes either → no diagnostics.
        $findings = $rule->analyze($this->buildContext(null, $arch));
        // unreachable-layer fires because the controller layer matched nothing.
        self::assertCount(1, $findings);
        self::assertSame(LayerDeclarationValidator::UNREACHABLE_LAYER_DIAGNOSTIC_NAME, $findings[0]->ruleName);
    }

    #[Test]
    public function itProducesNoFindingForAnAllowedEdge(): void
    {
        $rule = $this->buildRule(new LayerViolationOptions());

        $arch = $this->buildArchitecture(
            layers: [
                'controller' => ['App\\Controller'],
                'service' => ['App\\Service'],
            ],
            allow: ['controller' => ['service']],
        );

        $repo = new InMemoryMetricRepository();
        $this->registerClass($repo, 'App\\Controller', 'UserController');
        $this->registerClass($repo, 'App\\Service', 'UserService');

        $graph = $this->buildGraph([
            $this->buildDependency('App\\Controller', 'UserController', 'App\\Service', 'UserService'),
        ]);

        $findings = $rule->analyze($this->buildContext($graph, $arch, $repo));

        // No layer findings; no unreachable-layer (both layers had hits); no shadow.
        self::assertSame([], $findings);
    }

    #[Test]
    public function itReportsAForbiddenEdgeWithTheExpectedFindingFields(): void
    {
        $rule = $this->buildRule(new LayerViolationOptions(severity: Severity::Error));

        $arch = $this->buildArchitecture(
            layers: [
                'controller' => ['App\\Controller'],
                'service' => ['App\\Service'],
                'repository' => ['App\\Repository'],
            ],
            allow: [
                'controller' => ['service'],
                'service' => ['repository'],
            ],
        );

        $repo = new InMemoryMetricRepository();
        $this->registerClass($repo, 'App\\Controller', 'UserController');
        $this->registerClass($repo, 'App\\Service', 'UserService');
        $this->registerClass($repo, 'App\\Repository', 'UserRepository');

        $source = SymbolPath::forClass('App\\Controller', 'UserController');
        $target = SymbolPath::forClass('App\\Repository', 'UserRepository');
        $location = new Location(RelativePath::fromString('src/Controller/UserController.php'), 42, precise: true);

        $dependency = $this->dependency($source, $target, DependencyType::New_, $location);
        $graph = $this->buildGraph([$dependency]);

        $findings = $this->filterByRule($rule->analyze($this->buildContext($graph, $arch, $repo)), LayerViolationRule::NAME);

        self::assertCount(1, $findings);
        $finding = $findings[0];

        self::assertSame('architecture.layer-violation', $finding->ruleName);
        self::assertSame(Severity::Error, $finding->severity);
        self::assertSame($source, $finding->symbolPath);
        self::assertSame(
            MetricSubject::declaration($dependency->source)->toCanonical(),
            $finding->subject->toCanonical(),
        );
        self::assertNotNull($finding->occurrenceKey);
        self::assertEquals($location, $finding->location);
        self::assertSame($target, $finding->dependencyTarget);
        self::assertSame(DependencyType::New_, $finding->dependencyType);
        self::assertStringContainsString('Layer "controller" must not depend on layer "repository"', $finding->message);
        self::assertStringContainsString('App\\Controller\\UserController', $finding->message);
        self::assertStringContainsString('App\\Repository\\UserRepository', $finding->message);

        $recommendation = $finding->recommendation;
        self::assertNotNull($recommendation);
        self::assertSame(
            'Allowed targets for layer "controller": service.'
            . ' Move the dependency to the target owner, depend on a port owned by the source layer,'
            . ' or ask the architecture owner to change the declared direction.',
            $recommendation,
        );
    }

    #[Test]
    public function itRendersGlobAllowTargetsAsTheirPatternStringsInTheRecommendation(): void
    {
        // Step C regression: when the source's allow row contains only
        // glob / captured selectors, the recommendation must NOT fall back to
        // "not allowed to depend on any other declared layer" — that wording
        // would be factually wrong. Pattern strings render verbatim so the
        // user sees the shape they can copy back into config.
        $rule = $this->buildRule(new LayerViolationOptions());

        $registry = new LayerRegistry([
            new LayerDefinition('controller', new MembershipSpec(['App\\Controller'])),
            new LayerDefinition('user-repository', new MembershipSpec(['App\\User\\Repository'])),
            new LayerDefinition('service', new MembershipSpec(['App\\Service'])),
        ]);
        $policy = new \Qualimetrix\Analysis\Policy\Architecture\Layer\LayerPolicy([
            new \Qualimetrix\Analysis\Policy\Architecture\Allow\AllowListEntry(
                \Qualimetrix\Analysis\Policy\Architecture\Allow\LayerSelector::exact('controller'),
                [new \Qualimetrix\Analysis\Policy\Architecture\Allow\AllowTarget(
                    \Qualimetrix\Analysis\Policy\Architecture\Allow\LayerSelector::glob('*-repository'),
                )],
            ),
        ]);
        $arch = new ViewDefinition($registry, $policy, CoverageMode::Ignore);

        $repo = new InMemoryMetricRepository();
        $this->registerClass($repo, 'App\\Controller', 'UserController');
        $this->registerClass($repo, 'App\\Service', 'UserService');
        $this->registerClass($repo, 'App\\User\\Repository', 'UserRepository');

        $graph = $this->buildGraph([
            $this->buildDependency('App\\Controller', 'UserController', 'App\\Service', 'UserService'),
        ]);

        $findings = $this->filterByRule($rule->analyze($this->buildContext($graph, $arch, $repo)), LayerViolationRule::NAME);

        self::assertCount(1, $findings);
        $recommendation = $findings[0]->recommendation;
        self::assertNotNull($recommendation);
        self::assertStringContainsString('Allowed targets for layer "controller": *-repository', $recommendation);
        self::assertStringNotContainsString('not allowed to depend on any', $recommendation);
    }

    #[Test]
    public function itFallsBackToEmptyAllowListWordingInTheRecommendation(): void
    {
        $rule = $this->buildRule(new LayerViolationOptions());

        $arch = $this->buildArchitecture(
            layers: [
                'core' => ['App\\Core'],
                'service' => ['App\\Service'],
            ],
            allow: [
                'core' => [],
            ],
        );

        $repo = new InMemoryMetricRepository();
        $this->registerClass($repo, 'App\\Core', 'Kernel');
        $this->registerClass($repo, 'App\\Service', 'UserService');

        $graph = $this->buildGraph([
            $this->buildDependency('App\\Core', 'Kernel', 'App\\Service', 'UserService'),
        ]);

        $findings = $this->filterByRule($rule->analyze($this->buildContext($graph, $arch, $repo)), LayerViolationRule::NAME);

        self::assertCount(1, $findings);
        $recommendation = $findings[0]->recommendation;
        self::assertNotNull($recommendation);
        self::assertStringContainsString(
            'Layer "core" is not allowed to depend on any other declared layer.'
            . ' Move the dependency to the target owner, depend on a port owned by the source layer,'
            . ' or ask the architecture owner to change the declared direction.',
            $recommendation,
        );
    }

    #[Test]
    public function itProducesOneFindingPerUseSite(): void
    {
        $rule = $this->buildRule(new LayerViolationOptions());

        $arch = $this->buildArchitecture(
            layers: [
                'controller' => ['App\\Controller'],
                'repository' => ['App\\Repository'],
            ],
            allow: ['controller' => []],
        );

        $repo = new InMemoryMetricRepository();
        $this->registerClass($repo, 'App\\Controller', 'UserController');
        $this->registerClass($repo, 'App\\Repository', 'UserRepository');

        $source = SymbolPath::forClass('App\\Controller', 'UserController');
        $target = SymbolPath::forClass('App\\Repository', 'UserRepository');

        $graph = $this->buildGraph([
            $this->dependency($source, $target, DependencyType::New_, new Location(RelativePath::fromString('a.php'), 10)),
            $this->dependency($source, $target, DependencyType::TypeHint, new Location(RelativePath::fromString('a.php'), 20)),
        ]);

        $findings = $this->filterByRule($rule->analyze($this->buildContext($graph, $arch, $repo)), LayerViolationRule::NAME);

        self::assertCount(2, $findings);
        self::assertSame(10, $findings[0]->location->line);
        self::assertSame(20, $findings[1]->location->line);
        self::assertNotSame($findings[0]->occurrenceKey?->value, $findings[1]->occurrenceKey?->value);
    }

    #[Test]
    public function itKeepsIdenticalSemanticEdgesStableAcrossUseSiteLocations(): void
    {
        $rule = $this->buildRule(new LayerViolationOptions());
        $architecture = $this->buildArchitecture([
            'controller' => ['App\\Controller'],
            'repository' => ['App\\Repository'],
        ], ['controller' => []]);
        $repository = new InMemoryMetricRepository();
        $this->registerClass($repository, 'App\\Controller', 'Controller');
        $this->registerClass($repository, 'App\\Repository', 'Repository');
        $source = SymbolPath::forClass('App\\Controller', 'Controller');
        $target = SymbolPath::forClass('App\\Repository', 'Repository');
        $findings = $this->filterByRule(
            $rule->analyze($this->buildContext($this->buildGraph([
                $this->dependency($source, $target, DependencyType::New_, new Location(RelativePath::fromString('src/Controller.php'), 10)),
                $this->dependency($source, $target, DependencyType::New_, new Location(RelativePath::fromString('src/Controller.php'), 20)),
            ]), $architecture, $repository)),
            LayerViolationRule::NAME,
        );

        self::assertCount(2, $findings);
        self::assertSame($findings[0]->occurrenceKey?->value, $findings[1]->occurrenceKey?->value);
        self::assertSame([10, 20], array_map(
            static fn(\Qualimetrix\Analysis\Finding\Contract\Finding $finding): ?int => $finding->location->line,
            $findings,
        ));
    }

    #[Test]
    public function itUsesTheExactSourceSubjectWhenTheLogicalTargetIsNotOwned(): void
    {
        $rule = $this->buildRule(new LayerViolationOptions());
        $architecture = $this->buildArchitecture([
            'controller' => ['App\\Controller'],
            'vendor' => ['Vendor'],
        ], ['controller' => []]);
        $source = SymbolPath::forClass('App\\Controller', 'Controller');
        $dependency = $this->dependency(
            $source,
            SymbolPath::forClass('Vendor', 'External'),
            DependencyType::New_,
            new Location(RelativePath::fromString('src/Controller.php'), 12),
        );

        $findings = $this->filterByRule(
            $rule->analyze($this->buildContext($this->buildGraph([$dependency]), $architecture)),
            LayerViolationRule::NAME,
        );

        self::assertCount(1, $findings);
        self::assertSame(MetricSubject::declaration($dependency->source)->toCanonical(), $findings[0]->subject->toCanonical());
    }

    #[Test]
    public function itAttributesAnOwnedTargetViolationToItsExactSource(): void
    {
        $rule = $this->buildRule(new LayerViolationOptions());
        $architecture = $this->buildArchitecture([
            'controller' => ['App\\Controller'],
            'repository' => ['App\\Repository'],
        ], ['controller' => []]);
        $repository = new InMemoryMetricRepository();
        $this->registerClass($repository, 'App\\Controller', 'Controller');
        $targetSubject = $this->registerClass($repository, 'App\\Repository', 'Repository');
        $dependency = $this->buildDependency('App\\Controller', 'Controller', 'App\\Repository', 'Repository');

        $findings = $this->filterByRule(
            $rule->analyze($this->buildContext($this->buildGraph([$dependency]), $architecture, $repository)),
            LayerViolationRule::NAME,
        );

        self::assertCount(1, $findings);
        self::assertSame(MetricSubject::declaration($dependency->source)->toCanonical(), $findings[0]->subject->toCanonical());
        self::assertSame(OccurrenceKey::semantic('architecture.layer-violation', [
            'view' => 'default',
            'source' => $dependency->source->toCanonical(),
            'target' => $dependency->targetLogical()->toCanonical(),
            'type' => $dependency->type->value,
        ])->value, $findings[0]->occurrenceKey?->value);
        self::assertSame($dependency->sourceLogical(), $findings[0]->symbolPath);
    }

    #[Test]
    public function itKeepsDuplicateExactSourceDeclarationsIndependentlyControlledWhenTargetIsUnowned(): void
    {
        $rule = $this->buildRule(new LayerViolationOptions());
        $architecture = $this->buildArchitecture([
            'controller' => ['App\\Controller'],
            'vendor' => ['Vendor'],
        ], ['controller' => []]);
        $sourceLogical = SymbolPath::forClass('App\\Controller', 'Controller');
        $target = new LogicalClassPath(SymbolPath::forClass('Vendor', 'External'));
        $firstSource = DeclarationPath::of($sourceLogical, RelativePath::fromString('src/ControllerFirst.php'), DeclarationOrdinal::fromRank(0));
        $secondSource = DeclarationPath::of($sourceLogical, RelativePath::fromString('src/ControllerSecond.php'), DeclarationOrdinal::fromRank(0));
        $firstSubject = MetricSubject::declaration($firstSource);
        $secondSubject = MetricSubject::declaration($secondSource);
        $dependencies = [
            Dependency::ofKind($firstSource, $target, DependencyType::New_, new Location(RelativePath::fromString('src/ControllerFirst.php'), 5)),
            Dependency::ofKind($secondSource, $target, DependencyType::New_, new Location(RelativePath::fromString('src/ControllerSecond.php'), 5)),
        ];

        $findings = $this->filterByRule(
            $rule->analyze($this->buildContext($this->buildGraph($dependencies), $architecture)),
            LayerViolationRule::NAME,
        );
        self::assertSame([$firstSubject->toCanonical(), $secondSubject->toCanonical()], array_map(
            static fn(\Qualimetrix\Analysis\Finding\Contract\Finding $finding): string => $finding->subject->toCanonical(),
            $findings,
        ));

        $filter = new SuppressionFilter();
        $result = $filter->apply($findings, ['src/ControllerFirst.php' => [new Suppression(
            rule: LayerViolationRule::NAME,
            reason: 'Only the first exact source declaration is accepted.',
            line: 1,
            type: SuppressionType::Symbol,
            position: 0,
            binding: new DeclarationBinding($firstSubject, ControlScope::Class_, DeclarationReach::whole(null, 'test')),
        )]]);
        self::assertSame([false, true], array_map(
            static fn($finding): bool => \in_array($finding, $result->retained, true),
            $findings,
        ));
    }

    #[Test]
    public function itCountsOwnedTargetsWithinTheSameSourceLogicalTargetOccurrence(): void
    {
        $rule = $this->buildRule(new LayerViolationOptions());
        $architecture = $this->buildArchitecture([
            'controller' => ['App\\Controller'],
            'repository' => ['App\\Repository'],
        ], ['controller' => []]);
        $repository = new InMemoryMetricRepository();
        $this->registerClass($repository, 'App\\Controller', 'Controller');
        $second = $this->registerClass($repository, 'App\\Repository', 'Repository', 'src/RepositorySecond.php', 20);
        $first = $this->registerClass($repository, 'App\\Repository', 'Repository', 'src/RepositoryFirst.php', 10);
        $dependency = $this->buildDependency('App\\Controller', 'Controller', 'App\\Repository', 'Repository');

        $findings = $this->filterByRule(
            $rule->analyze($this->buildContext($this->buildGraph([$dependency]), $architecture, $repository)),
            LayerViolationRule::NAME,
        );

        self::assertCount(2, $findings);
        self::assertSame(
            array_fill(0, 2, MetricSubject::declaration($dependency->source)->toCanonical()),
            array_map(static fn(\Qualimetrix\Analysis\Finding\Contract\Finding $finding): string => $finding->subject->toCanonical(), $findings),
        );
        self::assertSame([
            $this->targetOccurrence($dependency),
            $this->targetOccurrence($dependency),
        ], array_map(static fn(\Qualimetrix\Analysis\Finding\Contract\Finding $finding): ?string => $finding->occurrenceKey?->value, $findings));
        self::assertSame($findings[0]->occurrenceKey?->value, $findings[1]->occurrenceKey?->value);
    }

    #[Test]
    public function itAppendsForbiddenEdgeFindingsInGraphAndCanonicalTargetOrder(): void
    {
        $rule = $this->buildRule(new LayerViolationOptions());
        $architecture = $this->buildArchitecture([
            'controller' => ['App\\Controller'],
            'service' => ['App\\Service'],
            'repository' => ['App\\Repository'],
        ], ['controller' => ['service']]);
        $repository = new InMemoryMetricRepository();
        $this->registerClass($repository, 'App\\Controller', 'FirstController');
        $this->registerClass($repository, 'App\\Controller', 'SecondController');
        $this->registerClass($repository, 'App\\Service', 'AllowedService');
        $secondTarget = $this->registerClass($repository, 'App\\Repository', 'Repository', 'src/RepositorySecond.php', 20);
        $firstTarget = $this->registerClass($repository, 'App\\Repository', 'Repository', 'src/RepositoryFirst.php', 10);

        $dependencies = [
            $this->buildDependency('App\\Controller', 'FirstController', 'App\\Repository', 'Repository'),
            $this->buildDependency('App\\Controller', 'FirstController', 'App\\Service', 'AllowedService'),
            $this->buildDependency('App\\Controller', 'SecondController', 'App\\Repository', 'Repository'),
        ];

        $findings = $this->filterByRule(
            $rule->analyze($this->buildContext($this->buildGraph($dependencies), $architecture, $repository)),
            LayerViolationRule::NAME,
        );

        self::assertCount(4, $findings);
        self::assertSame([
            $this->targetOccurrence($dependencies[0]),
            $this->targetOccurrence($dependencies[0]),
            $this->targetOccurrence($dependencies[2]),
            $this->targetOccurrence($dependencies[2]),
        ], array_map(
            static fn(\Qualimetrix\Analysis\Finding\Contract\Finding $finding): ?string => $finding->occurrenceKey?->value,
            $findings,
        ));
        self::assertSame([
            MetricSubject::declaration($dependencies[0]->source)->toCanonical(),
            MetricSubject::declaration($dependencies[0]->source)->toCanonical(),
            MetricSubject::declaration($dependencies[2]->source)->toCanonical(),
            MetricSubject::declaration($dependencies[2]->source)->toCanonical(),
        ], array_map(
            static fn(\Qualimetrix\Analysis\Finding\Contract\Finding $finding): string => $finding->subject->toCanonical(),
            $findings,
        ));
    }

    #[Test]
    public function itKeepsDuplicateExactSourcesWhenTheLogicalTargetIsOwned(): void
    {
        $source = SymbolPath::forClass('App\\Controller', 'Controller');
        $target = SymbolPath::forClass('App\\Repository', 'Repository');
        $targetSubject = MetricSubject::declaration(DeclarationPath::of($target, RelativePath::fromString('src/Repository.php'), DeclarationOrdinal::fromRank(0)));
        $first = DeclarationPath::of($source, RelativePath::fromString('src/First.php'), DeclarationOrdinal::fromRank(0));
        $second = DeclarationPath::of($source, RelativePath::fromString('src/Second.php'), DeclarationOrdinal::fromRank(1));
        $registry = new LayerRegistry([
            new LayerDefinition('controller', new MembershipSpec(['App\\Controller'])),
            new LayerDefinition('repository', new MembershipSpec(['App\\Repository'])),
        ]);
        $findings = [];
        foreach ([$first, $second] as $declaration) {
            $dependency = Dependency::ofKind($declaration, new LogicalClassPath($target), DependencyType::New_, new Location(RelativePath::fromString('src/UseSite.php'), 5));
            $findings[] = (new LayerViolationFinding(
                edge: new LayerEdge(
                    dependency: $dependency,
                    fromMatch: $registry->resolveAll($source)[0],
                    toMatch: $registry->resolveAll($target)[0],
                ),
                ownedTargets: [$targetSubject],
                ruleName: LayerViolationRule::NAME,
                severity: Severity::Warning,
                recommendation: 'Use an allowed dependency.',
            ))->toFindings('default')[0];
        }

        self::assertSame([MetricSubject::declaration($first)->toCanonical(), MetricSubject::declaration($second)->toCanonical()], array_map(
            static fn(\Qualimetrix\Analysis\Finding\Contract\Finding $finding): string => $finding->subject->toCanonical(),
            $findings,
        ));
        self::assertNotSame($findings[0]->occurrenceKey?->value, $findings[1]->occurrenceKey?->value);
    }

    private function targetOccurrence(Dependency $dependency): string
    {
        return OccurrenceKey::semantic('architecture.layer-violation', [
            'view' => 'default',
            'source' => $dependency->source->toCanonical(),
            'target' => $dependency->targetLogical()->toCanonical(),
            'type' => $dependency->type->value,
        ])->value;
    }

    #[Test]
    public function itResolvesOwnedTargetDeclarationsInCanonicalOrder(): void
    {
        $repository = new InMemoryMetricRepository();
        $second = $this->registerClass($repository, 'App\\Repository', 'Repository', 'src/RepositorySecond.php', 20);
        $first = $this->registerClass($repository, 'App\\Repository', 'Repository', 'src/RepositoryFirst.php', 10);

        $targets = OwnedLayerTargets::fromDeclarations($repository->allDeclarations())->forLogical(
            SymbolPath::forClass('App\\Repository', 'Repository'),
        );

        self::assertSame([$first->toCanonical(), $second->toCanonical()], array_map(
            static fn(MetricSubject $subject): string => $subject->toCanonical(),
            $targets,
        ));
    }

    #[Test]
    public function itBuildsZeroOneAndManyPolicyApprovedTargetFindings(): void
    {
        $source = SymbolPath::forClass('App\\Controller', 'Controller');
        $target = SymbolPath::forClass('App\\Repository', 'Repository');
        $registry = new LayerRegistry([
            new LayerDefinition('controller', new MembershipSpec(['App\\Controller'])),
            new LayerDefinition('repository', new MembershipSpec(['App\\Repository'])),
        ]);
        $fromMatch = $registry->resolveAll($source)[0];
        $toMatch = $registry->resolveAll($target)[0];
        $dependency = $this->dependency(
            $source,
            $target,
            DependencyType::New_,
            new Location(RelativePath::fromString('src/Controller.php'), 12),
        );
        $first = MetricSubject::declaration(DeclarationPath::of($target, RelativePath::fromString('src/RepositoryFirst.php'), DeclarationOrdinal::fromRank(0)));
        $second = MetricSubject::declaration(DeclarationPath::of($target, RelativePath::fromString('src/RepositorySecond.php'), DeclarationOrdinal::fromRank(0)));

        $fallback = new LayerViolationFinding(
            edge: new LayerEdge(
                dependency: $dependency,
                fromMatch: $fromMatch,
                toMatch: $toMatch,
            ),
            ownedTargets: [],
            ruleName: LayerViolationRule::NAME,
            severity: Severity::Warning,
            recommendation: 'Policy recommendation.',
        );
        $one = new LayerViolationFinding(
            edge: new LayerEdge(
                dependency: $dependency,
                fromMatch: $fromMatch,
                toMatch: $toMatch,
            ),
            ownedTargets: [$first],
            ruleName: LayerViolationRule::NAME,
            severity: Severity::Warning,
            recommendation: 'Policy recommendation.',
        );
        $many = new LayerViolationFinding(
            edge: new LayerEdge(
                dependency: $dependency,
                fromMatch: $fromMatch,
                toMatch: $toMatch,
            ),
            ownedTargets: [$first, $second],
            ruleName: LayerViolationRule::NAME,
            severity: Severity::Warning,
            recommendation: 'Policy recommendation.',
        );

        $fallbackFindings = $fallback->toFindings('default');
        $oneFindings = $one->toFindings('default');
        $manyFindings = $many->toFindings('default');

        self::assertSame(MetricSubject::declaration($dependency->source)->toCanonical(), $fallbackFindings[0]->subject->toCanonical());
        self::assertSame([MetricSubject::declaration($dependency->source)->toCanonical()], array_map(
            static fn(\Qualimetrix\Analysis\Finding\Contract\Finding $finding): string => $finding->subject->toCanonical(),
            $oneFindings,
        ));
        self::assertSame(array_fill(0, 2, MetricSubject::declaration($dependency->source)->toCanonical()), array_map(
            static fn(\Qualimetrix\Analysis\Finding\Contract\Finding $finding): string => $finding->subject->toCanonical(),
            $manyFindings,
        ));
        self::assertCount(1, $fallbackFindings);
        self::assertCount(1, $oneFindings);
        self::assertCount(2, $manyFindings);
        self::assertSame([$this->targetOccurrence($dependency), $this->targetOccurrence($dependency)], array_map(
            static fn(\Qualimetrix\Analysis\Finding\Contract\Finding $finding): ?string => $finding->occurrenceKey?->value,
            $manyFindings,
        ));
        self::assertSame($manyFindings[0]->occurrenceKey?->value, $manyFindings[1]->occurrenceKey?->value);
        self::assertSame($dependency->location->toString(), $manyFindings[0]->location->toString());
        self::assertTrue($manyFindings[0]->location->precise);
        self::assertSame($target, $manyFindings[0]->dependencyTarget);
        self::assertSame(DependencyType::New_, $manyFindings[0]->dependencyType);
        self::assertStringContainsString('Layer "controller" must not depend on layer "repository"', $manyFindings[0]->message);

        $sameEdgeAtAnotherLocation = new LayerViolationFinding(
            edge: new LayerEdge(
                dependency: $this->dependency(
                    $source,
                    $target,
                    DependencyType::New_,
                    new Location(RelativePath::fromString('src/Controller.php'), 24),
                ),
                fromMatch: $fromMatch,
                toMatch: $toMatch,
            ),
            ownedTargets: [$first],
            ruleName: LayerViolationRule::NAME,
            severity: Severity::Warning,
            recommendation: 'Policy recommendation.',
        );
        $sameEdgeFinding = $sameEdgeAtAnotherLocation->toFindings('default')[0];

        self::assertSame($oneFindings[0]->occurrenceKey?->value, $sameEdgeFinding->occurrenceKey?->value);
        self::assertSame(24, $sameEdgeFinding->location->line);
    }

    #[Test]
    public function itControlsOwnedTargetOccurrencesByTheSourceDeclaration(): void
    {
        $rule = $this->buildRule(new LayerViolationOptions());
        $architecture = $this->buildArchitecture([
            'controller' => ['App\\Controller'],
            'repository' => ['App\\Repository'],
        ], ['controller' => []]);
        $repository = new InMemoryMetricRepository();
        $sourceSubject = $this->registerClass($repository, 'App\\Controller', 'Controller');
        $firstTargetSubject = $this->registerClass($repository, 'App\\Repository', 'Repository', 'src/RepositoryOne.php', 10);
        $this->registerClass($repository, 'App\\Repository', 'Repository', 'src/RepositoryTwo.php', 20);
        $dependency = $this->dependency(
            SymbolPath::forClass('App\\Controller', 'Controller'),
            SymbolPath::forClass('App\\Repository', 'Repository'),
            DependencyType::New_,
            new Location(RelativePath::fromString('src/Controller.php'), 11),
        );
        $findings = $this->filterByRule(
            $rule->analyze($this->buildContext($this->buildGraph([$dependency]), $architecture, $repository)),
            LayerViolationRule::NAME,
        );
        self::assertCount(2, $findings);

        $filter = new SuppressionFilter();
        $suppressions = ['src/source.php' => [new Suppression(
            rule: LayerViolationRule::NAME,
            reason: 'Source declaration is independently controlled.',
            line: 1,
            type: SuppressionType::Symbol,
            position: 0,
            binding: new DeclarationBinding($sourceSubject, ControlScope::Class_, DeclarationReach::whole(null, 'test')),
        )]];
        $result = $filter->apply($findings, $suppressions);
        self::assertSame([false, false], array_map(static fn($v): bool => \in_array($v, $result->retained, true), $findings));

        $suppressions = ['src/RepositoryOne.php' => [new Suppression(
            rule: LayerViolationRule::NAME,
            reason: 'Target declaration control is independent.',
            line: 1,
            type: SuppressionType::Symbol,
            position: 0,
            binding: new DeclarationBinding($firstTargetSubject, ControlScope::Class_, DeclarationReach::whole(null, 'test')),
        )]];
        $result = $filter->apply($findings, $suppressions);
        self::assertSame([true, true], array_map(static fn($v): bool => \in_array($v, $result->retained, true), $findings));

        $suppressions = ['src/Controller.php' => [new Suppression(
            rule: LayerViolationRule::NAME,
            reason: 'Physical use-site control applies to every projection.',
            line: 10,
            type: SuppressionType::NextLine,
            position: 0,
            silencedLine: 10 + 1,
        )]];
        $result = $filter->apply($findings, $suppressions);
        self::assertSame([false, false], array_map(static fn($v): bool => \in_array($v, $result->retained, true), $findings));
    }

    #[Test]
    public function itIgnoresAnEdgeWhoseSourceMatchesNoLayer(): void
    {
        $rule = $this->buildRule(new LayerViolationOptions());

        $arch = $this->buildArchitecture(
            layers: ['repository' => ['App\\Repository']],
            allow: ['repository' => []],
        );

        $repo = new InMemoryMetricRepository();
        $this->registerClass($repo, 'App\\Repository', 'UserRepository');

        $graph = $this->buildGraph([
            $this->buildDependency('Other\\Vendor', 'Helper', 'App\\Repository', 'UserRepository'),
        ]);

        $findings = $this->filterByRule($rule->analyze($this->buildContext($graph, $arch, $repo)), LayerViolationRule::NAME);

        self::assertSame([], $findings);
    }

    #[Test]
    public function itIgnoresAnEdgeWithinTheSameLayer(): void
    {
        $rule = $this->buildRule(new LayerViolationOptions());

        $arch = $this->buildArchitecture(
            layers: ['service' => ['App\\Service']],
            allow: [],
        );

        $repo = new InMemoryMetricRepository();
        $this->registerClass($repo, 'App\\Service', 'Foo');
        $this->registerClass($repo, 'App\\Service', 'Bar');

        $graph = $this->buildGraph([
            $this->buildDependency('App\\Service', 'Foo', 'App\\Service', 'Bar'),
        ]);

        $findings = $this->filterByRule($rule->analyze($this->buildContext($graph, $arch, $repo)), LayerViolationRule::NAME);

        self::assertSame([], $findings);
    }

    // -------------------------------------------------------------------------
    // architecture.unreachable-layer diagnostic
    // -------------------------------------------------------------------------

    #[Test]
    public function itReportsUnreachableLayerWhenItsPatternMatchesNoClass(): void
    {
        $rule = $this->buildRule(new LayerViolationOptions());

        // Only the controller layer is declared, but no controller class exists.
        $arch = $this->buildArchitecture(
            layers: ['controller' => ['App\\Controller\\**']],
            allow: [],
        );

        $repo = new InMemoryMetricRepository();
        $this->registerClass($repo, 'App\\Service', 'UserService');

        $findings = $rule->analyze($this->buildContext(null, $arch, $repo));

        $unreachable = $this->filterByRule($findings, LayerDeclarationValidator::UNREACHABLE_LAYER_DIAGNOSTIC_NAME);
        self::assertCount(1, $unreachable);
        self::assertSame(Severity::Error, $unreachable[0]->severity);
        self::assertStringContainsString('Layer "controller" was never matched', $unreachable[0]->message);
        self::assertStringContainsString('App\\Controller\\**', $unreachable[0]->message);
        self::assertStringContainsString('qmx snapshot:views:assignment', $unreachable[0]->message);
    }

    #[Test]
    public function itReportsUnreachableLayerForAFullyShadowedLayer(): void
    {
        $rule = $this->buildRule(new LayerViolationOptions());

        // The 'legacy' layer with pattern '**' captures everything; the
        // 'controller' layer declared afterwards is fully shadowed.
        $arch = $this->buildArchitecture(
            layers: [
                'legacy' => ['**'],
                'controller' => ['App\\Controller\\**'],
            ],
            allow: [],
        );

        $repo = new InMemoryMetricRepository();
        $this->registerClass($repo, 'App\\Controller', 'UserController');
        $this->registerClass($repo, 'App\\Service', 'UserService');

        $findings = $rule->analyze($this->buildContext(null, $arch, $repo));

        $unreachable = $this->filterByRule($findings, LayerDeclarationValidator::UNREACHABLE_LAYER_DIAGNOSTIC_NAME);
        self::assertCount(1, $unreachable);
        self::assertStringContainsString('Layer "controller"', $unreachable[0]->message);
    }

    #[Test]
    public function itDoesNotReportUnreachableForALayerMatchedOnlyAsADependencyTarget(): void
    {
        // Regression: a layer that matches only as the TARGET of a dependency
        // edge — never as a class in the analysed set, e.g. a vendor
        // namespace outside `paths:` such as `ClickHouseDB\**` — must still
        // count as "reached". Before the fix, hit counting only walked
        // `metrics->all(Class_)`, so a vendor-only layer always landed at
        // zero hits and fired `unreachable-layer` in the very same run that
        // `layer-violation` reported an edge INTO it — a self-contradictory
        // pair of diagnostics.
        $rule = $this->buildRule(new LayerViolationOptions());

        $arch = $this->buildArchitecture(
            layers: [
                'infrastructure' => ['App\\Infrastructure\\**'],
                'vendor-clickhouse' => ['ClickHouseDB\\**'],
                'typo-layer' => ['App\\DoesNotExist\\**'],
            ],
            allow: ['infrastructure' => []],
        );

        $repo = new InMemoryMetricRepository();
        $this->registerClass($repo, 'App\\Infrastructure\\Health', 'ClickHouseCheck');
        // ClickHouseDB\Client is intentionally NOT registered — it lives
        // outside the analysed path set and is only observable via the
        // dependency edge target, exactly like real vendor code.

        $graph = $this->buildGraph([
            $this->buildDependency(
                'App\\Infrastructure\\Health',
                'ClickHouseCheck',
                'ClickHouseDB',
                'Client',
                DependencyType::TypeHint,
            ),
        ]);

        $findings = $rule->analyze($this->buildContext($graph, $arch, $repo));

        $layerViolations = $this->filterByRule($findings, LayerViolationRule::NAME);
        self::assertCount(1, $layerViolations, 'layer-violation must still fire for the disallowed edge.');
        self::assertStringContainsString(
            'Layer "infrastructure" must not depend on layer "vendor-clickhouse"',
            $layerViolations[0]->message,
        );

        $unreachableLayerNames = array_map(
            static fn(\Qualimetrix\Analysis\Finding\Contract\Finding $v): string => self::extractLayerName($v->message),
            $this->filterByRule($findings, LayerDeclarationValidator::UNREACHABLE_LAYER_DIAGNOSTIC_NAME),
        );

        self::assertNotContains(
            'vendor-clickhouse',
            $unreachableLayerNames,
            'vendor-clickhouse matched as a dependency target and must not be reported unreachable.',
        );
        // Sanity: a layer that matches nothing at all — neither a class nor
        // a dependency edge end — must still be reported (typo detection
        // must keep working).
        self::assertContains('typo-layer', $unreachableLayerNames);
    }

    private static function extractLayerName(string $message): string
    {
        preg_match('/Layer "([^"]+)"/', $message, $matches);

        return $matches[1] ?? '';
    }

    #[Test]
    public function itDoesNotReportUnreachableForALayerWithNoOutgoingDependencies(): void
    {
        // The DTO layer's classes exist but have NO outgoing dependencies.
        // Because hit counting is over metrics->all(Class_) (not the graph),
        // the DTO layer must register a hit and not fire unreachable-layer.
        $rule = $this->buildRule(new LayerViolationOptions());

        $arch = $this->buildArchitecture(
            layers: ['dto' => ['App\\Dto\\**']],
            allow: [],
        );

        $repo = new InMemoryMetricRepository();
        $this->registerClass($repo, 'App\\Dto', 'UserDto');

        // No dependency graph (no outgoing deps from DTO).
        $findings = $rule->analyze($this->buildContext(null, $arch, $repo));

        $unreachable = $this->filterByRule($findings, LayerDeclarationValidator::UNREACHABLE_LAYER_DIAGNOSTIC_NAME);
        self::assertSame([], $unreachable, 'DTO-only layer with no outgoing deps must NOT trigger unreachable-layer (hit counting is over classes, not graph edges).');
    }

    // -------------------------------------------------------------------------
    // architecture.potential-shadow diagnostic
    // -------------------------------------------------------------------------

    #[Test]
    public function itReportsPotentialShadowOnAPrefixOverlap(): void
    {
        // Canonical example: 'any-foo' first matches anything ending in Foo;
        // 'service' second matches App\Service\*. App\Service\Foo matches both
        // and silently lands in any-foo.
        $rule = $this->buildRule(new LayerViolationOptions());

        $arch = $this->buildArchitecture(
            layers: [
                'any-foo' => ['App\\**\\Foo'],
                'service' => ['App\\Service\\**'],
            ],
            allow: [],
        );

        $repo = new InMemoryMetricRepository();
        $this->registerClass($repo, 'App\\Service', 'Foo');
        $this->registerClass($repo, 'App\\Service', 'Bar');

        $findings = $rule->analyze($this->buildContext(null, $arch, $repo));

        $shadow = $this->filterByRule($findings, LayerDeclarationValidator::POTENTIAL_SHADOW_DIAGNOSTIC_NAME);
        self::assertCount(1, $shadow);
        self::assertSame(Severity::Error, $shadow[0]->severity);
        self::assertStringContainsString('"any-foo"', $shadow[0]->message);
        self::assertStringContainsString('"service"', $shadow[0]->message);
        self::assertStringContainsString('App\\Service\\Foo', $shadow[0]->message);
    }

    #[Test]
    public function itReportsPotentialShadowOnASuffixTheft(): void
    {
        // Suffix-theft: '**\*Service' captures any class ending in Service
        // regardless of namespace. The narrower App\Domain\** layer declared
        // afterwards loses every *Service class.
        $rule = $this->buildRule(new LayerViolationOptions());

        $arch = $this->buildArchitecture(
            layers: [
                'svc-suffix' => ['**\\*Service'],
                'domain' => ['App\\Domain\\**'],
            ],
            allow: [],
        );

        $repo = new InMemoryMetricRepository();
        $this->registerClass($repo, 'App\\Domain', 'OrderService');
        $this->registerClass($repo, 'App\\Domain', 'OrderRepository');

        $findings = $rule->analyze($this->buildContext(null, $arch, $repo));

        $shadow = $this->filterByRule($findings, LayerDeclarationValidator::POTENTIAL_SHADOW_DIAGNOSTIC_NAME);
        self::assertCount(1, $shadow);
        self::assertStringContainsString('"svc-suffix"', $shadow[0]->message);
        self::assertStringContainsString('"domain"', $shadow[0]->message);
        self::assertStringContainsString('App\\Domain\\OrderService', $shadow[0]->message);
        // OrderRepository did not match svc-suffix → NOT in this diagnostic.
    }

    #[Test]
    public function itEmitsNoShadowDiagnosticWhenNoClassMatchesEitherLayer(): void
    {
        $rule = $this->buildRule(new LayerViolationOptions());

        $arch = $this->buildArchitecture(
            layers: [
                'a' => ['App\\**'],
                'b' => ['App\\Service\\**'],
            ],
            allow: [],
        );

        $findings = $rule->analyze($this->buildContext(null, $arch, new InMemoryMetricRepository()));

        $shadow = $this->filterByRule($findings, LayerDeclarationValidator::POTENTIAL_SHADOW_DIAGNOSTIC_NAME);
        self::assertSame([], $shadow);
    }

    #[Test]
    public function itEmitsNoShadowDiagnosticForDisjointLayerPatterns(): void
    {
        $rule = $this->buildRule(new LayerViolationOptions());

        $arch = $this->buildArchitecture(
            layers: [
                'controller' => ['App\\Controller\\**'],
                'service' => ['App\\Service\\**'],
            ],
            allow: [],
        );

        $repo = new InMemoryMetricRepository();
        $this->registerClass($repo, 'App\\Controller', 'UserController');
        $this->registerClass($repo, 'App\\Service', 'UserService');

        $findings = $rule->analyze($this->buildContext(null, $arch, $repo));

        $shadow = $this->filterByRule($findings, LayerDeclarationValidator::POTENTIAL_SHADOW_DIAGNOSTIC_NAME);
        self::assertSame([], $shadow);
    }

    #[Test]
    public function itTruncatesTheShadowSampleListAtFiveAndAppendsARemainderHint(): void
    {
        // Eight classes match both layers. The diagnostic shows the
        // alphabetically first five FQNs followed by "...and 3 more".
        $rule = $this->buildRule(new LayerViolationOptions());

        $arch = $this->buildArchitecture(
            layers: [
                'any' => ['App\\**'],
                'service' => ['App\\Service\\**'],
            ],
            allow: [],
        );

        $repo = new InMemoryMetricRepository();
        $names = ['Alpha', 'Bravo', 'Charlie', 'Delta', 'Echo', 'Foxtrot', 'Golf', 'Hotel'];
        foreach ($names as $name) {
            $this->registerClass($repo, 'App\\Service', $name);
        }

        $findings = $rule->analyze($this->buildContext(null, $arch, $repo));

        $shadow = $this->filterByRule($findings, LayerDeclarationValidator::POTENTIAL_SHADOW_DIAGNOSTIC_NAME);
        self::assertCount(1, $shadow);

        $message = $shadow[0]->message;
        self::assertStringContainsString('for 8 class(es)', $message);
        // Alphabetically first five present.
        foreach (['Alpha', 'Bravo', 'Charlie', 'Delta', 'Echo'] as $sampled) {
            self::assertStringContainsString('App\\Service\\' . $sampled, $message);
        }
        // Last three suppressed from the sample.
        foreach (['Foxtrot', 'Golf', 'Hotel'] as $omitted) {
            self::assertStringNotContainsString('App\\Service\\' . $omitted, $message);
        }
        self::assertStringContainsString('...and 3 more', $message);
    }

    #[Test]
    public function itOmitsTheRemainderHintWhenTheShadowSampleFitsEntirely(): void
    {
        $rule = $this->buildRule(new LayerViolationOptions());

        $arch = $this->buildArchitecture(
            layers: [
                'any' => ['App\\**'],
                'service' => ['App\\Service\\**'],
            ],
            allow: [],
        );

        $repo = new InMemoryMetricRepository();
        // Three classes — well below the sample limit of five.
        foreach (['Alpha', 'Bravo', 'Charlie'] as $name) {
            $this->registerClass($repo, 'App\\Service', $name);
        }

        $findings = $rule->analyze($this->buildContext(null, $arch, $repo));

        $shadow = $this->filterByRule($findings, LayerDeclarationValidator::POTENTIAL_SHADOW_DIAGNOSTIC_NAME);
        self::assertCount(1, $shadow);
        self::assertStringNotContainsString('...and', $shadow[0]->message);
    }

    #[Test]
    public function itEmitsShadowDiagnosticsInDeterministicOrderAcrossTwoRuns(): void
    {
        // Two runs against the same fixture must emit diagnostics in identical
        // order regardless of metrics->all() iteration order.
        $rule = $this->buildRule(new LayerViolationOptions());

        $arch = $this->buildArchitecture(
            layers: [
                'a' => ['App\\**'],
                'b' => ['App\\Service\\**'],
                'c' => ['App\\Service\\Special\\**'],
            ],
            allow: [],
        );

        // Multiple classes contributing to the same (assigned, shadowed) pair.
        $repo1 = new InMemoryMetricRepository();
        $this->registerClass($repo1, 'App\\Service', 'Zeta');
        $this->registerClass($repo1, 'App\\Service\\Special', 'Beta');
        $this->registerClass($repo1, 'App\\Service', 'Alpha');

        $repo2 = new InMemoryMetricRepository();
        // Reversed registration order.
        $this->registerClass($repo2, 'App\\Service', 'Alpha');
        $this->registerClass($repo2, 'App\\Service\\Special', 'Beta');
        $this->registerClass($repo2, 'App\\Service', 'Zeta');

        $run1 = $rule->analyze($this->buildContext(null, $arch, $repo1));
        $run2 = $rule->analyze($this->buildContext(null, $arch, $repo2));

        $shadow1 = $this->filterByRule($run1, LayerDeclarationValidator::POTENTIAL_SHADOW_DIAGNOSTIC_NAME);
        $shadow2 = $this->filterByRule($run2, LayerDeclarationValidator::POTENTIAL_SHADOW_DIAGNOSTIC_NAME);

        $msgs1 = array_map(static fn($v) => $v->message, $shadow1);
        $msgs2 = array_map(static fn($v) => $v->message, $shadow2);

        self::assertSame($msgs1, $msgs2, 'Shadow diagnostics must be lexicographically deterministic across runs.');
    }

    #[Test]
    public function itStaysSilentWhenTheWinningLayerIsNarrowerThanTheShadowedOne(): void
    {
        // "narrow before broad" — the idiom the documentation teaches. `app`
        // is not dead: it still owns everything outside App\Http.
        $rule = $this->buildRule(new LayerViolationOptions());

        $arch = $this->buildArchitecture(
            layers: [
                'http' => ['App\\Http\\**'],
                'app' => ['App\\**'],
            ],
            allow: [],
        );

        $repo = new InMemoryMetricRepository();
        $this->registerClass($repo, 'App\\Http', 'Kernel');
        $this->registerClass($repo, 'App\\Domain', 'Customer');

        $findings = $rule->analyze($this->buildContext(null, $arch, $repo));

        self::assertSame([], $this->filterByRule($findings, LayerDeclarationValidator::POTENTIAL_SHADOW_DIAGNOSTIC_NAME));
    }

    #[Test]
    public function itStaysSilentForTheDocumentedCatchAllIdiom(): void
    {
        // Verbatim shape of the "Ordering and the catch-all idiom" example in
        // manual/rules/architecture/layers.md: a final `**` layer overlaps every
        // preceding one by construction.
        $rule = $this->buildRule(new LayerViolationOptions());

        $arch = $this->buildArchitecture(
            layers: [
                'service' => ['App\\Service\\**'],
                'catchall' => ['**'],
            ],
            allow: [],
        );

        $repo = new InMemoryMetricRepository();
        $this->registerClass($repo, 'App\\Service', 'Billing');
        $this->registerClass($repo, 'App\\Other', 'Widget');

        $findings = $rule->analyze($this->buildContext(null, $arch, $repo));

        self::assertSame([], $this->filterByRule($findings, LayerDeclarationValidator::POTENTIAL_SHADOW_DIAGNOSTIC_NAME));
    }

    #[Test]
    public function itFiresWhenTheBroaderLayerIsDeclaredFirst(): void
    {
        // The actual defect: `http` can never win in its own area.
        $rule = $this->buildRule(new LayerViolationOptions());

        $arch = $this->buildArchitecture(
            layers: [
                'app' => ['App\\**'],
                'http' => ['App\\Http\\**'],
            ],
            allow: [],
        );

        $repo = new InMemoryMetricRepository();
        $this->registerClass($repo, 'App\\Http', 'Kernel');

        $shadow = $this->filterByRule(
            $rule->analyze($this->buildContext(null, $arch, $repo)),
            LayerDeclarationValidator::POTENTIAL_SHADOW_DIAGNOSTIC_NAME,
        );

        self::assertCount(1, $shadow);
        self::assertStringContainsString('"app"', $shadow[0]->message);
        self::assertStringContainsString('"http"', $shadow[0]->message);
    }

    #[Test]
    public function itFiresWhenTheWinningLayerIsBroaderThanADeeperSubtree(): void
    {
        // `admin` is deeper than `http` but declared after it — the same defect
        // as the broad-first case, without a catch-all in sight.
        $rule = $this->buildRule(new LayerViolationOptions());

        $arch = $this->buildArchitecture(
            layers: [
                'http' => ['App\\Http\\**'],
                'admin' => ['App\\Http\\Admin\\**'],
            ],
            allow: [],
        );

        $repo = new InMemoryMetricRepository();
        $this->registerClass($repo, 'App\\Http\\Admin', 'Dashboard');

        $shadow = $this->filterByRule(
            $rule->analyze($this->buildContext(null, $arch, $repo)),
            LayerDeclarationValidator::POTENTIAL_SHADOW_DIAGNOSTIC_NAME,
        );

        self::assertCount(1, $shadow);
        self::assertStringContainsString('"http"', $shadow[0]->message);
        self::assertStringContainsString('"admin"', $shadow[0]->message);
    }

    #[Test]
    public function itTreatsAnIncomparableNonPatternPairAsPrecedence(): void
    {
        $rule = $this->buildRule(new LayerViolationOptions());

        $arch = new ViewDefinition(
            new LayerRegistry([
                new LayerDefinition('svc', new MembershipSpec(suffix: ['UserService'])),
                new LayerDefinition('app', new MembershipSpec(['App\\**'])),
            ]),
            AllowListBuilder::policyFromExactMap([]),
            CoverageMode::Ignore,
        );

        $repo = new InMemoryMetricRepository();
        $this->registerClass($repo, 'App\\Domain', 'UserService');

        $findings = $rule->analyze($this->buildContext(null, $arch, $repo));
        $shadow = $this->filterByRule(
            $findings,
            LayerDeclarationValidator::POTENTIAL_SHADOW_DIAGNOSTIC_NAME,
        );

        self::assertSame([], $shadow);
        $unreachable = $this->filterByRule($findings, LayerDeclarationValidator::UNREACHABLE_LAYER_DIAGNOSTIC_NAME);
        self::assertCount(1, $unreachable);
        self::assertStringContainsString('taken by earlier layer "svc"', $unreachable[0]->message);
    }

    // -------------------------------------------------------------------------
    // architecture.empty-template diagnostic
    // -------------------------------------------------------------------------

    #[Test]
    public function itReportsAnEmptyTemplateAtTheFixedConfigurationErrorSeverity(): void
    {
        $rule = $this->buildRule(new LayerViolationOptions());

        $arch = $this->buildArchitectureWithEmptyTemplates(['domain-{module}']);

        $findings = $rule->analyze($this->buildContext(null, $arch));

        $emptyTemplate = $this->filterByRule($findings, LayerDeclarationValidator::EMPTY_TEMPLATE_DIAGNOSTIC_NAME);
        self::assertCount(1, $emptyTemplate);
        self::assertSame(Severity::Error, $emptyTemplate[0]->severity);
        self::assertStringContainsString('domain-{module}', $emptyTemplate[0]->message);
        self::assertStringNotContainsString('suppress_paths', $emptyTemplate[0]->message);
        self::assertStringNotContainsString('suppress_namespaces', $emptyTemplate[0]->message);
        self::assertStringNotContainsString('file discovery', $emptyTemplate[0]->message);
    }

    // -------------------------------------------------------------------------
    // Statelessness regression — CLAUDE.md mandates stateless rules.
    // -------------------------------------------------------------------------

    #[Test]
    public function itLeaksNoHitCountsOrShadowEvidenceBetweenConsecutiveAnalyzeCalls(): void
    {
        $rule = $this->buildRule(new LayerViolationOptions());

        $arch = $this->buildArchitecture(
            layers: [
                'a' => ['App\\**'],
                'b' => ['App\\Service\\**'],
            ],
            allow: [],
        );

        // Context 1: classes that trigger shadow.
        $repo1 = new InMemoryMetricRepository();
        $this->registerClass($repo1, 'App\\Service', 'Foo');

        $run1 = $rule->analyze($this->buildContext(null, $arch, $repo1));
        $shadow1 = $this->filterByRule($run1, LayerDeclarationValidator::POTENTIAL_SHADOW_DIAGNOSTIC_NAME);
        self::assertCount(1, $shadow1, 'First analyze() should produce one shadow diagnostic.');
        self::assertStringContainsString('1 class(es)', $shadow1[0]->message);

        // Context 2: empty repo — must NOT carry any state from run 1.
        $run2 = $rule->analyze($this->buildContext(null, $arch, new InMemoryMetricRepository()));
        $shadow2 = $this->filterByRule($run2, LayerDeclarationValidator::POTENTIAL_SHADOW_DIAGNOSTIC_NAME);
        self::assertSame([], $shadow2, 'Second analyze() with empty context must produce zero shadow diagnostics — hit counter/shadow evidence must not leak.');

        // unreachable-layer for the second run fires on BOTH layers (no classes
        // means no hits anywhere).
        $unreachable2 = $this->filterByRule($run2, LayerDeclarationValidator::UNREACHABLE_LAYER_DIAGNOSTIC_NAME);
        self::assertCount(2, $unreachable2, 'Both layers must be reported unreachable on the empty second run.');
    }

    /**
     * @param array<string, list<string>> $layers
     * @param array<string, list<string>> $allow
     */
    private function buildArchitecture(array $layers, array $allow): ViewDefinition
    {
        $definitions = [];
        foreach ($layers as $name => $patterns) {
            $definitions[] = new LayerDefinition($name, new MembershipSpec($patterns));
        }

        return new ViewDefinition(
            new LayerRegistry($definitions),
            AllowListBuilder::policyFromExactMap($allow),
            CoverageMode::Ignore,
        );
    }

    /**
     * Builds an {@see ViewDefinition} carrying one unrelated
     * static layer (so {@see ViewDefinition::isEmpty()} stays
     * false and `analyze()` does not short-circuit before reaching the
     * empty-template diagnostic builder) plus the given empty-template
     * names, mirroring what
     * {@see \Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion\LayerExpansionStage} would
     * populate for templates that expanded to zero concrete layers. Used to
     * unit-test {@code architecture.empty-template} without going through
     * the full expansion pipeline (that path is covered by
     * `LayerTemplateExpansionIntegrationTest`).
     *
     * @param list<string> $emptyTemplateNames
     */
    private function buildArchitectureWithEmptyTemplates(array $emptyTemplateNames): ViewDefinition
    {
        return new ViewDefinition(
            new LayerRegistry([new LayerDefinition('unrelated', new MembershipSpec(['App\\Unrelated\\**']))]),
            AllowListBuilder::policyFromExactMap([]),
            CoverageMode::Ignore,
            entries: array_map(static fn(string $name) => new TemplateLayerDefinition($name, new MembershipSpec(['Missing\{module}\**'])), $emptyTemplateNames),
        );
    }

    #[Test]
    public function itMarksAnExistingDependencyLocationAsPreciseWithoutMutatingIt(): void
    {
        $source = SymbolPath::forClass('App\\Controller', 'Controller');
        $target = SymbolPath::forClass('App\\Repository', 'Repository');
        $location = new Location(RelativePath::fromString('src/Controller.php'), 12);
        $finding = new LayerViolationFinding(
            edge: new LayerEdge(
                dependency: $this->dependency($source, $target, DependencyType::New_, $location),
                fromMatch: (new LayerRegistry([new LayerDefinition('controller', new MembershipSpec(['App\\Controller']))]))->resolveAll($source)[0],
                toMatch: (new LayerRegistry([new LayerDefinition('repository', new MembershipSpec(['App\\Repository']))]))->resolveAll($target)[0],
            ),
            ownedTargets: [],
            ruleName: LayerViolationRule::NAME,
            severity: Severity::Warning,
            recommendation: 'Move the dependency behind an allowed boundary.',
        );

        $site = $finding->toFindings('default')[0]->location;
        self::assertFalse($location->precise);
        self::assertTrue($site->precise);
        self::assertSame($location->toString(), $site->toString());
    }

    /**
     * Pins `occurrence` to the channel's frozen spelling by constructing two
     * {@see LayerViolationFinding} instances directly — production code of
     * the finding's own class — from the same dependency and evidence but
     * different `ruleName` constructor arguments. `code` must follow
     * `ruleName`; `occurrence` must not, because it reads the finding's own
     * frozen constant rather than the constructor argument. A future
     * regression that swaps the occurrence call site's argument back to
     * `$this->ruleName` reddens the second assertion.
     */
    #[Test]
    public function itKeysOccurrenceToTheFrozenChannelSpellingNotToRuleName(): void
    {
        $source = SymbolPath::forClass('App\\Controller', 'Controller');
        $target = SymbolPath::forClass('App\\Repository', 'Repository');
        $dependency = $this->dependency($source, $target, DependencyType::New_, new Location(RelativePath::fromString('src/Controller.php'), 12));
        $fromMatch = (new LayerRegistry([new LayerDefinition('controller', new MembershipSpec(['App\\Controller']))]))->resolveAll($source)[0];
        $toMatch = (new LayerRegistry([new LayerDefinition('repository', new MembershipSpec(['App\\Repository']))]))->resolveAll($target)[0];

        $buildFinding = static fn(string $ruleName): LayerViolationFinding => new LayerViolationFinding(
            edge: new LayerEdge(
                dependency: $dependency,
                fromMatch: $fromMatch,
                toMatch: $toMatch,
            ),
            ownedTargets: [],
            ruleName: $ruleName,
            severity: Severity::Warning,
            recommendation: 'Move the dependency behind an allowed boundary.',
        );

        $withRealName = $buildFinding(LayerViolationRule::NAME)->toFindings('default')[0];
        $withDifferentName = $buildFinding('not-the-real-channel-code')->toFindings('default')[0];

        self::assertNotSame($withRealName->code, $withDifferentName->code);
        self::assertSame($withRealName->occurrenceKey?->value, $withDifferentName->occurrenceKey?->value);
        self::assertSame(
            OccurrenceKey::semantic('architecture.layer-violation', [
                'view' => 'default',
                'source' => $dependency->source->toCanonical(),
                'target' => $dependency->targetLogical()->toCanonical(),
                'type' => $dependency->type->value,
            ])->value,
            $withRealName->occurrenceKey?->value,
        );
    }

    #[Test]
    public function itProjectsAStructuredDependencyLocationIntoAFindingLocation(): void
    {
        $source = SymbolPath::forClass('App\\Controller', 'Controller');
        $target = SymbolPath::forClass('App\\Repository', 'Repository');
        $location = new class implements DependencyLocationInterface {
            public function file(): RelativePath
            {
                return RelativePath::fromString('src/Controller.php');
            }

            public function line(): int
            {
                return 12;
            }

            public function toString(): string
            {
                return 'this string is deliberately not parsed';
            }
        };
        $finding = new LayerViolationFinding(
            edge: new LayerEdge(
                dependency: Dependency::ofKind(
                    DeclarationPath::of($source, RelativePath::fromString('src/Controller.php'), DeclarationOrdinal::fromRank(0)),
                    new LogicalClassPath($target),
                    DependencyType::New_,
                    $location,
                ),
                fromMatch: (new LayerRegistry([new LayerDefinition('controller', new MembershipSpec(['App\\Controller']))]))->resolveAll($source)[0],
                toMatch: (new LayerRegistry([new LayerDefinition('repository', new MembershipSpec(['App\\Repository']))]))->resolveAll($target)[0],
            ),
            ownedTargets: [],
            ruleName: LayerViolationRule::NAME,
            severity: Severity::Warning,
            recommendation: 'Move the dependency behind an allowed boundary.',
        );

        $findingLocation = $finding->toFindings('default')[0]->location;

        self::assertNotSame($location, $findingLocation);
        self::assertSame('src/Controller.php', $findingLocation->file?->value());
        self::assertSame(12, $findingLocation->line);
        self::assertTrue($findingLocation->precise);
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function itRejectsADependencyLocationWithoutAnExactFileAndLine(bool $native): void
    {
        $source = SymbolPath::forClass('App\\Controller', 'Controller');
        $target = SymbolPath::forClass('App\\Repository', 'Repository');
        $location = $native ? new Location(RelativePath::fromString('src/Controller.php')) : new class implements DependencyLocationInterface {
            public function file(): ?RelativePath
            {
                return null;
            }

            public function line(): ?int
            {
                return null;
            }

            public function toString(): string
            {
                return '';
            }
        };
        $finding = new LayerViolationFinding(
            edge: new LayerEdge(
                dependency: Dependency::ofKind(
                    DeclarationPath::of($source, RelativePath::fromString('src/Controller.php'), DeclarationOrdinal::fromRank(0)),
                    new LogicalClassPath($target),
                    DependencyType::New_,
                    $location,
                ),
                fromMatch: (new LayerRegistry([new LayerDefinition('controller', new MembershipSpec(['App\\Controller']))]))->resolveAll($source)[0],
                toMatch: (new LayerRegistry([new LayerDefinition('repository', new MembershipSpec(['App\\Repository']))]))->resolveAll($target)[0],
            ),
            ownedTargets: [],
            ruleName: LayerViolationRule::NAME,
            severity: Severity::Warning,
            recommendation: 'Move the dependency behind an allowed boundary.',
        );

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Layer violation findings require an exact dependency location.');
        $finding->toFindings('default');
    }

    #[Test]
    public function itCountsOneDoubtSummaryAndOnePrecedencePairForTwoShadowedClasses(): void
    {
        $architecture = new ViewDefinition(
            new LayerRegistry([
                new LayerDefinition('domain', new MembershipSpec(['App\Domain\**'])),
                new LayerDefinition('services', new MembershipSpec(suffix: ['Service'])),
            ]),
            AllowListBuilder::policyFromExactMap([]),
            CoverageMode::Ignore,
        );
        $repo = new InMemoryMetricRepository();
        $this->registerClass($repo, 'App\Domain', 'OrderService');
        $this->registerClass($repo, 'App\Domain', 'UserService');
        $session = new PopulationSession(static fn(): bool => true);
        $context = $this->buildContext($this->buildGraph([]), $architecture, $repo)->withPopulationTrace($session);
        $this->buildRule(new LayerViolationOptions())->analyze($context);

        $counts = [];
        foreach ($session->freeze()->judgedCounts() as $row) {
            $counts[$row['channel']->code] = [$row['unit'], $row['count']];
        }
        self::assertSame(['project', 1], $counts['architecture.doubted-assignment']);
        self::assertSame(['precedence-pair', 1], $counts['architecture.layer-overlap']);
    }

    #[Test]
    public function itAccountsAllowedEdgesAndBothUnassignedEndpointsFromTheSharedWalkOnlyOnce(): void
    {
        $options = new LayerViolationOptions();
        $collector = new LayerEvidenceCollector(static fn() => $options, static fn() => new UnassignedClassOptions(), static fn() => new LayerDeclarationOptions(), $this->processor, static fn() => new InternalAccessOptions(enabled: false), static fn() => new \Qualimetrix\Analysis\Policy\Architecture\GroupCycle\GroupCycleOptions(enabled: false), static fn() => new \Qualimetrix\Analysis\Policy\Architecture\ContractLeak\ContractLeakOptions(enabled: false));
        $rule = new LayerViolationRule($options, $collector);
        $architecture = $this->buildArchitecture(['controller' => ['App\Controller'], 'repository' => ['App\Repository']], ['controller' => []]);
        $graph = $this->buildGraph([
            $this->buildDependency('App\Controller', 'One', 'App\Controller', 'Two'),
            $this->buildDependency('App\Controller', 'One', 'App\Repository', 'Two'),
            $this->buildDependency('App\Unknown', 'One', 'App\Repository', 'Two'),
            $this->buildDependency('App\Controller', 'One', 'App\Unknown', 'Two'),
        ]);
        $session = new PopulationSession((new ChannelPublication(new RuleEnablement([
            new EnablementDecision(
                new SelectionCellAddress(LayerViolationRule::NAME, new FindingChannel(LayerViolationRule::NAME), SymbolLevel::Class_, ChannelSelectionRole::Selectable),
                new AuthoredCellDecision(CellSwitch::On, CellAdmission::Direct),
            ),
        ], null)))->publishes(...));
        $context = $this->buildContext($graph, $architecture)->withPopulationTrace($session);

        $collector->collect($context);
        self::assertCount(1, $rule->analyze($context));
        $population = $session->freeze();
        self::assertSame(2, $population->judgedCount());
        self::assertSame(2, $population->unjudgedCount());
        self::assertSame(['source-assigned', 'target-assigned'], array_column($population->abstentions(), 'gate'));
        self::assertSame(['dependency-edge'], array_unique(array_column($population->abstentions(), 'unit')));
    }

    #[Test]
    public function itJudgesAuthoredExcludeClausesOnceWithScopeBeforePendingLifecycle(): void
    {
        $channel = 'architecture.unmatched-exclude';
        foreach ([[], [ProjectScopeDoor::Paths]] as $doors) {
            $processor = new ArchitecturePolicy();
            $repository = new InMemoryMetricRepository();
            $this->registerClass($repository, 'App', 'Subject');
            $graph = $this->buildGraph([]);
            $layers = [
                new LayerDefinition('active', new MembershipSpec(['App'], exclude: new ExcludeSpec(patterns: ['Gone']))),
                new LayerDefinition('pending', new MembershipSpec(['Future'], exclude: new ExcludeSpec(patterns: ['Gone'])), LayerLifecycle::Pending),
                new LayerDefinition('without-exclude', new MembershipSpec(['Other'])),
            ];
            $empty = new TemplateLayerDefinition('empty-{module}', new MembershipSpec(['Missing\{module}\**'], exclude: new ExcludeSpec(suffix: ['Generated'])));
            $architecture = new ViewDefinition(new LayerRegistry($layers), AllowListBuilder::policyFromExactMap([]), CoverageMode::Ignore, entries: [...$layers, $empty]);
            ProcessorBuilder::prepared($architecture, $graph, $repository, $processor);
            $session = new PopulationSession((new ChannelPublication(new RuleEnablement([
                new EnablementDecision(
                    new SelectionCellAddress(LayerDeclarationRule::NAME, new FindingChannel($channel), SymbolLevel::Project, ChannelSelectionRole::Selectable),
                    new AuthoredCellDecision(CellSwitch::On, CellAdmission::Direct),
                ),
            ], null)))->publishes(...));
            $context = (new AnalysisContext($repository, $graph, projectScope: new ProjectScopeJudgement($doors)))->withPopulationTrace($session);
            $options = new LayerDeclarationOptions();
            $collector = new LayerEvidenceCollector(static fn() => new LayerViolationOptions(enabled: false), static fn() => new UnassignedClassOptions(), static fn() => $options, $processor, static fn() => new InternalAccessOptions(enabled: false), static fn() => new \Qualimetrix\Analysis\Policy\Architecture\GroupCycle\GroupCycleOptions(enabled: false), static fn() => new \Qualimetrix\Analysis\Policy\Architecture\ContractLeak\ContractLeakOptions(enabled: false));
            $findings = (new LayerDeclarationRule($options, $collector))->analyze($context);
            $inert = array_values(array_filter($findings, static fn($finding): bool => $finding->code === $channel));
            self::assertCount($doors === [] ? 1 : 0, $inert);
            if ($doors === []) {
                self::assertStringContainsString('layer "active"', $inert[0]->message);
            }
            $population = $session->freeze();
            self::assertSame($doors === [] ? 2 : 0, $population->judgedCount());
            self::assertSame($doors === [] ? 1 : 3, $population->unjudgedCount());
            $absence = $population->abstentions()[0];
            self::assertSame($doors === [] ? 'active-clause' : 'namespace-scope', $absence->gate);
            self::assertSame(
                $doors === [] ? ['default:pending'] : ['default:active', 'default:empty-{module}', 'default:pending'],
                $absence->examples,
            );
        }
    }

    #[Test]
    public function itCountsNativeDependencyEventsWithoutTreatingTheirSharedExampleAsOneJudgement(): void
    {
        $dependency = $this->buildDependency('App\Unknown', 'Source', 'App\Repository', 'Target');
        $builder = new DependencyGraphBuilder(new UnplacedExternalClassSpelling());
        foreach ([[], [$dependency, $dependency]] as $dependencies) {
            $options = new LayerViolationOptions();
            $collector = new LayerEvidenceCollector(static fn() => $options, static fn() => new UnassignedClassOptions(), static fn() => new LayerDeclarationOptions(), $this->processor, static fn() => new InternalAccessOptions(enabled: false), static fn() => new \Qualimetrix\Analysis\Policy\Architecture\GroupCycle\GroupCycleOptions(enabled: false), static fn() => new \Qualimetrix\Analysis\Policy\Architecture\ContractLeak\ContractLeakOptions(enabled: false));
            $rule = new LayerViolationRule($options, $collector);
            $architecture = $this->buildArchitecture(['repository' => ['App\Repository']], []);
            $graph = $builder->build($dependencies, [])->graph;
            self::assertCount(\count($dependencies), $graph->getAllDependencies());
            $session = new PopulationSession((new ChannelPublication(new RuleEnablement([
                new EnablementDecision(
                    new SelectionCellAddress(LayerViolationRule::NAME, new FindingChannel(LayerViolationRule::NAME), SymbolLevel::Class_, ChannelSelectionRole::Selectable),
                    new AuthoredCellDecision(CellSwitch::On, CellAdmission::Direct),
                ),
            ], null)))->publishes(...));
            $context = $this->buildContext($graph, $architecture)->withPopulationTrace($session);
            self::assertSame([], $rule->analyze($context));
            self::assertSame(0, $session->freeze()->judgedCount());
            self::assertSame(\count($dependencies), $session->freeze()->unjudgedCount());
            if ($dependencies !== []) {
                $absence = $session->freeze()->abstentions()[0];
                self::assertSame(2, $absence->count);
                self::assertCount(1, $absence->examples);
                self::assertSame('dependency-edge', $absence->unit);
            }
        }
    }

    /** @param list<Dependency> $dependencies */
    private function buildGraph(array $dependencies): DependencyGraphInterface
    {
        $stub = self::createStub(DependencyGraphInterface::class);
        $stub->method('getAllDependencies')->willReturn($dependencies);

        return $stub;
    }

    private function buildDependency(
        string $sourceNamespace,
        string $sourceClass,
        string $targetNamespace,
        string $targetClass,
        DependencyType $type = DependencyType::New_,
    ): Dependency {
        return Dependency::ofKind(
            source: DeclarationPath::of(SymbolPath::forClass($sourceNamespace, $sourceClass), RelativePath::fromString('src/dummy.php'), DeclarationOrdinal::fromRank(0)),
            target: new LogicalClassPath(SymbolPath::forClass($targetNamespace, $targetClass)),
            type: $type,
            location: new Location(RelativePath::fromString('src/dummy.php'), 1),
        );
    }

    private function dependency(SymbolPath $source, SymbolPath $target, DependencyType $type, Location $location): Dependency
    {
        return Dependency::ofKind(
            DeclarationPath::of($source, $location->file ?? RelativePath::fromString('src/dummy.php'), DeclarationOrdinal::fromRank(0)),
            new LogicalClassPath($target),
            $type,
            $location,
        );
    }

    /**
     * Builds the rule under test wired against the test's scratch processor.
     * Tests call {@see buildContext()} next to prime the processor with the
     * architecture under test.
     */
    private function buildRule(LayerViolationOptions $options): LayerVerdicts
    {
        return new LayerVerdicts($options, $this->processor);
    }

    /**
     * Primes the per-test processor with the supplied architecture (if any)
     * and returns the {@see AnalysisContext} the rule consumes. Mirrors the
     * production flow: AnalysisPipeline prepares the processor before
     * calling LayerViolationRule::analyze().
     */
    private function buildContext(
        ?DependencyGraphInterface $graph,
        ?ViewDefinition $architecture,
        ?InMemoryMetricRepository $metrics = null,
    ): AnalysisContext {
        $repository = $metrics ?? new InMemoryMetricRepository();

        // Re-prime the same processor instance the rule was constructed with
        // so the prepared configuration is visible through that injection.
        ProcessorBuilder::prepared($architecture, $graph, $repository, $this->processor);

        return new AnalysisContext(
            metrics: $repository,
            dependencyGraph: $graph,
        );
    }

    /**
     * Registers a class symbol in the metric repository so that
     * `metrics->all(SymbolLevel::Class_)` yields it.
     */
    private function registerClass(
        InMemoryMetricRepository $repo,
        string $namespace,
        string $class,
        ?string $file = null,
        int $startFilePos = 0,
    ): MetricSubject {
        $logical = SymbolPath::forClass($namespace, $class);
        $subject = MetricSubject::declaration(DeclarationPath::of($logical, RelativePath::fromString($file ?? \sprintf('src/%s.php', str_replace('\\', '/', $class))), DeclarationOrdinal::fromRank(0)));
        $repo->addSubject(
            $subject,
            new MetricBag(),
            $subject->declarationPath()?->file,
            1,
        );

        return $subject;
    }

    /**
     * @param list<\Qualimetrix\Analysis\Finding\Contract\Finding> $findings
     *
     * @return list<\Qualimetrix\Analysis\Finding\Contract\Finding>
     */
    private function filterByRule(array $findings, string $ruleName): array
    {
        return array_values(array_filter(
            $findings,
            static fn(\Qualimetrix\Analysis\Finding\Contract\Finding $v): bool => $v->ruleName === $ruleName,
        ));
    }
}
