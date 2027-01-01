<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Architecture\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Evidence\Measurement\Repository\InMemoryMetricRepository;
use Qualimetrix\Analysis\Finding\Contract\Location;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ProjectScopeJudgement;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\RemovedCodeNamespaces;
use Qualimetrix\Analysis\Finding\Contract\ResolvedRuleOptions;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Finding\Population\PopulationSession;
use Qualimetrix\Analysis\Policy\Architecture\ArchitecturePolicy;
use Qualimetrix\Analysis\Policy\Architecture\Configuration\ArchitectureConfigurationFactory;
use Qualimetrix\Analysis\Policy\Architecture\Contract\DirectionScopeEvidence;
use Qualimetrix\Analysis\Policy\Architecture\Contract\RequiredRootEvidence;
use Qualimetrix\Analysis\Policy\Architecture\DirectionUse\DirectionAnswer;
use Qualimetrix\Analysis\Policy\Architecture\DirectionUse\DirectionObligations;
use Qualimetrix\Analysis\Policy\Architecture\DirectionUse\DirectionUseOptions;
use Qualimetrix\Analysis\Policy\Architecture\DirectionUse\DirectionUseRule;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentWork;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerDefinition;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MembershipSpec;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MembershipWork;
use Qualimetrix\Analysis\Policy\Architecture\Observation\DirectionUse\DirectionPopulation;
use Qualimetrix\Analysis\Policy\Architecture\Observation\DirectionUse\DirectionWalk;
use Qualimetrix\Analysis\Policy\Architecture\Observation\DirectionUse\DirectionWitness;
use Qualimetrix\Analysis\Policy\Architecture\Observation\EdgeEvidenceWalk;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\ClassType;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\LogicalClassPath;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Tests\Analysis\Evidence\CircularDependency\Support\AdjacencyGraphBuilder;
use Qualimetrix\Tests\Analysis\Finding\Support\ResolvedOptionsFixture;
use Qualimetrix\Tests\Analysis\Policy\Architecture\Support\ArchitectureDocument;

#[CoversClass(DirectionWalk::class)]
final class DirectionWalkTest extends TestCase
{
    private const array POLICY = [
        'layers' => [['name' => 'client', 'patterns' => ['Client']], ['name' => 'api', 'patterns' => ['Api']]],
        'allow' => ['client' => ['api']],
        'required_roots' => ['src' => ['client']],
        'require_use' => [
            'directions' => [['from' => 'client', 'to' => 'api', 'roots' => ['src']]],
            'reserves' => [['category' => 'directions', 'from' => 'client', 'to' => 'api', 'reason' => 'Release']],
        ],
    ];

    #[Test]
    public function itCannotDischargeADisplacedProjectReserveWithAnInvocationLocalAnswer(): void
    {
        $section = self::POLICY;
        $project = ArchitectureDocument::file($section)->get('architecture');
        $unchanged = DirectionObligations::resolve($project, ArchitectureDocument::file($section)->get('architecture'), null);
        self::assertCount(1, $unchanged);
        self::assertFalse($unchanged[0]->local);
        self::assertNull($unchanged[0]->overrideReason);
        unset($section['require_use']['reserves']);
        $local = ArchitectureDocument::file($section)->get('architecture');
        $items = DirectionObligations::resolve($project, $local, null);
        self::assertSame([false, true], array_column($items, 'local'));
        self::assertSame($unchanged[0]->key, $items[0]->key);
        self::assertSame('local:' . $items[0]->key, $items[1]->key);
        self::assertNotNull($items[0]->overrideReason);
        self::assertNull($items[1]->overrideReason);
        self::assertSame([false], array_column(DirectionObligations::resolve($project, null, null), 'local'));
        self::assertSame([true], array_column(DirectionObligations::resolve(null, $local, null), 'local'));
    }

    #[Test]
    public function itKeepsTheCompletedNegativeVerdictWhenTheNextViewCannotFinish(): void
    {
        $policy = self::POLICY;
        unset($policy['require_use']['reserves']);
        $policy['allow']['client'] = [['target' => 'api', 'relations' => ['property_type']]];
        $section = ['views' => ['first' => $policy, 'second' => $policy]];
        $budget = new AssignmentWork(10_000, 1_000_000);
        $this->walk(['Reader'], section: $section, budget: $budget);
        $question = $this->walk(['Reader'], entries: 10_000 - $budget->entries - 1, section: $section);
        $this->assertPublished($section, [$question], ['unused']);
    }

    #[Test]
    public function itKeepsOnlyProvenPairsWhenPopulationStopsInsideOneView(): void
    {
        $policy = self::POLICY;
        $policy['layers'][] = ['name' => 'other', 'patterns' => ['Other']];
        $policy['required_roots']['src'][] = 'other';
        $policy['allow']['other'] = $policy['allow']['client'] = [['target' => 'api', 'relations' => ['property_type']]];
        $policy['require_use']['directions'][] = ['from' => 'other', 'to' => 'api', 'roots' => ['src']];
        $policy['require_use']['reserves'][0]['from'] = 'other';
        $section = ['views' => ['first' => $policy]];
        foreach ([['B', 'Other\\Z'], ['Other\\Z', 'B']] as $index => $names) {
            $budget = new AssignmentWork(10_000, 1_000_000);
            $this->walk($names, section: $section, budget: $budget);
            $this->walk($names, entries: 10_000 - $budget->entries - 1, section: $section, questions: $questions);
            $this->assertPublished($section, $questions, $index === 0 ? ['unused', 'unknown'] : ['unknown', 'exempt']);
        }
    }

    /**
     * @param array<string,mixed> $section
     * @param list<DirectionWitness> $questions
     * @param list<string> $expected
     */
    private function assertPublished(array $section, array $questions, array $expected, bool $staleReserve = false): void
    {
        $document = ArchitectureDocument::file($section)->get('architecture');
        $options = DirectionUseOptions::fromDocument(ResolvedOptionsFixture::values(DirectionUseOptions::class, []), $document, $document);
        $owner = DirectionUseRule::NAME;
        $seed = (new ResolvedRuleOptions([$owner => $options], []))->policySeed(static fn() => null);
        self::assertNotNull($seed);
        $session = new PopulationSession(static fn(): bool => true);
        $session->trackPolicy($seed, static fn(): bool => true);
        $ledger = $session->policy;
        self::assertNotNull($ledger);
        $ledger->enterValidator($owner, [$owner]);
        $context = new AnalysisContext(new InMemoryMetricRepository(), populationSession: $session);
        $breaches = [];
        foreach ($questions as $question) {
            $key = DirectionObligations::key('first', $question->selection);
            array_push($breaches, ...(new DirectionAnswer('first', $question))->publish($context, $key, []));
        }
        self::assertSame($staleReserve || \in_array('unused', $expected, true) ? [$owner] : [], array_column($breaches, 'ruleName'));
        $ledger->verifyValidator($breaches);
        $answers = $ledger->freeze()->answers;
        self::assertSame($expected, array_column(array_merge(...array_column($answers, 'evidence')), 'status'));
    }

    #[Test]
    public function itPaysForRepeatedEndpointLookupsWithoutRebuildingTheirKeys(): void
    {
        $name = 'Reader' . str_repeat('x', 100);
        $answer = $this->walk(array_fill(0, 100, $name), bytes: 80_000);
        self::assertTrue($answer->used);
        self::assertFalse($answer->partialRanking);
        self::assertSame(1, $answer->site()['line'] ?? null);
    }

    #[Test]
    #[TestWith(['entries'])]
    #[TestWith(['bytes'])]
    public function itKeepsTheReserveBreachWhenOnlyTheReportKeyExceedsTheAllowance(string $dimension): void
    {
        $section = ['views' => ['first' => self::POLICY]];
        $probe = fn(int $limit): DirectionWitness => $this->walk(['Reader'], section: $section, budget: new AssignmentWork(
            $dimension === 'entries' ? $limit : 10_000,
            $dimension === 'bytes' ? $limit : 10_000,
        ));
        $low = 1;
        $high = 10_000;
        while ($low < $high) {
            $mid = intdiv($low + $high, 2);
            if ($probe($mid)->site() === null) {
                $low = $mid + 1;
            } else {
                $high = $mid;
            }
        }
        $short = $probe($low - 1);
        self::assertNull($short->site());
        $this->assertPublished($section, [$short], ['unknown'], staleReserve: true);
        $early = $probe(1);
        $this->assertPublished($section, [$early], ['unknown']);
    }

    #[Test]
    public function itLooksUpRepeatedSourcesInSharedFilesWithoutRescanningEarlierClasses(): void
    {
        $policy = self::POLICY;
        $policy['layers'][] = ['name' => 'other', 'patterns' => ['Other']];
        $policy['allow']['other'] = ['api'];
        $policy['required_roots']['src'][] = 'other';
        $policy['require_use']['directions'][] = ['from' => 'other', 'to' => 'api', 'roots' => ['src']];
        $policy['require_use']['reserves'][0]['from'] = 'other';
        $section = ['views' => ['first' => $policy]];
        $others = array_map(static fn(int $i): string => "C$i", range(1, 200));
        $hot = array_fill(0, 1000, 'Uses');
        foreach ([[...$others, ...$hot], [...$hot, ...$others]] as $order) {
            $this->walk([...$order, 'Other\\Late'], entries: 100_000, section: $section, fixedFile: 'src/Group.php', questions: $questions);
            $this->assertPublished($section, $questions, ['witnessed', 'witnessed'], staleReserve: true);
        }
    }

    #[Test]
    public function itIndexesSingleClassFilesWithinThePlacementAllowanceAndChecksSharedFilesExactly(): void
    {
        $bodies = [];
        $verified = [];
        for ($i = 0; $i < 2048; ++$i) {
            $file = "src/C$i.php";
            $verified[$file] = true;
            $bodies[] = self::body("Client\\C$i", $file);
        }
        $bodies[] = self::body('Other\\C0', 'src/C0.php');
        $repeat = DeclarationPath::of(SymbolPath::fromClassFqn('Client\\C0'), RelativePath::fromString('src/C0.php'), DeclarationOrdinal::fromRank(1));
        $bodies[] = ClassLikeDeclaration::of($repeat, ClassType::Class_, false, false);
        $graph = AdjacencyGraphBuilder::builder()->build([], $bodies)->graph;
        $evidence = new RequiredRootEvidence(['src' => true], [], [], directionScope: new DirectionScopeEvidence(null, $verified, []));
        $scope = new ProjectScopeJudgement(removedCode: RemovedCodeNamespaces::none(), projectSources: ['changed' => false, 'covered' => true]);
        $work = new AssignmentWork(100_000, 10_000_000);
        $before = memory_get_usage();
        $population = new DirectionPopulation($graph, $evidence, $scope, $work, true);
        self::assertLessThan(2_097_152, memory_get_usage() - $before);
        $name = SymbolPath::fromClassFqn('Other\\C0');
        self::assertSame($bodies[2048], $population->declaration('src/C0.php', $name, 0));
        self::assertNull($population->declaration('src/C0.php', SymbolPath::fromClassFqn('Other\\c0'), 0));
        self::assertNull($population->declaration('src/C0.php', $name, 1));
        self::assertNull($population->declaration('src/C1.php', $name, 0));
        $client = SymbolPath::fromClassFqn('Client\\C0');
        self::assertSame($bodies[0], $population->declaration('src/C0.php', $client, 0));
        $second = $population->declaration('src/C0.php', $client, 1);
        self::assertNotNull($second);
        self::assertSame('declaration:class:Client\\C0@src/C0.php#1', $population->key($second));
    }

    #[Test]
    public function itIndexesLongDeclarationAndRankKeysOnceAtAFixedPath(): void
    {
        $spent = [];
        foreach (['Reader', 'Reader' . str_repeat('x', 10_000)] as $name) {
            foreach ([1, 1000] as $count) {
                $work = new AssignmentWork(100_000, 2_000_000);
                $result = $this->walk(array_fill(0, $count, $name), budget: $work, fixedFile: 'src/Reader.php');
                self::assertFalse($result->partialRanking);
                self::assertSame('declaration:class:Client\\' . $name . '@src/Reader.php', $result->site()['declaration'] ?? null);
                $spent[] = 2_000_000 - $work->bytes;
            }
        }
        self::assertGreaterThan($spent[0] + 10_000, $spent[2]);
        self::assertSame($spent[1] - $spent[0], $spent[3] - $spent[2]);
    }

    #[Test]
    public function itKeepsTheCompleteRankingWhenOnlyPopulationFinalizationRunsOutOfWork(): void
    {
        $budget = new AssignmentWork(10_000, 1_000_000);
        $full = $this->walk(['Reader'], budget: $budget);
        $short = $this->walk(['Reader'], entries: 10_000 - $budget->entries - 1);
        self::assertTrue($short->used);
        self::assertSame($full->site(), $short->site());
        self::assertFalse($short->partialRanking);
    }

    #[Test]
    public function itLeavesTheEntireSiteAllowanceAvailableToTheOnlyWitness(): void
    {
        $section = self::POLICY;
        $section['layers'][] = ['name' => 'idle', 'patterns' => ['Idle']];
        $section['allow']['client'][] = 'idle';
        $section['require_use']['directions'][] = ['from' => 'client', 'to' => 'idle', 'roots' => ['src']];
        $answer = $this->walk(['Reader'], siteBytes: 1200, section: $section);
        self::assertSame('src/Reader.php', $answer->site()['file'] ?? null);
        self::assertFalse($answer->partialRanking);
    }

    #[Test]
    public function itPaysForLiteralComparisonsWithoutRecompilingEachPatternForEachClass(): void
    {
        $pattern = 'Company\Modules\Orders\**';
        $layer = new LayerDefinition('orders', new MembershipSpec(patterns: [$pattern]));
        $budget = new AssignmentWork(1000, 1000 * 2 * \strlen($pattern));
        $scan = new MembershipWork($budget);
        for ($i = 0; $i < 1000; ++$i) {
            $scan->layer($layer);
        }
        self::assertSame(0, $budget->entries);
        self::assertSame(0, $budget->bytes);
        $regex = new AssignmentWork(1000, 1000);
        (new MembershipWork($regex))->layer(new LayerDefinition('other', new MembershipSpec(patterns: ['Company\*\Orders\**'])));
        self::assertLessThan(900, $regex->bytes);
    }

    #[Test]
    public function itChargesTheWidthOfReplayedPredicatesBeforeDecidingUse(): void
    {
        $narrow = $this->walk(['Missing', 'B'], entries: 500);
        self::assertTrue($narrow->used);
        $section = self::POLICY;
        array_unshift($section['layers'][0]['patterns'], ...array_map(static fn(int $i): string => 'Never' . $i, range(1, 1000)));
        $wide = $this->walk(['Missing', 'B'], entries: 500, section: $section);
        self::assertFalse($wide->used);
        self::assertNotNull($wide->uncertainty);
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function itRetainsTheSmallestFittingVerifiedSiteInEitherOrder(bool $reverse): void
    {
        $long = 'A' . str_repeat('x', 500);
        $names = [...array_fill(0, 40, 'Missing'), $long, 'Z', 'B'];
        $order = $reverse ? array_reverse($names) : $names;
        $full = $this->walk($order);
        self::assertSame("src/$long.php", $full->site()['file'] ?? null);
        self::assertFalse($full->partialRanking);
        $bounded = $this->walk($order, siteBytes: 1200);
        self::assertSame('src/B.php', $bounded->site()['file'] ?? null);
        self::assertTrue($bounded->partialRanking);
        $none = $this->walk($order, siteBytes: 1);
        self::assertTrue($none->used);
        self::assertNull($none->site());
        self::assertTrue($none->partialRanking);
    }

    #[Test]
    #[TestWith(['entries'])]
    #[TestWith(['bytes'])]
    public function itKeepsTheWitnessButWithholdsAbsenceAtOneUnitBelowTheLimit(string $dimension): void
    {
        $low = 1;
        $high = 1_000_000;
        while ($low < $high) {
            $mid = intdiv($low + $high, 2);
            $result = $this->walk(['B', 'Z'], ...[$dimension => $mid]);
            if ($result->used && !$result->partialRanking) {
                $high = $mid;
            } else {
                $low = $mid + 1;
            }
        }
        $exact = $this->walk(['B', 'Z'], ...[$dimension => $low]);
        self::assertTrue($exact->used);
        self::assertFalse($exact->partialRanking);
        $partial = $this->walk(['B', 'Z'], ...[$dimension => $low - 1]);
        self::assertTrue($partial->partialRanking);
        self::assertSame($exact->site(), $partial->site());
        self::assertNotNull($this->walk(['Missing'], ...[$dimension => 1])->uncertainty);
    }

    /**
     * @param list<string> $names
     * @param array<string,mixed> $section
     * @param list<DirectionWitness>|null $questions
     *
     * @param-out list<DirectionWitness> $questions
     */
    private function walk(
        array $names,
        int $entries = 1_000_000,
        int $bytes = 1_000_000,
        int $siteBytes = 8_388_608,
        array $section = self::POLICY,
        ?AssignmentWork $budget = null,
        ?string $fixedFile = null,
        ?array &$questions = null,
    ): DirectionWitness {
        $target = self::body('Api\\Service', 'lib/Service.php');
        $bodies = ['Service' => $target];
        $verified = ['lib/Service.php' => true];
        $edges = [];
        foreach ($names as $line => $name) {
            $file = $fixedFile ?? "src/$name.php";
            $body = $bodies[$name] ??= self::body(str_contains($name, '\\') ? $name : "Client\\$name", $file);
            if ($name !== 'Missing') {
                $verified[$file] = true;
            }
            $edges[] = Dependency::ofKind($body->declaration, new LogicalClassPath($target->declaration->logical), DependencyType::New_, new Location($body->declaration->file, $line + 1));
        }
        $graph = AdjacencyGraphBuilder::builder()->build($edges, array_values($bodies))->graph;
        $policy = new ArchitecturePolicy();
        $policy->replace((new ArchitectureConfigurationFactory())->fromResolved(ArchitectureDocument::file($section)));
        $policy->prepare($graph, array_values(array_map(static fn($body) => $body->logical->symbolPath, $bodies)));
        $views = $policy->getPreparedConfiguration();
        self::assertNotNull($views);
        $scope = new ProjectScopeJudgement(removedCode: RemovedCodeNamespaces::none(), projectSources: ['changed' => false, 'covered' => true]);
        $context = new AnalysisContext(new InMemoryMetricRepository(), $graph, projectScope: $scope);
        $evidence = new RequiredRootEvidence(['src' => true], [], [], directionScope: new DirectionScopeEvidence(null, $verified, []));
        $walk = new DirectionWalk($views);
        (new EdgeEvidenceWalk($views, $context, []))->collect($walk);
        $walk->collect($context, $evidence, $budget ?? new AssignmentWork($entries, $bytes), $siteBytes);
        $questions = array_values($walk->questions)[0];
        return $questions[0];
    }

    private static function body(string $name, string $file): ClassLikeDeclaration
    {
        $path = DeclarationPath::of(SymbolPath::fromClassFqn($name), RelativePath::fromString($file), DeclarationOrdinal::fromRank(0));
        return ClassLikeDeclaration::of($path, ClassType::Class_, false, false);
    }
}
