<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Architecture\Unit;

use InvalidArgumentException;
use LogicException;
use OutOfBoundsException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ProjectScopeDoor;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ProjectScopeJudgement;
use Qualimetrix\Analysis\Policy\Architecture\ArchitecturePolicy;
use Qualimetrix\Analysis\Policy\Architecture\Configuration\ArchitectureConfigurationFactory;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypes;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypeSourceInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Movement\MovementSelection;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\ClassContextFactory;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerShadowing;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ShadowExemption;
use Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\AssignmentBinding;
use Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\AssignmentReference;
use Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\ViewAssignment;
use Qualimetrix\Analysis\Policy\Architecture\Movement\MovementPreparation;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewBinding;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Tests\Analysis\Evidence\CircularDependency\Support\AdjacencyGraphBuilder;
use Qualimetrix\Tests\Analysis\Policy\Architecture\Support\ArchitectureDocument;
use Throwable;

#[CoversClass(AssignmentReference::class)]
#[CoversClass(ViewAssignment::class)]
final class AssignmentReferenceTest extends TestCase
{
    #[Test]
    public function itProjectsEachObservedNameInEveryViewWithoutReadingTheInstallAgain(): void
    {
        $a = SymbolPath::fromClassFqn('App\Sales\Order');
        $b = SymbolPath::fromClassFqn('App\Other');
        $graph = AdjacencyGraphBuilder::typed(['App\Sales\Order' => [
            ['Lib\Base', DependencyType::Extends],
            ['Docs\Only', DependencyType::Docblock],
            ['countable', DependencyType::Implements],
        ]]);
        $config = (new ArchitectureConfigurationFactory())->fromResolved(ArchitectureDocument::file(['views' => [
            'modules' => ['layers' => [
                ['name' => 'module-{module}', 'patterns' => ['App\{module}\**'], 'exclude' => ['extends' => ['Lib\Absent']]],
                ['name' => 'missing-{module}', 'patterns' => ['Missing\{module}\**']],
            ]],
            'roles' => ['layers' => [
                ['name' => 'maybe', 'patterns' => ['App\**'], 'exclude' => ['extends' => ['Lib\Absent']]],
                ['name' => 'excluded', 'suffix' => ['Order'], 'exclude' => ['patterns' => ['App\**']]],
                ['name' => 'sales', 'patterns' => ['App\Sales\**'], 'exposes' => []],
                ['name' => 'late', 'suffix' => ['Order'], 'exclude' => ['implements' => ['Lib\Unknown']]],
                ['name' => 'rest', 'patterns' => ['**']],
            ]],
        ]]));
        $source = new class implements ExternalSupertypeSourceInterface {
            public bool $closed = false;
            /** @var list<string> */
            public array $requests = [];

            public function isConfigured(): bool
            {
                return $this->closed ? throw new LogicException('Late install check') : true;
            }

            public function supertypesOf(string $fqcn): ExternalSupertypes
            {
                $this->requests[] = $fqcn;
                return $this->closed ? throw new LogicException('Late lookup') : ExternalSupertypes::notPlaced();
            }
        };
        $policy = new ArchitecturePolicy(install: $source);
        $policy->replace($config);
        $scope = new ProjectScopeJudgement([ProjectScopeDoor::Paths]);
        [$classes, $views] = (new ViewBinding($config->views))->bindForAssignments($graph, [$a, $b], clone $source, $scope, [$b, $a]);
        $reference = AssignmentBinding::forReference($policy->configuredViews())->reference($graph, (static function () use ($a, $b) {
            yield $a;
            yield $b;
        })(), $source, $scope, [$b, $a]);
        self::assertSame(['Lib\Absent', 'Lib\Unknown'], array_values(array_intersect($source->requests, ['Lib\Absent', 'Lib\Unknown'])));
        $source->closed = true;
        self::assertNull($policy->getPreparedConfiguration());
        self::assertTrue($reference->coversResolved($classes->contextFactory));
        self::assertSame(['modules', 'roles'], $reference->viewNames());
        self::assertSame(['App\Sales\Order', 'App\Other', 'Lib\Base', 'Docs\Only', 'countable'], $reference->observedNames());
        self::assertSame('Countable', $reference->context('countable')->fqn);
        self::assertTrue($reference->context('countable')->declarationAnalysed);
        self::assertSame([
            'hasDeclaredEntries' => true,
            'emptyTemplates' => ['missing-{module}'],
            'absorbedBindings' => [],
            'layers' => ['module-Sales'],
            'provisional' => true,
        ], $reference->metadata('modules'));

        $rows = iterator_to_array($reference->assignments(), false);
        self::assertCount(10, $rows);
        foreach ($rows as $i => $row) {
            $name = $reference->observedNames()[intdiv($i, 2)];
            $path = SymbolPath::fromClassFqn($name);
            self::assertSame($name, $row->observedName);
            self::assertSame($i >= 4, $row->edgeEndOnly);
            self::assertSame($reference->viewNames()[$i % 2], $row->viewName);
            $registry = $views->get($row->viewName)->registry();
            self::assertEquals($registry->resolveAll($path), $row->matches);
            self::assertEquals($registry->establishedMatches($path), $row->established);
            self::assertEquals(LayerShadowing::verdicts($row->established), $row->shadowVerdicts);
            self::assertSame($registry->excludedLayers($path), $row->excluded);
            self::assertSame($registry->unansweredExcludeLayers($path), $row->unansweredExcludes);
            self::assertSame($registry->undecidedLayers($path), $row->undecided);
            self::assertSame($registry->chainStopsAt($path), $row->chainStopsAt);
            self::assertSame($registry->contenders($path), $row->contenders);
        }
        self::assertSame('maybe', $rows[1]->matches[0]->layerName);
        self::assertSame('sales', $rows[1]->established[0]->layerName);
        self::assertSame(['excluded'], $rows[1]->excluded);
        self::assertSame(['maybe', 'late'], $rows[1]->unansweredExcludes);
        self::assertSame(['maybe'], $rows[1]->undecided);
        self::assertNotEmpty($rows[1]->chainStopsAt);
        self::assertNotNull($rows[1]->shadowVerdicts[0]->exemption);
        foreach ($reference->assignments() as $row) {
            self::assertEquals($rows[0], $row);
            self::assertEquals($rows, iterator_to_array($reference->assignments(), false));

            break;
        }
        self::assertFalse($reference->explain('App\Sales\Order', 'roles', 2)->exposed);
        self::assertTrue($reference->explain('App\Sales\Order', 'roles', 4)->exposed);
        self::assertEquals($rows, iterator_to_array($reference->assignments(), false));
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function itRefusesComparisonWithoutViews(bool $withName): void
    {
        $policy = new ArchitecturePolicy();
        $policy->replace((new ArchitectureConfigurationFactory())->fromResolved(ArchitectureDocument::file([])));
        $classes = $withName ? [SymbolPath::fromClassFqn('App\A')] : [];
        $unused = (static function () {
            yield self::fail('A binding without views must not start the metric walk.');
        })();
        $reference = AssignmentBinding::forReference($policy->configuredViews())->reference(AdjacencyGraphBuilder::empty(), $classes, null, null, $unused);
        self::assertSame([], $reference->viewNames());
        self::assertSame($withName ? ['App\A'] : [], $reference->observedNames());
        self::assertSame([], iterator_to_array($reference->assignments()));
        $this->expectException(LogicException::class);
        $reference->coversResolved(new ClassContextFactory());
    }

    #[Test]
    public function itPropagatesALateMetricFailureEvenAfterAnEmptyExpansion(): void
    {
        $policy = new ArchitecturePolicy();
        $policy->replace((new ArchitectureConfigurationFactory())->fromResolved(ArchitectureDocument::file([
            'layers' => [['name' => 'module-{m}', 'patterns' => ['Missing\{m}\**']]],
        ])));
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Interrupted class walk');
        AssignmentBinding::forReference($policy->configuredViews())->reference(AdjacencyGraphBuilder::empty(), [SymbolPath::fromClassFqn('App\A')], null, null, self::failingWalk());
    }

    /** @return iterable<SymbolPath> */
    private static function failingWalk(): iterable
    {
        yield SymbolPath::fromClassFqn('App\A');
        throw new LogicException('Interrupted class walk');
    }

    #[Test]
    public function itKeepsThePreparedHeadWhenTheReferenceHasNoWitnesses(): void
    {
        $movement = new MovementPreparation();
        $policy = new ArchitecturePolicy(movement: $movement);
        $policy->replace((new ArchitectureConfigurationFactory())->fromResolved(ArchitectureDocument::file([
            'layers' => [['name' => 'module-{m}', 'patterns' => ['App\{m}\**']]],
        ])));
        $head = AdjacencyGraphBuilder::empty();
        $policy->prepare($head, [SymbolPath::fromClassFqn('App\Sales\Order')]);
        $prepared = $policy->getPreparedConfiguration();
        self::assertNotNull($prepared);
        $reference = AssignmentBinding::forReference($policy->configuredViews())->reference(AdjacencyGraphBuilder::empty(), [], null, null, []);
        self::assertSame([], iterator_to_array($reference->assignments()));
        self::assertSame([
            'hasDeclaredEntries' => true,
            'emptyTemplates' => ['module-{m}'],
            'absorbedBindings' => [],
            'layers' => [],
            'provisional' => false,
        ], $reference->metadata('default'));
        self::assertSame($prepared, $policy->getPreparedConfiguration());
        self::assertTrue($movement->compare($head, $head, [], MovementSelection::Both)->isComplete());
        $factory = $prepared->get('default')->registry()->contextFactory;
        self::assertNotNull($factory->cachedObserved('App\Sales\Order'));
        $this->expectException(LogicException::class);
        new AssignmentReference($factory, $prepared, []);
    }

    #[Test]
    public function itAgreesWithThePreparedRegistryForOrderIndependentSpellingAndShadows(): void
    {
        $policy = new ArchitecturePolicy();
        $policy->replace((new ArchitectureConfigurationFactory())->fromResolved(ArchitectureDocument::file([
            'layers' => [
                ['name' => 'app', 'patterns' => ['App\**']],
                ['name' => 'orders', 'patterns' => ['App\Order']],
                ['name' => 'rest', 'patterns' => ['**']],
            ],
        ])));
        $graph = AdjacencyGraphBuilder::empty();
        $classes = array_map(SymbolPath::fromClassFqn(...), ['App\order', 'App\Other', 'App\Order']);
        $policy->prepare($graph, $classes);
        $prepared = $policy->getPreparedConfiguration();
        self::assertNotNull($prepared);
        $registry = $prepared->get('default')->registry();
        $names = $registry->contextFactory->observedNames();
        self::assertSame(['App\Order', 'App\Other'], $names);
        $subject = SymbolPath::fromClassFqn($names[0]);
        $matches = $registry->resolveAll($subject);
        $established = $registry->establishedMatches($subject);
        $shadows = \Qualimetrix\Analysis\Policy\Architecture\Layer\LayerShadowing::verdicts($established);

        $reference = AssignmentBinding::forReference($policy->configuredViews())->reference($graph, $classes, null, null, []);
        self::assertSame($names, $reference->observedNames());
        $row = iterator_to_array($reference->assignments(), false)[0];
        self::assertSame('App\Order', $row->observedName);
        self::assertFalse($row->edgeEndOnly);
        self::assertSame(['app', 'orders', 'rest'], array_column($row->matches, 'layerName'));
        self::assertSame('app', $row->established[0]->layerName);
        self::assertSame([null, ShadowExemption::NarrowerDeclaredFirst], array_column($row->shadowVerdicts, 'exemption'));
        self::assertEquals($matches, $row->matches);
        self::assertEquals($established, $row->established);
        self::assertEquals($shadows, $row->shadowVerdicts);
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function itPreservesTheAcceptedHeadAcrossTraversalAndLateFailure(bool $failLate): void
    {
        $movement = new MovementPreparation();
        $install = self::createStub(ExternalSupertypeSourceInterface::class);
        $install->method('isConfigured')->willReturn(true);
        $requests = [];
        $install->method('supertypesOf')->willReturnCallback(static function (string $name) use (&$requests): ExternalSupertypes {
            $requests[] = $name;

            return ExternalSupertypes::notPlaced();
        });
        $policy = new ArchitecturePolicy(install: $install, movement: $movement);
        $config = (new ArchitectureConfigurationFactory())->fromResolved(ArchitectureDocument::file([
            'layers' => [['name' => 'app', 'patterns' => ['App\**']]],
        ]));
        $policy->replace($config);
        $head = AdjacencyGraphBuilder::empty();
        $a = SymbolPath::fromClassFqn('App\A');
        $policy->prepare($head, [$a]);
        $accepted = $policy->getPreparedConfiguration();
        self::assertNotNull($accepted);
        $registry = $accepted->get('default')->registry();
        $matches = $registry->resolveAll($a);
        self::assertCount(1, $matches);
        $graph = AdjacencyGraphBuilder::build(['App\A' => ['App\B']]);
        $fault = null;
        if ($failLate) {
            // Retain the private factory only to invalidate the second lookup deterministically.
            [$classes, $views, $provisional] = (new ViewBinding($config->views))->bindForAssignments($graph, [$a], $install, null, []);
            $fault = $classes->contextFactory;
            $reference = new AssignmentReference($fault, $views, $provisional);
        } else {
            $reference = AssignmentBinding::forReference($policy->configuredViews())->reference($graph, [$a], $install, null, []);
        }
        self::assertContains('App\B', $requests);
        $before = $requests;
        $seen = [];
        try {
            foreach ($reference->assignments() as $row) {
                $seen[] = $row->observedName;
                $fault?->bindExternalSupertypeSource(null);
            }
            self::assertFalse($failLate);
        } catch (LogicException $error) {
            self::assertTrue($failLate);
            self::assertSame('Assignment requires an already resolved class context.', $error->getMessage());
        }
        self::assertSame($failLate ? ['App\A'] : ['App\A', 'App\B'], $seen);
        self::assertSame($before, $requests);
        self::assertSame($accepted, $policy->getPreparedConfiguration());
        self::assertSame($matches, $registry->resolveAll($a));
        self::assertTrue($movement->compare($head, $head, [], MovementSelection::Both)->isComplete());
    }

    #[Test]
    #[TestWith(['foreign'])]
    #[TestWith(['provisional'])]
    #[TestWith(['valid'])]
    public function itRequiresConsistentBindingsAndReleasesMatchesBeforeYield(string $scenario): void
    {
        $binding = new ViewBinding((new ArchitectureConfigurationFactory())->fromResolved(ArchitectureDocument::file([
            'layers' => [['name' => 'app', 'patterns' => ['App\**']]],
        ]))->views);
        $a = SymbolPath::fromClassFqn('App\A');
        $graph = AdjacencyGraphBuilder::empty();
        [$classes, $views] = $binding->bindForAssignments($graph, [$a], null, null, []);
        if ($scenario === 'foreign') {
            [, $views] = $binding->bindForAssignments($graph, [$a], null, null, []);
            $this->expectException(LogicException::class);
            $this->expectExceptionMessage('share the completed assignment binding');
        } elseif ($scenario === 'provisional') {
            $this->expectException(LogicException::class);
            $this->expectExceptionMessage('Unknown provisional view');
        }
        $reference = new AssignmentReference($classes->contextFactory, $views, $scenario === 'provisional' ? ['missing' => true] : []);
        $registry = $views->get('default')->registry();
        foreach ($reference->assignments() as $row) {
            self::assertNotSame($row->matches[0], $registry->resolveAll($a)[0]);

            return;
        }
        self::fail('Expected an assignment.');
    }

    #[Test]
    public function itLeavesTheAcceptedBindingAloneOnFailedPreparation(): void
    {
        $policy = new ArchitecturePolicy();
        $graph = AdjacencyGraphBuilder::empty();
        $policy->replace((new ArchitectureConfigurationFactory())->fromResolved(ArchitectureDocument::file([
            'layers' => [['name' => 'app', 'patterns' => ['App\**']]],
        ])));
        $policy->prepare($graph, []);
        $accepted = $policy->getPreparedConfiguration();
        self::assertNotNull($accepted);
        try {
            AssignmentBinding::forReference($policy->configuredViews())->reference($graph, (static function () {
                yield SymbolPath::fromClassFqn('App\A');

                throw new LogicException('Incomplete input');
            })(), null, null, []);
            self::fail('Expected binding to fail.');
        } catch (LogicException $e) {
            self::assertSame('Incomplete input', $e->getMessage());
        }
        self::assertSame($accepted, $policy->getPreparedConfiguration());
    }

    #[Test]
    public function itInvalidatesCompletionOnRebinding(): void
    {
        $factory = new ClassContextFactory();
        $factory->bindGraph(AdjacencyGraphBuilder::empty(), []);
        $factory->completeObserved([]);
        self::assertTrue($factory->completedForAssignments);
        $factory->bindExternalSupertypeSource(null);
        self::assertFalse($factory->completedForAssignments);
        $factory->completeObserved([]);
        $factory->bindGraph(AdjacencyGraphBuilder::empty(), []);
        self::assertFalse($factory->completedForAssignments);
    }

    /** @param class-string<Throwable> $exception */
    #[Test]
    #[TestWith(['App\a', 'default', 0, InvalidArgumentException::class])]
    #[TestWith(['App\Unknown', 'default', 0, InvalidArgumentException::class])]
    #[TestWith(['App\A', 'unknown', 0, InvalidArgumentException::class])]
    #[TestWith(['App\A', 'default', 1, OutOfBoundsException::class])]
    public function itRefusesInvalidExplanationCoordinates(string $name, string $view, int $index, string $exception): void
    {
        $policy = new ArchitecturePolicy();
        $policy->replace((new ArchitectureConfigurationFactory())->fromResolved(ArchitectureDocument::file([
            'layers' => [['name' => 'app', 'patterns' => ['App\**']]],
        ])));
        $reference = AssignmentBinding::forReference($policy->configuredViews())->reference(AdjacencyGraphBuilder::empty(), [SymbolPath::fromClassFqn('App\A')], null, null, []);
        $this->expectException($exception);
        $reference->explain($name, $view, $index);
    }
}
