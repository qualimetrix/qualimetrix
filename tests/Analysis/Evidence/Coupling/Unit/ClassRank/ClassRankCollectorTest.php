<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Evidence\Coupling\Unit\ClassRank;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\Coupling\ClassRank\ClassRankCollector;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphBuilderInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Evidence\DependencyModel\DependencyGraphBuilder;
use Qualimetrix\Analysis\Evidence\DependencyModel\UnplacedExternalClassSpelling;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\AggregationStrategy;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag;
use Qualimetrix\Analysis\Evidence\Measurement\Repository\InMemoryMetricRepository;
use Qualimetrix\Analysis\Finding\Contract\Location;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\ClassType;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\LogicalClassPath;
use Qualimetrix\Core\Symbol\MetricSubject;
use Qualimetrix\Core\Symbol\SymbolLevel;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Tests\Analysis\Evidence\CircularDependency\Support\AdjacencyGraphBuilder;

#[CoversClass(ClassRankCollector::class)]
final class ClassRankCollectorTest extends TestCase
{
    private ClassRankCollector $collector;
    private DependencyGraphBuilderInterface $graphBuilder;

    protected function setUp(): void
    {
        $this->collector = new ClassRankCollector();
        $this->graphBuilder = AdjacencyGraphBuilder::builder();
    }

    #[Test]
    public function itNamesItselfClassRank(): void
    {
        self::assertSame('classRank', $this->collector->getName());
    }

    #[Test]
    public function itRequiresCaAndCeMetrics(): void
    {
        self::assertSame(['coupling.ca', 'coupling.ce'], $this->collector->requires());
    }

    #[Test]
    public function itProvidesTheClassRankMetric(): void
    {
        self::assertSame(['coupling.class-rank', 'coupling.class-rank-share'], $this->collector->provides());
    }

    #[Test]
    public function itDeclaresProbabilityAndShareDefinitionsAggregatedAtNamespaceAndProject(): void
    {
        $definitions = $this->collector->getMetricDefinitions();

        self::assertCount(2, $definitions);
        self::assertSame('coupling.class-rank-share', $definitions[1]->name);

        $def = $definitions[0];
        self::assertSame('coupling.class-rank', $def->name);
        self::assertSame(SymbolLevel::Class_, $def->collectedAt);
        self::assertSame(
            [AggregationStrategy::Max, AggregationStrategy::Average, AggregationStrategy::Percentile95],
            $def->getStrategiesForLevel(SymbolLevel::Namespace_),
        );
        self::assertSame(
            [AggregationStrategy::Max, AggregationStrategy::Average, AggregationStrategy::Percentile95],
            $def->getStrategiesForLevel(SymbolLevel::Project),
        );
    }

    #[Test]
    public function itWritesNoMetricsForAnEmptyGraph(): void
    {
        $graph = $this->graph([]);
        $repository = new InMemoryMetricRepository($this->collector->getMetricDefinitions());

        $this->collector->calculate($graph, $repository);

        $classes = iterator_to_array($repository->allLogicalClasses());
        self::assertSame([], $classes, 'Empty graph should produce no class-level metrics');
    }

    #[Test]
    public function itGivesAnIsolatedSingleClassARankOfOne(): void
    {
        // Single class with a dependency on an external (vendor) class
        $deps = [
            $this->dep('App\\Foo', 'Vendor\\Bar'),
        ];

        $graph = $this->graph($deps);
        $repository = new InMemoryMetricRepository($this->collector->getMetricDefinitions());
        $this->registerClass($repository, 'App\\Foo');

        $this->collector->calculate($graph, $repository);

        $fooPath = SymbolPath::forClass('App', 'Foo');
        $metrics = $this->logicalMetrics($repository, $fooPath);

        self::assertEqualsWithDelta(1.0, $metrics->get('coupling.class-rank'), 0.001);
        self::assertSame(1.0, $metrics->get('coupling.class-rank-share'));
    }

    #[Test]
    public function itAssignsRankToAnIsolatedDeclaredLogicalClass(): void
    {
        $isolated = new LogicalClassPath(SymbolPath::forClass('App\\Isolated', 'Standalone'));
        $graph = $this->graph([], [$isolated]);
        $repository = new InMemoryMetricRepository($this->collector->getMetricDefinitions());
        $this->registerClass($repository, 'App\\Isolated\\Standalone');

        $this->collector->calculate($graph, $repository);

        self::assertSame(
            1.0,
            $this->logicalMetrics($repository, SymbolPath::forClass('App\\Isolated', 'Standalone'))->get('coupling.class-rank'),
        );
    }

    #[Test]
    public function itCalculatesOneLogicalRankForDuplicateClassDeclarations(): void
    {
        $class = SymbolPath::forClass('App\\Service', 'Twin');
        $graph = $this->graph([], [new LogicalClassPath($class)]);
        $repository = new InMemoryMetricRepository($this->collector->getMetricDefinitions());
        $repository->addSubject(
            \Qualimetrix\Core\Symbol\MetricSubject::declaration(DeclarationPath::of($class, RelativePath::fromString('src/FirstTwin.php'), DeclarationOrdinal::fromRank(0))),
            new MetricBag(),
            RelativePath::fromString('src/FirstTwin.php'),
            10,
        );
        $repository->addSubject(
            \Qualimetrix\Core\Symbol\MetricSubject::declaration(DeclarationPath::of($class, RelativePath::fromString('src/SecondTwin.php'), DeclarationOrdinal::fromRank(0))),
            new MetricBag(),
            RelativePath::fromString('src/SecondTwin.php'),
            20,
        );

        $this->collector->calculate($graph, $repository);

        self::assertCount(1, iterator_to_array($repository->allLogicalClasses()));
        self::assertCount(2, iterator_to_array($repository->allDeclarations()));
        self::assertSame(1.0, $this->logicalMetrics($repository, $class)->get('coupling.class-rank'));
        self::assertSame(1.0, $this->logicalMetrics($repository, $class)->get('coupling.class-rank-share'));
    }

    #[Test]
    public function itGivesTheMostDependedOnClassTheHighestRank(): void
    {
        // A->B, C->B: B has the most incoming links, so B should have the highest rank
        $deps = [
            $this->dep('App\\A', 'App\\B'),
            $this->dep('App\\C', 'App\\B'),
        ];

        $graph = $this->graph($deps);
        $repository = new InMemoryMetricRepository($this->collector->getMetricDefinitions());
        $this->registerClass($repository, 'App\\A');
        $this->registerClass($repository, 'App\\B');
        $this->registerClass($repository, 'App\\C');

        $this->collector->calculate($graph, $repository);

        $rankA = $this->logicalMetrics($repository, SymbolPath::forClass('App', 'A'))->get('coupling.class-rank');
        $rankB = $this->logicalMetrics($repository, SymbolPath::forClass('App', 'B'))->get('coupling.class-rank');
        $rankC = $this->logicalMetrics($repository, SymbolPath::forClass('App', 'C'))->get('coupling.class-rank');

        self::assertNotNull($rankA);
        self::assertNotNull($rankB);
        self::assertNotNull($rankC);

        // B should have the highest rank (most depended on)
        self::assertGreaterThan($rankA, $rankB);
        self::assertGreaterThan($rankC, $rankB);
    }

    #[Test]
    public function itIncreasesRankAlongADependencyChain(): void
    {
        // A->B->C: C gets votes from B, B gets votes from A
        // C should have highest rank, then B, then A
        $deps = [
            $this->dep('App\\A', 'App\\B'),
            $this->dep('App\\B', 'App\\C'),
        ];

        $graph = $this->graph($deps);
        $repository = new InMemoryMetricRepository($this->collector->getMetricDefinitions());
        $this->registerClass($repository, 'App\\A');
        $this->registerClass($repository, 'App\\B');
        $this->registerClass($repository, 'App\\C');

        $this->collector->calculate($graph, $repository);

        $rankA = (float) $this->logicalMetrics($repository, SymbolPath::forClass('App', 'A'))->get('coupling.class-rank');
        $rankB = (float) $this->logicalMetrics($repository, SymbolPath::forClass('App', 'B'))->get('coupling.class-rank');
        $rankC = (float) $this->logicalMetrics($repository, SymbolPath::forClass('App', 'C'))->get('coupling.class-rank');

        self::assertGreaterThan($rankA, $rankB, 'B should rank higher than A');
        self::assertGreaterThan($rankB, $rankC, 'C should rank higher than B');
    }

    #[Test]
    public function itSkipsVendorClassesAbsentFromTheRepository(): void
    {
        // A depends on Vendor\Bar, but Vendor\Bar is not in the repository
        $deps = [
            $this->dep('App\\A', 'Vendor\\Bar'),
        ];

        $graph = $this->graph($deps);
        $repository = new InMemoryMetricRepository($this->collector->getMetricDefinitions());
        $this->registerClass($repository, 'App\\A');

        $this->collector->calculate($graph, $repository);

        // Vendor\Bar must NOT be added to repository
        $vendorPath = SymbolPath::forClass('Vendor', 'Bar');
        self::assertFalse(
            $this->hasLogical($repository, $vendorPath),
            'Vendor classes must not be added to the repository',
        );

        // A should still get a rank (single project class)
        $rankA = $this->logicalMetrics($repository, SymbolPath::forClass('App', 'A'))->get('coupling.class-rank');
        self::assertEqualsWithDelta(1.0, $rankA, 0.001);
    }

    #[Test]
    public function itExcludesSelfDependenciesFromAClasssOwnRank(): void
    {
        // A->A (self-dependency) and A->B
        $deps = [
            $this->dep('App\\A', 'App\\A'),
            $this->dep('App\\A', 'App\\B'),
        ];

        $graph = $this->graph($deps);
        $repository = new InMemoryMetricRepository($this->collector->getMetricDefinitions());
        $this->registerClass($repository, 'App\\A');
        $this->registerClass($repository, 'App\\B');

        $this->collector->calculate($graph, $repository);

        // Self-dependency should not boost A's own rank
        $rankA = (float) $this->logicalMetrics($repository, SymbolPath::forClass('App', 'A'))->get('coupling.class-rank');
        $rankB = (float) $this->logicalMetrics($repository, SymbolPath::forClass('App', 'B'))->get('coupling.class-rank');

        // B should have higher rank than A (A votes for B, not for itself)
        self::assertGreaterThan($rankA, $rankB);
    }

    #[Test]
    public function itSplitsVotesEquallyAmongDistinctMeasuredTargets(): void
    {
        $graph = $this->graph([
            $this->dep('App\\A', 'App\\B'),
            $this->dep('App\\A', 'App\\C'),
            $this->dep('App\\A', 'App\\B'),
            $this->dep('App\\A', 'Vendor\\D'),
            $this->dep('App\\A', 'App\\A'),
        ]);
        $repository = new InMemoryMetricRepository($this->collector->getMetricDefinitions());
        foreach (['App\\A', 'App\\B', 'App\\C'] as $class) {
            $this->registerClass($repository, $class);
        }

        $this->collector->calculate($graph, $repository);

        $b = $this->logicalMetrics($repository, SymbolPath::forClass('App', 'B'));
        $c = $this->logicalMetrics($repository, SymbolPath::forClass('App', 'C'));
        self::assertSame($b->get('coupling.class-rank'), $c->get('coupling.class-rank'));
        self::assertEqualsWithDelta(1.425 / 3.85, $b->require('coupling.class-rank'), 1e-6);
    }

    #[Test]
    public function itGivesIsolatedClassesAUniformRank(): void
    {
        // Two completely isolated classes (no dependencies between them)
        // Each depends only on vendor classes
        $deps = [
            $this->dep('App\\A', 'Vendor\\X'),
            $this->dep('App\\B', 'Vendor\\Y'),
        ];

        $graph = $this->graph($deps);
        $repository = new InMemoryMetricRepository($this->collector->getMetricDefinitions());
        $this->registerClass($repository, 'App\\A');
        $this->registerClass($repository, 'App\\B');

        $this->collector->calculate($graph, $repository);

        $rankA = (float) $this->logicalMetrics($repository, SymbolPath::forClass('App', 'A'))->get('coupling.class-rank');
        $rankB = (float) $this->logicalMetrics($repository, SymbolPath::forClass('App', 'B'))->get('coupling.class-rank');

        // Both should have equal rank (isolated nodes get (1-d)/N from teleportation + dangling)
        self::assertEqualsWithDelta($rankA, $rankB, 0.001);

        // For isolated classes: rank = 1/N (dangling nodes distribute evenly)
        self::assertEqualsWithDelta(0.5, $rankA, 0.001);
    }

    #[Test]
    public function itConvergesRanksThatSumToApproximatelyOne(): void
    {
        // Create a non-trivial graph
        $deps = [
            $this->dep('App\\A', 'App\\B'),
            $this->dep('App\\A', 'App\\C'),
            $this->dep('App\\B', 'App\\C'),
            $this->dep('App\\C', 'App\\A'),
        ];

        $graph = $this->graph($deps);
        $repository = new InMemoryMetricRepository($this->collector->getMetricDefinitions());
        $this->registerClass($repository, 'App\\A');
        $this->registerClass($repository, 'App\\B');
        $this->registerClass($repository, 'App\\C');

        $this->collector->calculate($graph, $repository);

        $rankA = (float) $this->logicalMetrics($repository, SymbolPath::forClass('App', 'A'))->get('coupling.class-rank');
        $rankB = (float) $this->logicalMetrics($repository, SymbolPath::forClass('App', 'B'))->get('coupling.class-rank');
        $rankC = (float) $this->logicalMetrics($repository, SymbolPath::forClass('App', 'C'))->get('coupling.class-rank');

        // PageRank scores should sum to approximately 1.0
        self::assertEqualsWithDelta(1.0, $rankA + $rankB + $rankC, 0.01);
    }

    #[Test]
    public function itDoesNotCreateSymbolsForExternalClasses(): void
    {
        $deps = [
            $this->dep('App\\A', 'Vendor\\External'),
            $this->dep('App\\B', 'App\\A'),
        ];

        $graph = $this->graph($deps);
        $repository = new InMemoryMetricRepository($this->collector->getMetricDefinitions());
        $this->registerClass($repository, 'App\\A');
        $this->registerClass($repository, 'App\\B');

        $this->collector->calculate($graph, $repository);

        $vendorPath = SymbolPath::forClass('Vendor', 'External');
        self::assertFalse(
            $this->hasLogical($repository, $vendorPath),
            'Global collectors must not create symbols for external classes',
        );
    }

    #[Test]
    public function itGivesTheHubOfAStarTopologyTheHighestRank(): void
    {
        // Star topology: A, B, C, D all depend on Center
        $deps = [
            $this->dep('App\\A', 'App\\Center'),
            $this->dep('App\\B', 'App\\Center'),
            $this->dep('App\\C', 'App\\Center'),
            $this->dep('App\\D', 'App\\Center'),
        ];

        $graph = $this->graph($deps);
        $repository = new InMemoryMetricRepository($this->collector->getMetricDefinitions());
        $this->registerClass($repository, 'App\\A');
        $this->registerClass($repository, 'App\\B');
        $this->registerClass($repository, 'App\\C');
        $this->registerClass($repository, 'App\\D');
        $this->registerClass($repository, 'App\\Center');

        $this->collector->calculate($graph, $repository);

        $rankCenter = (float) $this->logicalMetrics($repository, SymbolPath::forClass('App', 'Center'))->get('coupling.class-rank');
        $rankA = (float) $this->logicalMetrics($repository, SymbolPath::forClass('App', 'A'))->get('coupling.class-rank');

        // Center should have the highest rank by far
        self::assertGreaterThan($rankA, $rankCenter);
    }

    #[Test]
    public function itPublishesUniformShareSeparatelyFromTheAcademicProbability(): void
    {
        $repository = new InMemoryMetricRepository($this->collector->getMetricDefinitions());
        $this->registerClass($repository, 'App\A');
        $this->registerClass($repository, 'App\B');
        $this->registerClass($repository, 'App\Hub');
        $graph = $this->graph([$this->dep('App\A', 'App\Hub'), $this->dep('App\B', 'App\Hub')], [
            new LogicalClassPath(SymbolPath::forClass('App', 'A')), new LogicalClassPath(SymbolPath::forClass('App', 'B')), new LogicalClassPath(SymbolPath::forClass('App', 'Hub')),
        ]);
        $this->collector->calculate($graph, $repository);
        $probabilitySum = $shareSum = 0.0;
        foreach (['A', 'B', 'Hub'] as $name) {
            $metrics = $this->logicalMetrics($repository, SymbolPath::forClass('App', $name));
            $raw = $metrics->require('coupling.class-rank');
            $share = $metrics->require('coupling.class-rank-share');
            self::assertEqualsWithDelta($raw * 3, $share, 1e-12);
            $probabilitySum += $raw;
            $shareSum += $share;
        }
        self::assertEqualsWithDelta(1.0, $probabilitySum, 1e-6);
        self::assertEqualsWithDelta(3.0, $shareSum, 1e-6);
    }

    #[Test]
    public function itKeepsDanglingMassAndShareWhenDocumentationAddsAReverseLink(): void
    {
        $link = $this->dep('App\A', 'App\B');
        $reverse = $this->dep('App\B', 'App\A', DependencyType::Docblock);
        $external = $this->dep('App\B', 'Vendor\Only', DependencyType::Docblock);
        $snapshots = [];
        foreach ([[$link], [$reverse, $link, $reverse, $external]] as $events) {
            $graph = (new DependencyGraphBuilder(new UnplacedExternalClassSpelling()))->build($events, [
                ClassLikeDeclaration::of($link->source, ClassType::Class_, false, false),
                ClassLikeDeclaration::of($reverse->source, ClassType::Class_, false, false),
            ])->graph;
            $repository = new InMemoryMetricRepository($this->collector->getMetricDefinitions());
            $this->registerClass($repository, 'App\A');
            $this->registerClass($repository, 'App\B');
            $this->collector->calculate($graph, $repository);
            $snapshots[] = [
                $this->logicalMetrics($repository, $link->sourceLogical())->all(),
                $this->logicalMetrics($repository, $reverse->sourceLogical())->all(),
            ];
            self::assertFalse($this->hasLogical($repository, $external->targetLogical()));
        }
        self::assertGreaterThan(0.5, $snapshots[0][1]['coupling.class-rank']);
        self::assertGreaterThan(1.0, $snapshots[0][1]['coupling.class-rank-share']);
        self::assertSame($snapshots[0], $snapshots[1]);
    }

    private function dep(string $source, string $target, DependencyType $type = DependencyType::New_): Dependency
    {
        return Dependency::ofKind(
            DeclarationPath::of(SymbolPath::fromClassFqn($source), RelativePath::fromString('test.php'), DeclarationOrdinal::fromRank(0)),
            new LogicalClassPath(SymbolPath::fromClassFqn($target)),
            $type,
            new Location(RelativePath::fromString('test.php'), 1),
        );
    }

    /**
     * @param list<Dependency> $dependencies
     * @param list<LogicalClassPath> $universe
     */
    private function graph(array $dependencies, array $universe = []): DependencyGraphInterface
    {
        if ($universe === []) {
            $universe = array_map(
                static fn(Dependency $dependency): LogicalClassPath => new LogicalClassPath($dependency->sourceLogical()),
                $dependencies,
            );
        }

        return $this->graphBuilder->build($dependencies, array_map(
            static fn(LogicalClassPath $logical): ClassLikeDeclaration => ClassLikeDeclaration::of(
                DeclarationPath::of($logical->symbolPath, RelativePath::fromString('test.php'), DeclarationOrdinal::fromRank(0)),
                ClassType::Class_,
                false,
                false,
            ),
            $universe,
        ))->graph;
    }

    private function registerClass(InMemoryMetricRepository $repository, string $fqn): void
    {
        $repository->addSubject(MetricSubject::declaration(DeclarationPath::of(
            SymbolPath::fromClassFqn($fqn),
            RelativePath::fromString('test.php'),
            DeclarationOrdinal::fromRank(0),
        )), new MetricBag(), RelativePath::fromString('test.php'), 1);
    }
    private function logicalMetrics(InMemoryMetricRepository $repository, SymbolPath $path): MetricBag
    {
        return $repository->getSubject(MetricSubject::logicalClass(new LogicalClassPath($path)));
    }

    private function hasLogical(InMemoryMetricRepository $repository, SymbolPath $path): bool
    {
        return $repository->hasSubject(MetricSubject::logicalClass(new LogicalClassPath($path)));
    }

}
