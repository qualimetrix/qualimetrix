<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Architecture\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricRepositoryInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Repository\InMemoryMetricRepository;
use Qualimetrix\Analysis\Finding\Contract\Location;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Finding\Population\PopulationSession;
use Qualimetrix\Analysis\Policy\Architecture\Allow\AllowListEntry;
use Qualimetrix\Analysis\Policy\Architecture\Allow\AllowTarget;
use Qualimetrix\Analysis\Policy\Architecture\Allow\LayerSelector;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\ClassContextFactory;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ExcludeSpec;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerDefinition;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerPolicy;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerRegistry;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MembershipSpec;
use Qualimetrix\Analysis\Policy\Architecture\Observation\ClassEvidenceTally;
use Qualimetrix\Analysis\Policy\Architecture\Observation\ClassEvidenceWalk;
use Qualimetrix\Analysis\Policy\Architecture\Observation\EdgeEvidenceTally;
use Qualimetrix\Analysis\Policy\Architecture\Observation\EdgeEvidenceWalk;
use Qualimetrix\Analysis\Policy\Architecture\UnassignedClass\UnassignedClassOptions;
use Qualimetrix\Analysis\Policy\Architecture\View\CoverageMode;
use Qualimetrix\Analysis\Policy\Architecture\View\NamedView;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewDefinition;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewSet;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\LogicalClassPath;
use Qualimetrix\Core\Symbol\MetricSubject;
use Qualimetrix\Core\Symbol\SymbolPath;

#[CoversClass(ClassEvidenceWalk::class)]
#[CoversClass(ClassEvidenceTally::class)]
#[CoversClass(EdgeEvidenceWalk::class)]
#[CoversClass(EdgeEvidenceTally::class)]
final class EvidenceWalkTest extends TestCase
{
    #[Test]
    public function itCapturesTheLogicalRosterOnceIncludingUncoveredAndUncertainAssignments(): void
    {
        $edge = self::edge('Vendor\\Middle', DependencyType::Extends);
        $repo = new InMemoryMetricRepository();
        foreach (['First.php', 'Second.php'] as $name) {
            $file = RelativePath::fromString($name);
            $path = DeclarationPath::of($edge->sourceLogical(), $file, DeclarationOrdinal::fromRank(0));
            $repo->addSubject(MetricSubject::declaration($path), new MetricBag(), $file, 1);
        }
        $metrics = $this->createMock(MetricRepositoryInterface::class);
        $metrics->expects(self::once())->method('allLogicalClasses')->willReturn($repo->allLogicalClasses());
        $graph = self::createStub(DependencyGraphInterface::class);
        $graph->method('getAllDependencies')->willReturn([$edge]);
        $graph->method('getDeclarationDependencies')->willReturn([$edge]);
        $contexts = new ClassContextFactory();
        $contexts->bindGraph($graph, [$edge->sourceLogical()]);
        $unknown = new LayerDefinition('early', new MembershipSpec(extends: ['Vendor\\Base']));
        $certain = new LayerDefinition('app', new MembershipSpec(['App\\**']));
        $doubted = new LayerDefinition('app', new MembershipSpec(['App\\**'], exclude: new ExcludeSpec(extends: ['Vendor\\Base'])));
        $views = [];
        foreach (['owner' => [$certain], 'earlier' => [$unknown, $certain], 'exclude' => [$doubted], 'gap' => [$unknown]] as $name => $layers) {
            $views[] = new ViewDefinition(new LayerRegistry($layers, $contexts), new LayerPolicy([]), CoverageMode::Ignore, named: new NamedView($name));
        }

        $walk = new ClassEvidenceWalk(new ViewSet($views), new AnalysisContext($metrics, $graph), new UnassignedClassOptions());
        $result = $walk->collect();
        self::assertSame(['owner', 'earlier', 'exclude', 'gap'], array_keys($result));
        $key = $edge->sourceLogical()->toCanonical();
        self::assertCount(1, $result['owner']->assignments);
        self::assertSame(['app' => 1], $result['owner']->assignedHits);
        self::assertSame([$key => ['display' => 'App\\Client', 'layer' => 'app', 'uncertain' => false]], $result['owner']->assignments);
        foreach (['earlier', 'exclude'] as $name) {
            self::assertSame([$key => ['display' => 'App\\Client', 'layer' => 'app', 'uncertain' => true]], $result[$name]->assignments);
        }
        self::assertSame([$key => true], $result['exclude']->symbolSets['unanswered']['app']);
        self::assertSame([], $result['owner']->symbolSets['unanswered']['app']);
        self::assertSame([$key => 'App\\Client'], $result['exclude']->doubtedClasses);
        self::assertSame([$key => 'App\\Client'], $result['gap']->undecidableClasses);
        self::assertSame([], $result['owner']->doubtedClasses);
        self::assertSame([], $result['gap']->uncoveredClasses);
        self::assertSame([$key => ['display' => 'App\\Client', 'layer' => null, 'uncertain' => true]], $result['gap']->assignments);

        $session = new PopulationSession(static fn(string $producer): bool => $producer === 'architecture.group-cycle');
        $context = new AnalysisContext($repo, $graph, populationSession: $session);
        (new EdgeEvidenceWalk(new ViewSet($views), $context))->collect();
        $absences = $session->freeze()->abstentions();
        self::assertCount(2, $absences);
        self::assertSame(['assignments-certain' => 2, 'target-assigned' => 2], array_column($absences, 'count', 'gate'));
        self::assertSame(['assignments-certain' => true, 'target-assigned' => false], array_column($absences, 'dataGap', 'gate'));
    }

    #[Test]
    public function itJudgesOnlyAcyclicViewsAndOnlyWhenTheProducerRuns(): void
    {
        $enabled = self::views()->get('roles');
        $disabled = new ViewDefinition($enabled->registry(), $enabled->policy(), CoverageMode::Ignore, named: new NamedView('off', acyclic: false));
        $proven = new ViewDefinition($enabled->registry(), new LayerPolicy([], provenAcyclic: true), CoverageMode::Ignore);
        $graph = self::createStub(DependencyGraphInterface::class);
        $graph->method('getAllDependencies')->willReturn([self::edge('Lib\\Api')]);
        foreach ([[[$disabled], true, 0], [[$proven], true, 0], [[$enabled, $disabled, $proven], true, 1], [[$enabled], false, 0]] as [$views, $publish, $expected]) {
            foreach ([null, $graph] as $input) {
                $session = new PopulationSession(static fn(string $producer): bool => $producer === 'architecture.group-cycle');
                $context = new AnalysisContext(new InMemoryMetricRepository(), $input, populationSession: $session);
                (new EdgeEvidenceWalk(new ViewSet($views), $context, $publish ? ['architecture.group-cycle'] : []))->collect();
                $population = $session->freeze();
                self::assertSame($input === null ? 0 : $expected, $population->judgedCount());
                self::assertCount($input === null ? $expected : 0, $population->abstentions());
            }
        }
    }

    #[Test]
    public function itRestrictsSharedEvidenceToTheExecutingProducerEvenWithAllChannelsPublished(): void
    {
        $graph = self::createStub(DependencyGraphInterface::class);
        $graph->method('getAllDependencies')->willReturn([self::edge('Lib\\Hidden'), self::edge('Lib\\Api', DependencyType::StaticCall)]);
        foreach (['layer-violation', 'internal-access', 'group-cycle', 'layer-declaration'] as $name) {
            $producer = 'architecture.' . $name;
            $session = new PopulationSession(static fn(): bool => true, $producer);
            $context = new AnalysisContext(new InMemoryMetricRepository(), $graph, populationSession: $session);
            $result = (new EdgeEvidenceWalk(new ViewSet([self::views()->get('roles')]), $context))->collect()['roles'];
            self::assertSame(['app' => 2, 'lib' => 2], $result->assignedHits);
            self::assertCount($name === 'layer-violation' ? 1 : 0, $result->edges['forbidden']);
            self::assertCount($name === 'internal-access' ? 1 : 0, $result->edges['internal']);
            self::assertSame($name === 'layer-declaration', $result->cycles === null);
            self::assertSame($name === 'layer-declaration' ? [] : [$producer => 2], array_column($session->freeze()->judgedCounts(), 'count', 'producer'));
        }
    }

    #[Test]
    public function itWalksOnceAndKeepsEachPhysicalEdgeInOnlyItsApplicableListPerView(): void
    {
        $internal = self::edge('Lib\\Hidden');
        $wrongKind = self::edge('Lib\\Hidden', DependencyType::StaticCall);
        $public = self::edge('Lib\\Api');
        $unknown = self::edge('Vendor\\Other');
        $graph = $this->createMock(DependencyGraphInterface::class);
        $graph->expects(self::once())->method('getAllDependencies')->willReturn([
            $internal, $wrongKind, $public, $internal, self::edge('App\\Peer'), $unknown,
        ]);
        $session = new PopulationSession(static fn(): bool => true);
        $context = new AnalysisContext(new InMemoryMetricRepository(), $graph, populationSession: $session);
        $result = (new EdgeEvidenceWalk(self::views(), $context))->collect();

        self::assertSame(['roles', 'contexts'], array_keys($result));
        self::assertSame([$internal, $internal], array_column($result['roles']->edges['internal'], 'dependency'));
        self::assertSame([$wrongKind], array_column($result['roles']->edges['forbidden'], 'dependency'));
        self::assertSame([], $result['contexts']->edges['internal']);
        self::assertSame([$internal, $wrongKind, $public, $internal], array_column($result['contexts']->edges['forbidden'], 'dependency'));
        self::assertSame(['app' => 7, 'lib' => 4], $result['roles']->assignedHits);
        self::assertSame(1, $result['roles']->coverageState['targetEdges']);
        $population = $session->freeze();
        self::assertSame(['architecture.group-cycle' => 10, 'architecture.internal-access' => 10, 'architecture.layer-violation' => 10], array_column($population->judgedCounts(), 'count', 'producer'));
        self::assertCount(3, $population->abstentions());
        foreach ($population->abstentions() as $absence) {
            self::assertSame('target-assigned', $absence->gate);
            self::assertSame(2, $absence->count);
            self::assertSame(['contexts', 'roles'], array_map(static fn(string $id): string => json_decode($id, true, flags: \JSON_THROW_ON_ERROR)[0], $absence->examples));
        }
    }

    #[Test]
    public function itKeepsDistinctMembershipSetsPerViewWhileCountingRepeatedEndpoints(): void
    {
        $hidden = self::edge('Lib\\Hidden');
        $api = self::edge('Lib\\Api');
        $graph = self::createStub(DependencyGraphInterface::class);
        $graph->method('getAllDependencies')->willReturn([$hidden, $api, $hidden]);
        $context = new AnalysisContext(new InMemoryMetricRepository(), $graph);
        $views = [];
        foreach (['all' => null, 'public' => new ExcludeSpec(suffix: ['Hidden'])] as $name => $exclude) {
            $layer = new LayerDefinition('shared', new MembershipSpec(['**'], exclude: $exclude));
            $views[] = new ViewDefinition(new LayerRegistry([$layer]), new LayerPolicy([]), CoverageMode::Ignore, named: new NamedView($name));
        }

        $result = (new EdgeEvidenceWalk(new ViewSet($views), $context))->collect();
        $client = $hidden->sourceLogical()->toCanonical();
        $internal = $hidden->targetLogical()->toCanonical();
        $external = $api->targetLogical()->toCanonical();
        self::assertSame(['shared' => 6], $result['all']->assignedHits);
        self::assertSame(['shared' => 4], $result['public']->assignedHits);
        self::assertSame([$client => true, $internal => true, $external => true], $result['all']->symbolSets['matched']['shared']);
        self::assertSame([$client => true, $external => true], $result['public']->symbolSets['matched']['shared']);
        self::assertSame([], $result['all']->symbolSets['excluded']);
        self::assertSame([$internal => true], $result['public']->symbolSets['excluded']['shared']);
        self::assertSame(2, $result['public']->coverageState['targetEdges']);
    }

    #[Test]
    public function itCountsEachEndOfRepeatedSelfEdgesEvenWithoutAnAssignment(): void
    {
        $edge = self::edge('App\\Client');
        $graph = self::createStub(DependencyGraphInterface::class);
        $graph->method('getAllDependencies')->willReturn([$edge, $edge]);
        $views = [];
        foreach (['assigned' => 'App\\**', 'missing' => 'Lib\\**'] as $name => $pattern) {
            $layer = new LayerDefinition('shared', new MembershipSpec([$pattern]));
            $views[] = new ViewDefinition(new LayerRegistry([$layer]), new LayerPolicy([]), CoverageMode::Ignore, named: new NamedView($name));
        }

        $result = (new EdgeEvidenceWalk(new ViewSet($views), new AnalysisContext(new InMemoryMetricRepository(), $graph)))->collect();
        $client = $edge->sourceLogical()->toCanonical();
        self::assertSame(['shared' => 4], $result['assigned']->assignedHits);
        self::assertSame([$client => true], $result['assigned']->symbolSets['matched']['shared']);
        self::assertSame([], $result['missing']->assignedHits);
        self::assertSame(2, $result['missing']->coverageState['sourceEdges']);
        self::assertSame(2, $result['missing']->coverageState['targetEdges']);
        self::assertSame([$client => 'App\\Client'], $result['missing']->coverageState['classes']);
    }

    #[Test]
    public function itReevaluatesAnUncertainOwnerWhenTheRegistryIsRebound(): void
    {
        $edge = self::edge('Vendor\\Middle', DependencyType::Extends);
        $graph = self::createStub(DependencyGraphInterface::class);
        $graph->method('getAllDependencies')->willReturn([$edge, $edge]);
        $graph->method('getDeclarationDependencies')->willReturn([$edge]);
        $registry = new LayerRegistry([
            new LayerDefinition('first', new MembershipSpec(['App\\**'], exclude: new ExcludeSpec(extends: ['Vendor\\Base']))),
            new LayerDefinition('second', new MembershipSpec(['App\\**'])),
        ]);
        $view = new ViewDefinition($registry, new LayerPolicy([]), CoverageMode::Ignore, named: new NamedView('roles'));
        $walk = new EdgeEvidenceWalk(new ViewSet([$view]), new AnalysisContext(new InMemoryMetricRepository(), $graph));
        $client = $edge->sourceLogical()->toCanonical();
        $registry->bindGraph($graph, [$edge->sourceLogical()]);
        $unknown = $walk->collect()['roles'];
        self::assertSame(['first' => 2], $unknown->assignedHits);
        self::assertSame([$client => true], $unknown->symbolSets['ownsIfExcluded']['second']);
        self::assertSame([$client => 'App\\Client'], $unknown->coverageState['doubted']);

        $registry->bindGraph($graph, [$edge->sourceLogical(), $edge->targetLogical()]);
        $known = $walk->collect()['roles'];
        self::assertSame(['first' => 2], $known->assignedHits);
        self::assertSame([], $known->symbolSets['ownsIfExcluded']);
        self::assertSame([], $known->coverageState['doubted']);
    }

    #[Test]
    public function itUsesTheMembershipSpellingForExposureEvenWhenOnlyInternalAccessIsPublished(): void
    {
        $graph = self::createStub(DependencyGraphInterface::class);
        $graph->method('getAllDependencies')->willReturn([self::edge('lib\\api'), self::edge('Lib\\Hidden')]);
        $view = self::views()->get('roles');
        $view->registry()->contextFactory->bindGraph($graph, [SymbolPath::forClass('Lib', 'Api')]);
        $session = new PopulationSession(static fn(string $producer): bool => $producer === 'architecture.internal-access');
        $context = new AnalysisContext(new InMemoryMetricRepository(), $graph, populationSession: $session);
        $result = (new EdgeEvidenceWalk(new ViewSet([$view]), $context))->collect()['roles'];

        self::assertSame(['app' => 2, 'lib' => 2], $result->assignedHits);
        self::assertCount(1, $result->edges['internal']);
        self::assertSame('Lib\\Hidden', $result->edges['internal'][0]->dependency->targetLogical()->toString());
        self::assertSame(['architecture.internal-access' => 2], array_column($session->freeze()->judgedCounts(), 'count', 'producer'));
    }

    #[Test]
    public function itAbstainsOncePerProducerForMissingGraphAndNeverForKnownEmptyGraph(): void
    {
        $graph = self::createStub(DependencyGraphInterface::class);
        $graph->method('getAllDependencies')->willReturn([]);
        foreach ([null, $graph] as $input) {
            $session = new PopulationSession(static fn(): bool => true);
            $context = new AnalysisContext(new InMemoryMetricRepository(), $input, populationSession: $session);
            $result = (new EdgeEvidenceWalk(self::views(), $context))->collect();
            self::assertSame(['roles', 'contexts'], array_keys($result));
            $population = $session->freeze();
            self::assertSame(0, $population->judgedCount());
            self::assertSame($input === null ? ['architecture.group-cycle' => 1, 'architecture.internal-access' => 1, 'architecture.layer-violation' => 1] : [], array_column($population->abstentions(), 'count', 'producer'));
        }
    }

    private static function views(): ViewSet
    {
        $layers = [
            new LayerDefinition('app', new MembershipSpec(['App\\**']), exposedPatterns: []),
            new LayerDefinition('lib', new MembershipSpec(['Lib\\**']), exposedPatterns: ['Lib\\Api']),
        ];
        $allow = new LayerPolicy([new AllowListEntry(LayerSelector::exact('app'), [
            new AllowTarget(LayerSelector::exact('lib'), [DependencyType::New_]),
        ])]);

        return new ViewSet([
            new ViewDefinition(new LayerRegistry($layers), $allow, CoverageMode::Ignore, named: new NamedView('roles')),
            new ViewDefinition(new LayerRegistry($layers), new LayerPolicy([]), CoverageMode::Ignore, named: new NamedView('contexts')),
        ]);
    }

    private static function edge(string $target, DependencyType $type = DependencyType::New_): Dependency
    {
        $file = RelativePath::fromString('Client.php');

        return Dependency::ofKind(
            DeclarationPath::of(SymbolPath::forClass('App', 'Client'), $file, DeclarationOrdinal::fromRank(0)),
            new LogicalClassPath(SymbolPath::fromClassFqn($target)),
            $type,
            new Location($file, 4),
        );
    }
}
