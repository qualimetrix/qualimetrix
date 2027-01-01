<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Architecture\Unit;

use Generator;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphInterface;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ProjectScopeJudgement;
use Qualimetrix\Analysis\Finding\Contract\Rule\RuleExecutionIdentity;
use Qualimetrix\Analysis\Policy\Architecture\ArchitecturePolicy;
use Qualimetrix\Analysis\Policy\Architecture\Configuration\ArchitectureConfigurationFactory;
use Qualimetrix\Analysis\Policy\Architecture\Configuration\ArchitectureFactoryResult;
use Qualimetrix\Analysis\Policy\Architecture\Contract\LayerPolicyPreparationInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\RequiredRootEvidence;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\ClassContextFactory;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerDefinition;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerPolicy;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerRegistry;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MembershipSpec;
use Qualimetrix\Analysis\Policy\Architecture\Layer\TemplateLayerDefinition;
use Qualimetrix\Analysis\Policy\Architecture\View\CoverageMode;
use Qualimetrix\Analysis\Policy\Architecture\View\NamedView;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewDefinition;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewSet;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Tests\Analysis\Evidence\CircularDependency\Support\AdjacencyGraphBuilder;
use Qualimetrix\Tests\Analysis\Policy\Architecture\Support\ArchitectureDocument;
use ReflectionClass;

/** Pins the replace, prepare and reset lifecycle of ArchitecturePolicy. */
#[CoversClass(ArchitecturePolicy::class)]
final class ArchitectureProcessorTest extends TestCase
{
    private ArchitecturePolicy $processor;

    protected function setUp(): void
    {
        $this->processor = new ArchitecturePolicy();
    }

    #[Test]
    public function itThrowsWhenPrepareIsCalledBeforeReplace(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageMatches('/prepare.*replace/');

        $this->processor->prepare(self::emptyGraph(), []);
    }

    #[Test]
    public function itAcceptsOnlyOneRootSurveyForTheCurrentGraphAndBinding(): void
    {
        $this->replace(self::configurationWithOneStaticLayer());
        $graph = self::emptyGraph();
        $first = $this->processor->prepare($graph, []);
        $evidence = new RequiredRootEvidence(['.' => true], [], []);
        $this->processor->finishRequiredRoots($first, $evidence);
        self::assertSame($evidence, $this->processor->requiredRootEvidence($graph));
        self::assertNull($this->processor->requiredRootEvidence(self::emptyGraph()));
        try {
            $this->processor->finishRequiredRoots($first, $evidence);
            self::fail('A completed binding cannot accept replacement evidence.');
        } catch (LogicException) {
            self::assertSame($evidence, $this->processor->requiredRootEvidence($graph));
        }
        $this->processor->prepare($graph, []);
        self::assertNull($this->processor->requiredRootEvidence($graph));
        $this->expectException(LogicException::class);
        $this->processor->finishRequiredRoots($first, $evidence);
    }

    #[Test]
    public function itKeepsDeclaredDemandsUntilReplacementAndDiscardsRootEvidenceOnReset(): void
    {
        $policy = $this->processor;
        self::assertFalse($policy->hasEncapsulation());
        self::assertSame([], $policy->requiredRootPaths());
        $layer = ['name' => 'app', 'patterns' => ['App']];
        $policy->replace((new ArchitectureConfigurationFactory())->fromResolved(ArchitectureDocument::file([
            'views' => [
                'first' => ['layers' => [$layer], 'required_roots' => ['src' => ['app']]],
                'second' => [
                    'layers' => [$layer + ['exposes' => ['App\Api'], 'encapsulation' => 'strict']],
                    'required_roots' => ['src/' => ['app'], 'lib' => ['app']],
                ],
            ],
        ])));
        $graph = self::emptyGraph();
        $binding = $policy->prepare($graph, []);
        $evidence = new RequiredRootEvidence([], [], []);
        $policy->finishRequiredRoots($binding, $evidence);
        $reset = $policy->reset();
        self::assertTrue($policy->hasDeclaredLayers());
        self::assertTrue($policy->hasEncapsulation());
        self::assertSame(['src', 'lib'], $policy->requiredRootPaths());
        self::assertNull($policy->requiredRootEvidence($graph));
        self::assertFalse($policy->isCurrentBinding($binding));
        self::assertTrue($policy->isCurrentBinding($reset));
        $this->replace(self::emptyConfiguration());
        self::assertFalse($policy->hasDeclaredLayers());
        self::assertFalse($policy->hasEncapsulation());
        self::assertSame([], $policy->requiredRootPaths());
        self::assertFalse($policy->isCurrentBinding($reset));
    }

    #[Test]
    public function itIsIdempotentWhenResetIsCalledRepeatedly(): void
    {
        $this->processor->reset();
        $this->processor->reset();

        self::assertNull($this->processor->getPreparedConfiguration());
    }

    #[Test]
    public function itReturnsMatchesAfterResetReplaceAndPrepare(): void
    {
        $this->processor->reset();
        self::assertFalse($this->processor->hasDeclaredLayers());
        $this->replace(self::configurationWithOneStaticLayer());
        self::assertTrue($this->processor->hasDeclaredLayers());

        $subject = SymbolPath::forClass('App\\Controller', 'UserController');
        $this->processor->prepare(self::emptyGraph(), [$subject]);
        $prepared = $this->processor->getPreparedConfiguration();
        self::assertNotNull($prepared);
        self::assertSame(['controller'], array_column($prepared->get('default')->registry()->resolveAll($subject), 'layerName'));
    }

    #[Test]
    public function itRebuildsPreparedStateWhenPrepareFollowsReset(): void
    {
        $this->replace(self::configurationWithOneStaticLayer());
        $subject = SymbolPath::forClass('App\\Controller', 'X');
        $this->processor->prepare(self::emptyGraph(), [$subject]);

        $this->processor->reset();
        self::assertNull($this->processor->getPreparedConfiguration());

        self::assertTrue($this->processor->hasDeclaredLayers());
        $this->processor->prepare(self::emptyGraph(), [$subject]);
        self::assertSame('controller', $this->processor->getPreparedConfiguration()?->get('default')->registry()->resolveLayer($subject));
    }

    #[Test]
    public function itClearsThePreparedStateOnReplace(): void
    {
        $this->replace(self::configurationWithOneStaticLayer());
        $this->processor->prepare(self::emptyGraph(), []);
        self::assertNotNull($this->processor->getPreparedConfiguration());

        $this->replace(self::emptyConfiguration());

        self::assertNull($this->processor->getPreparedConfiguration());
    }

    #[Test]
    public function itUsesTheLastPolicyWhenReplaceIsCalledTwice(): void
    {
        $this->replace(self::configurationWithOneStaticLayer());
        $this->replace(self::emptyConfiguration());
        $subject = SymbolPath::forClass('App\\Controller', 'UserController');

        $this->processor->prepare(self::emptyGraph(), [$subject]);
        self::assertSame([], $this->processor->getPreparedConfiguration()?->all());
    }

    #[Test]
    public function itReturnsNoPreparedConfigurationBeforeReplace(): void
    {
        self::assertNull($this->processor->getPreparedConfiguration());
    }

    #[Test]
    public function itReturnsNoPreparedConfigurationAfterReplaceBeforePrepare(): void
    {
        $this->replace(self::emptyConfiguration());

        self::assertNull($this->processor->getPreparedConfiguration());
    }

    #[Test]
    public function itReturnsThePreparedConfigurationAfterPrepare(): void
    {
        $config = self::configurationWithOneStaticLayer();
        $this->replace($config);
        $this->processor->prepare(self::emptyGraph(), []);

        $prepared = $this->processor->getPreparedConfiguration()?->get('default');
        self::assertNotNull($prepared);
        self::assertSame($config->entries(), $prepared->entries());
        self::assertNotSame($config->registry(), $prepared->registry());
    }

    #[Test]
    public function itSharesClassFactsButNeverAssignmentsAndDiscardsFailedPreparation(): void
    {
        $subject = SymbolPath::forClass('App', 'Order');
        $views = [];
        foreach (['contexts' => 'App', 'roles' => 'Other'] as $name => $pattern) {
            $views[] = new ViewDefinition(
                new LayerRegistry([new LayerDefinition('same', new MembershipSpec([$pattern]))]),
                new LayerPolicy([]),
                CoverageMode::Ignore,
                named: new NamedView($name),
            );
        }
        $this->processor->replace(new ArchitectureFactoryResult(new ViewSet($views)));
        $this->processor->prepare(self::emptyGraph(), (static function () use ($subject): Generator {
            yield $subject;
        })());
        $prepared = $this->processor->getPreparedConfiguration();
        self::assertNotNull($prepared);
        $contexts = $prepared->get('contexts')->registry();
        $roles = $prepared->get('roles')->registry();
        self::assertSame($contexts->contextFactory, $roles->contextFactory);
        self::assertSame('same', $contexts->resolveLayer($subject));
        self::assertNull($roles->resolveLayer($subject));
        try {
            $this->processor->prepare(self::emptyGraph(), (static function (): Generator {
                yield throw new LogicException('input interrupted');
            })());
            self::fail('An interrupted input must not publish prepared views.');
        } catch (LogicException $error) {
            self::assertSame('input interrupted', $error->getMessage());
        }
        self::assertNull($this->processor->getPreparedConfiguration());
        $this->processor->prepare(self::emptyGraph(), []);
        self::assertNotSame($contexts->contextFactory, $this->processor->getPreparedConfiguration()?->get('contexts')->registry()->contextFactory);
    }

    #[Test]
    public function itAcceptsAnAbsentWalkOnlyForTheCurrentZeroViewBinding(): void
    {
        $scope = new ProjectScopeJudgement();
        $identity = new RuleExecutionIdentity();
        self::assertFalse($this->processor->isConfigured());
        $this->replace(self::configurationWithOneStaticLayer());
        $first = $this->processor->prepare(self::emptyGraph(), []);
        self::assertTrue($this->processor->startAssignmentSchedule($first, $scope, 1));
        self::assertNull($this->processor->finishAssignmentSchedule($first, $scope, $identity));
        $this->processor->replace(new ArchitectureFactoryResult(new ViewSet([])));
        self::assertTrue($this->processor->isConfigured());
        self::assertFalse($this->processor->hasDeclaredLayers());
        $next = $this->processor->prepare(self::emptyGraph(), []);
        self::assertTrue($this->processor->startAssignmentSchedule($next, $scope, 1));
        self::assertFalse($this->processor->startAssignmentSchedule($first, $scope, 1));
        self::assertNull($this->processor->finishAssignmentSchedule($first, $scope, $identity));
        self::assertSame(['queried' => false, 'paths' => null], $this->processor->finishAssignmentSchedule($next, $scope, $identity));
        $other = $this->processor->prepare(self::emptyGraph(), []);
        self::assertTrue($this->processor->startAssignmentSchedule($other, $scope, 1));
        self::assertNull($this->processor->finishAssignmentSchedule($other, new ProjectScopeJudgement(), $identity));
    }

    #[Test]
    public function itJudgesTypesFromLaterViewsAndClearsThemForAnEmptyPolicy(): void
    {
        $document = ArchitectureDocument::file(['views' => [
            'first' => ['layers' => [['name' => 'app', 'patterns' => ['App']]]],
            'second' => ['layers' => [['name' => 'app', 'implements' => ['App\Missing']]]],
        ]]);
        $this->processor->replace((new ArchitectureConfigurationFactory())->fromResolved($document));
        $this->processor->prepare(self::emptyGraph(), []);
        $scope = new ProjectScopeJudgement();
        self::assertSame(
            'Architecture unmatched type names were not judged: the project Composer install was not read.',
            $this->processor->notJudgedWarning($scope),
        );

        $this->replace(self::emptyConfiguration());
        $this->processor->prepare(self::emptyGraph(), []);
        self::assertNull($this->processor->notJudgedWarning($scope));
    }

    #[Test]
    public function itAddressesExpansionFailuresAtTheAuthoredDefaultLayers(): void
    {
        $section = ['layers' => [
            ['name' => 'order-domain', 'patterns' => ['Legacy']],
            ['name' => '{module}-domain', 'patterns' => ['App\{module}\Domain\**']],
        ]];
        foreach (['architecture.layers' => $section, 'architecture.views.default.layers' => ['views' => ['default' => $section]]] as $path => $input) {
            $this->processor->replace((new ArchitectureConfigurationFactory())->fromResolved(ArchitectureDocument::file($input)));
            foreach (['order' => 'collides', '1Numeric' => 'invalid concrete layer name'] as $module => $reason) {
                try {
                    $this->processor->prepare(self::emptyGraph(), [SymbolPath::forClass("App\\$module\\Domain", 'Item')]);
                    self::fail('Expected expansion to fail.');
                } catch (ConfigurationRefusal $error) {
                    self::assertStringContainsString($reason, $error->summary());
                    self::assertSame(explode('.', $path), $error->position()?->segments);
                    self::assertNull($this->processor->getPreparedConfiguration());
                }
            }
        }
    }

    #[Test]
    public function itRunsTemplateExpansionAndReturnsAnExpandedConfigurationInstance(): void
    {
        $template = new TemplateLayerDefinition(
            'domain-{module}',
            new MembershipSpec(patterns: ['App\\Module\\{module}\\Domain\\**']),
        );
        $config = new ViewDefinition(
            registry: new LayerRegistry([], new ClassContextFactory()),
            policy: new LayerPolicy([]),
            coverage: CoverageMode::Ignore,
            entries: [$template],
        );
        $classes = [SymbolPath::forClass('App\\Module\\Order\\Domain', 'Customer')];

        $this->replace($config);
        $this->processor->prepare(self::emptyGraph(), $classes);

        $prepared = $this->processor->getPreparedConfiguration()?->get('default');
        self::assertNotNull($prepared);
        self::assertSame(['domain-Order'], $prepared->registry()->layerNames());
        self::assertNotSame($config, $prepared);
    }

    #[Test]
    public function itPreservesConfiguredPolicyAcrossPreparationReset(): void
    {
        $this->replace(self::configurationWithOneStaticLayer());
        $this->processor->prepare(self::emptyGraph(), []);
        $this->processor->reset();

        self::assertNull($this->processor->getPreparedConfiguration());
        $this->processor->prepare(self::emptyGraph(), []);
        self::assertNotNull($this->processor->getPreparedConfiguration());
    }

    #[Test]
    public function itResetsWithoutTraversingTheClassUniverse(): void
    {
        $this->replace(self::configurationWithOneStaticLayer());
        $classUniverse = (static function (): Generator {
            yield throw new LogicException('Reset must not traverse the class universe.');
        })();

        $this->processor->reset();

        self::assertNull($this->processor->getPreparedConfiguration());
        unset($classUniverse);
    }

    #[Test]
    public function itRebuildsObservedSpellingForEveryPreparation(): void
    {
        $this->replace(new ViewDefinition(
            new LayerRegistry([new LayerDefinition('all', new MembershipSpec(patterns: ['**']))], new ClassContextFactory()),
            new LayerPolicy([]),
            CoverageMode::Ignore,
        ));
        $first = SymbolPath::forClass('App', 'First');
        $second = SymbolPath::forClass('App', 'Second');

        $this->processor->prepare(self::emptyGraph(), [$first]);
        self::assertSame(['App\\First'], $this->processor->getPreparedConfiguration()?->get('default')->registry()->contextFactory->observedNames());
        $this->processor->prepare(self::emptyGraph(), [$second]);
        self::assertSame(['App\\Second'], $this->processor->getPreparedConfiguration()?->get('default')->registry()->contextFactory->observedNames());
    }

    #[Test]
    public function itImplementsTheLayerPolicyPreparationContract(): void
    {
        $reflection = new ReflectionClass(ArchitecturePolicy::class);
        self::assertTrue($reflection->implementsInterface(LayerPolicyPreparationInterface::class));
    }

    private function replace(ViewDefinition $configuration): void
    {
        $this->processor->replace(new ArchitectureFactoryResult(new \Qualimetrix\Analysis\Policy\Architecture\View\ViewSet($configuration->isEmpty() ? [] : [$configuration])));
    }

    private static function configurationWithOneStaticLayer(): ViewDefinition
    {
        $controller = new LayerDefinition(
            'controller',
            new MembershipSpec(patterns: ['App\\Controller\\**']),
        );

        return new ViewDefinition(
            registry: new LayerRegistry([$controller], new ClassContextFactory()),
            policy: new LayerPolicy([]),
            coverage: CoverageMode::Ignore,
        );
    }

    private static function emptyConfiguration(): ViewDefinition
    {
        return new ViewDefinition(
            new LayerRegistry([], new ClassContextFactory()),
            new LayerPolicy([]),
            CoverageMode::Ignore,
        );
    }

    private static function emptyGraph(): DependencyGraphInterface
    {
        return AdjacencyGraphBuilder::empty();
    }
}
