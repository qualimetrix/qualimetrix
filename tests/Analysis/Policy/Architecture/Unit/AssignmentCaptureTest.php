<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Architecture\Unit;

use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ProjectScopeJudgement;
use Qualimetrix\Analysis\Finding\Contract\Rule\RuleExecutionIdentity;
use Qualimetrix\Analysis\Policy\Architecture\ArchitecturePolicy;
use Qualimetrix\Analysis\Policy\Architecture\Configuration\ArchitectureConfigurationFactory;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypes;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypeSourceInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\ExternalAnswerUnavailable;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentWork;
use Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\AssignmentBinding;
use Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\DetachedAssignments;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\ClassType;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Tests\Analysis\Evidence\CircularDependency\Support\AdjacencyGraphBuilder;
use Qualimetrix\Tests\Analysis\Policy\Architecture\Support\ArchitectureDocument;
use Throwable;
use WeakReference;

#[CoversClass(AssignmentBinding::class)]
#[CoversClass(AssignmentWork::class)]
#[CoversClass(DetachedAssignments::class)]
final class AssignmentCaptureTest extends TestCase
{
    private const array DISABLED = ['prepared' => false, 'queried' => false, 'paths' => null];

    #[Test]
    public function itKeepsOnlyRestartableAnswersAcrossResetAndClosedReplay(): void
    {
        $install = self::source();
        $reference = clone $install;
        $policy = self::policy($install, [
            ['name' => 'module-{m}', 'patterns' => ['App\{m}\**'], 'exclude' => ['extends' => ['Lib\Absent']]],
            ['name' => 'unused-{m}', 'patterns' => ['Other\{m}\**']],
            ['name' => 'sales', 'suffix' => ['Order', 'Order'], 'exposes' => []],
            ['name' => 'fallback', 'patterns' => ['**'], 'exposes' => ['App', 'Lib']],
        ]);
        self::assertTrue($policy->usesInstall($install));
        self::assertFalse($policy->usesInstall($reference));
        $name = 'App\Sales\Order';
        $path = SymbolPath::fromClassFqn($name);
        $graph = self::graph([$name => [['Lib\Base', DependencyType::Extends]]]);
        $scope = new ProjectScopeJudgement();
        [$binding, $schedule] = self::prepared($policy, $graph, [$path], $scope);
        $args = [$binding, $graph, $reference, $scope, $schedule, 10000, 100000];
        $result = $policy->captureAssignments(...$args);
        self::assertNotNull($result);
        $again = $policy->captureAssignments(...$args);
        self::assertNotNull($again);
        self::assertTrue($result->equivalentTo($again));
        $prepared = $policy->getPreparedConfiguration();
        self::assertNotNull($prepared);
        $weak = array_map(WeakReference::create(...), [$policy, $graph, $install, $reference, $prepared]);
        $policy->reset();
        self::assertNull($policy->captureAssignments(...$args));
        unset($args, $policy, $graph, $install, $reference, $prepared);
        foreach ($weak as $ref) {
            self::assertNull($ref->get());
        }
        self::assertSame([$name, 'Lib\Base'], $result->observedNames());
        self::assertTrue($result->metadata('default')['provisional']);
        self::assertSame(['unused-{m}'], $result->metadata('default')['emptyTemplates']);
        self::assertSame(['Lib\Base'], $result->context($name)['parentClasses'] ?? null);
        self::assertTrue($result->context('Lib\Base')['edgeEndOnly'] ?? false);
        self::assertSame('ignore', $result->policy('default')['coverage']);
        $layers = $result->definitions('default');
        self::assertNull($layers[0]['exposes']);
        self::assertSame([], $layers[1]['exposes']);
        self::assertSame(['App', 'Lib'], $layers[2]['exposes']);
        $rows = iterator_to_array($result->assignments());
        self::assertSame('module-Sales', $rows[0]['matches'][0]['layerName'] ?? null);
        self::assertSame('sales', $rows[0]['established'][0]['layerName'] ?? null);
        self::assertSame(['module-Sales'], $rows[0]['unansweredExcludes'] ?? null);
        self::assertSame($rows, iterator_to_array($result->assignments()));
        self::assertSame([0, 1], array_column($result->explain($name, 'default', 1)['alternatives'], 'position'));
        self::assertSame([true, false], array_column($result->explain($name, 'default', 2)['exposures'], 'matches'));
    }

    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function itDistinguishesZeroViewsFromEmptyExpansion(bool $zeroViews): void
    {
        $source = self::source();
        $policy = self::policy($source, $zeroViews ? [] : [['name' => 'other-{m}', 'patterns' => ['Other\{m}\**']]]);
        $graph = self::graph(['App\A' => []]);
        $scope = new ProjectScopeJudgement();
        [$binding, $schedule] = self::prepared($policy, $graph, [SymbolPath::fromClassFqn('App\A')], $scope);
        $result = $policy->captureAssignments($binding, $graph, $source, $scope, $schedule, 1000, 10000);
        self::assertNotNull($result);
        self::assertSame($zeroViews, $result->context('App\A') === null);
        self::assertCount($zeroViews ? 0 : 1, iterator_to_array($result->assignments()));
        self::assertNull($policy->captureAssignments($binding, self::graph(['App\A' => []]), $source, $scope, $schedule, 1000, 10000));
        self::assertNull($policy->captureAssignments($binding, $graph, $source, new ProjectScopeJudgement(), $schedule, 1000, 10000));
        $schedule['paths'] = $zeroViews ? [] : null;
        self::assertNull($policy->captureAssignments($binding, $graph, $source, $scope, $schedule, 1000, 10000));
    }

    #[Test]
    public function itAdmitsPrefixesBeforeExpansionAndCountsEachDuplicateAlternative(): void
    {
        $source = self::source();
        $scope = new ProjectScopeJudgement();
        $policy = self::policy($source, [['name' => 'all', 'patterns' => ['**']]]);
        $binding = $policy->reset();
        $shallow = self::graph([str_repeat('A', 81) => []]);
        $deep = self::graph([str_repeat('A\\', 40) . 'B' => []]);
        $first = $policy->captureAssignments($binding, $shallow, $source, $scope, self::DISABLED, 1000, 2000);
        self::assertNotNull($first);
        self::assertNull($policy->captureAssignments($binding, $deep, $source, $scope, self::DISABLED, 1000, 2000));
        self::assertNotNull($policy->captureAssignments($binding, $deep, $source, $scope, self::DISABLED, 1000, 20000));
        $policy = self::policy($source, [['name' => 'all', 'suffix' => array_fill(0, 200, 'A')]]);
        $binding = $policy->reset();
        self::assertNull($policy->captureAssignments($binding, $shallow, $source, $scope, self::DISABLED, 500, 10000));
        $changed = $policy->captureAssignments($binding, $shallow, $source, $scope, self::DISABLED, 2000, 10000);
        self::assertNotNull($changed);
        self::assertFalse($first->equivalentTo($changed));
    }

    #[Test]
    #[TestWith([DependencyType::Extends])]
    #[TestWith([DependencyType::Implements])]
    public function itBoundsRepeatedInheritedSeedsAndInterfaceQueuesBeforeAnyRow(DependencyType $type): void
    {
        $edges = [];
        for ($i = 0; $i < 25; ++$i) {
            $edges['App\Child' . $i] = [['App\Base', $type]];
        }
        for ($i = 0; $i < 32; ++$i) {
            $edges['App\Base'][] = ['Lib\I' . $i, $type === DependencyType::Extends ? DependencyType::Implements : DependencyType::Extends];
        }
        $graph = self::graph($edges);
        $source = self::source();
        $policy = self::policy($source, [['name' => 'app', 'patterns' => ['App']]]);
        $binding = $policy->reset();
        $scope = new ProjectScopeJudgement();
        self::assertNull($policy->captureAssignments($binding, $graph, $source, $scope, self::DISABLED, 5000, 1000000));
        self::assertNull($policy->getPreparedConfiguration());
        $result = $policy->captureAssignments($binding, $graph, $source, $scope, self::DISABLED, 50000, 1000000);
        self::assertNotNull($result);
        self::assertContains('Lib\I31', $result->context('App\Child24')['interfaces'] ?? []);
        $paths = array_map(SymbolPath::fromClassFqn(...), array_keys($edges));
        $policy->prepare($graph, $paths);
        $prepared = $policy->getPreparedConfiguration();
        self::assertNotNull($prepared);
        $registry = $prepared->get('default')->registry();
        self::assertSame('app', $registry->resolveLayer($paths[0]));
        self::assertSame($registry->resolveAll($paths[0])[0], $registry->resolveAll($paths[0])[0]);
    }

    #[Test]
    public function itRejectsDifferentResolvedFactsAndAReplacedGeneration(): void
    {
        $install = self::source();
        $policy = self::policy($install, [['name' => 'app', 'patterns' => ['App']]]);
        $graph = self::graph(['App\A' => [['Lib\Base', DependencyType::Extends]]]);
        $scope = new ProjectScopeJudgement();
        [$binding, $schedule] = self::prepared($policy, $graph, [SymbolPath::fromClassFqn('App\A')], $scope);
        $changed = new class implements ExternalSupertypeSourceInterface {
            public ?ArchitecturePolicy $reset = null;

            public function isConfigured(): bool
            {
                return true;
            }

            public function supertypesOf(string $fqcn): ExternalSupertypes
            {
                $this->reset?->reset();

                return new ExternalSupertypes(true, $fqcn, ClassType::Class_, null, [], [], false, false, null);
            }
        };
        self::assertNull($policy->captureAssignments($binding, $graph, $changed, $scope, $schedule, 1000, 10000));
        self::assertNotNull($policy->captureAssignments($binding, $graph, $install, $scope, $schedule, 1000, 10000));
        $binding = $policy->reset();
        $changed->reset = $policy;
        self::assertNull($policy->captureAssignments($binding, $graph, $changed, $scope, self::DISABLED, 1000, 10000));
        self::assertFalse($policy->isCurrentBinding($binding));
    }

    #[Test]
    #[TestWith(['patterns'])]
    #[TestWith(['exposes'])]
    public function itDiscardsTheEntireAttemptOnALatePatternFailure(string $key): void
    {
        $source = self::source();
        $layer = ['name' => 'all', 'patterns' => ['App']];
        $layer[$key] = ['App', str_repeat('A', 100000)];
        $policy = self::policy($source, [$layer]);
        $graph = self::graph(['App\A' => []]);
        $scope = new ProjectScopeJudgement();
        self::assertNull($policy->captureAssignments($policy->reset(), $graph, $source, $scope, self::DISABLED, 10000, 1000000));
        self::assertNull($policy->getPreparedConfiguration());
    }

    /** @param class-string<Throwable> $failure */
    #[Test]
    #[TestWith([ExternalAnswerUnavailable::class])]
    #[TestWith([LogicException::class])]
    public function itPropagatesReferenceFailures(string $failure): void
    {
        $source = self::source();
        $policy = self::policy($source, [['name' => 'all', 'patterns' => ['**']]]);
        $graph = self::graph(['App\A' => [['Lib\Base', DependencyType::Extends]]]);
        $reader = new class ($failure) implements ExternalSupertypeSourceInterface {
            /** @param class-string<Throwable> $failure */
            public function __construct(private string $failure) {}

            public function isConfigured(): bool
            {
                return true;
            }

            public function supertypesOf(string $fqcn): ExternalSupertypes
            {
                throw new $this->failure();
            }
        };
        $this->expectException($failure);
        $policy->captureAssignments($policy->reset(), $graph, $reader, new ProjectScopeJudgement(), self::DISABLED, 1000, 10000);
    }

    /**
     * @param list<SymbolPath> $paths
     *
     * @return array{object,array{prepared:bool,queried:bool,paths:list<SymbolPath>|null}}
     */
    private static function prepared(ArchitecturePolicy $policy, DependencyGraphInterface $graph, array $paths, ProjectScopeJudgement $scope): array
    {
        $binding = $policy->prepare($graph, $paths);
        $identity = new RuleExecutionIdentity();
        self::assertTrue($policy->startAssignmentSchedule($binding, $scope, 100));
        $policy->notJudgedWarning($scope);
        if ($policy->hasDeclaredLayers()) {
            $views = $policy->getPreparedConfiguration();
            self::assertNotNull($views);
            $walk = $views->beginEvidence($scope, $identity);
            self::assertNotNull($walk);
            $walk->beginClasses();
            foreach ($paths as $path) {
                self::assertTrue($walk->reservePath());
                $views->get('default')->registry()->resolveAll($path);
            }
            $walk->endClasses($paths);
            $walk->endEvidence();
        }
        $schedule = $policy->finishAssignmentSchedule($binding, $scope, $identity);
        self::assertNotNull($schedule);

        return [$binding, ['prepared' => true] + $schedule];
    }

    /** @param list<array<string,mixed>> $layers */
    private static function policy(ExternalSupertypeSourceInterface $source, array $layers): ArchitecturePolicy
    {
        $policy = new ArchitecturePolicy(install: $source);
        $policy->replace((new ArchitectureConfigurationFactory())->fromResolved(ArchitectureDocument::file($layers === [] ? [] : ['layers' => $layers])));

        return $policy;
    }

    /** @param array<string,list<array{string,DependencyType}>> $edges */
    private static function graph(array $edges): DependencyGraphInterface
    {
        $graph = AdjacencyGraphBuilder::typed($edges);
        $declarations = [];
        foreach (array_keys($edges) as $name) {
            $path = DeclarationPath::of(SymbolPath::fromClassFqn($name), RelativePath::fromString('a.php'), DeclarationOrdinal::fromRank(\count($declarations)));
            $declarations[] = ClassLikeDeclaration::of($path, ClassType::Class_, false, false);
        }

        return AdjacencyGraphBuilder::fromState(array_values($graph->getAllDependencies()), [], [], array_values($graph->getAllClasses()), $declarations);
    }

    private static function source(): ExternalSupertypeSourceInterface
    {
        return new class implements ExternalSupertypeSourceInterface {
            public function isConfigured(): bool
            {
                return true;
            }

            public function supertypesOf(string $fqcn): ExternalSupertypes
            {
                return ExternalSupertypes::notPlaced();
            }
        };
    }
}
