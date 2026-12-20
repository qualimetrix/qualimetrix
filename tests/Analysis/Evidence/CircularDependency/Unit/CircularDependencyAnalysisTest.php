<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Evidence\CircularDependency\Unit;

use ArrayObject;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\CircularDependency\CircularDependencyAnalysis;
use Qualimetrix\Analysis\Evidence\CircularDependency\CircularDependencyDetector;
use Qualimetrix\Analysis\Evidence\CircularDependency\CircularDependencyRule;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Evidence\DependencyModel\DependencyGraphBuilder;
use Qualimetrix\Analysis\Evidence\DependencyModel\UnplacedExternalClassSpelling;
use Qualimetrix\Analysis\Evidence\Measurement\Repository\InMemoryMetricRepository;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Tests\Analysis\Evidence\CircularDependency\Support\AdjacencyGraphBuilder;
use Qualimetrix\Tests\Analysis\Evidence\CircularDependency\Support\CycleRuleConfiguration;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;

#[CoversClass(CircularDependencyAnalysis::class)]
final class CircularDependencyAnalysisTest extends TestCase
{
    #[Test]
    public function itUsesTheSameDocumentedChordsForWitnessesAndInternalSites(): void
    {
        $input = AdjacencyGraphBuilder::typed([
            'A' => [['B', DependencyType::New_], ['C', DependencyType::Docblock]],
            'B' => [['C', DependencyType::New_], ['External', DependencyType::Docblock]],
            'C' => [['A', DependencyType::New_], ['D', DependencyType::Docblock]],
            'D' => [['C', DependencyType::Docblock]],
        ]);
        $graph = (new DependencyGraphBuilder(new UnplacedExternalClassSpelling()))->build(array_values($input->getAllDependencies()), [])->graph;
        foreach ([[[], 4, 'A → C → A', 6], [['docblock'], 3, 'A → B → C → A', 3]] as [$ignored, $size, $path, $sites]) {
            $configuration = CycleRuleConfiguration::authored(['ignore_relations' => $ignored, 'report_edges' => false]);
            $analysis = new CircularDependencyAnalysis(new CircularDependencyDetector(), $configuration);
            $analysis->prepare($graph);
            self::assertCount(1, $analysis->all());
            $cycle = $analysis->all()[0];
            self::assertSame($size, $cycle->getSize());
            self::assertSame($path, $cycle->toString());
            self::assertCount($sites, $cycle->sites);
            $rule = new CircularDependencyRule(CycleRuleConfiguration::options($configuration), $analysis);
            $findings = $rule->analyze(new AnalysisContext(new InMemoryMetricRepository()));
            self::assertCount(1, $findings);
            self::assertStringContainsString("$sites identities, $sites sites", $findings[0]->message);
        }
    }

    #[Test]
    public function itDiscardsEarlierCyclesWhenTraversalFails(): void
    {
        $analysis = new CircularDependencyAnalysis(new CircularDependencyDetector(), CycleRuleConfiguration::authored());
        $graph = AdjacencyGraphBuilder::build(['A' => ['B'], 'B' => ['A']]);
        $analysis->prepare($graph);
        self::assertCount(1, $analysis->all());

        $broken = self::createStub(DependencyGraphInterface::class);
        $broken->method('getOrdinaryClasses')->willReturn($graph->getOrdinaryClasses());
        $failure = new RuntimeException('Cannot read neighbours');
        $broken->method('getCycleDependencies')->willThrowException($failure);
        try {
            $analysis->prepare($broken);
            self::fail('Traversal failure must reach the caller.');
        } catch (RuntimeException $error) {
            self::assertSame($failure, $error);
        }

        self::assertSame([], $analysis->all());
        $analysis->prepare(AdjacencyGraphBuilder::empty());
        self::assertSame([], $analysis->all());
    }

    #[Test]
    public function itResetsPreparedCyclesWithoutTraversingTheGraph(): void
    {
        // Shared rather than a field of the double: preparation detects on a
        // configured copy of the detector.
        $calls = new ArrayObject();
        $detector = new class ($calls) extends CircularDependencyDetector {
            /** @param ArrayObject<int, true> $calls */
            public function __construct(private readonly ArrayObject $calls) {}

            public function detect(DependencyGraphInterface $graph): array
            {
                $this->calls->append(true);

                return parent::detect($graph);
            }
        };
        $analysis = new CircularDependencyAnalysis($detector, CycleRuleConfiguration::authored());

        $analysis->prepare(AdjacencyGraphBuilder::build([
            'App\\A' => ['App\\B'],
            'App\\B' => ['App\\A'],
        ]));
        self::assertCount(1, $analysis->all());
        self::assertCount(1, $calls);

        $analysis->reset();

        self::assertSame([], $analysis->all());
        self::assertCount(1, $calls);
    }

    /**
     * The evidence has one source, the graph `prepare()` is given. A public
     * setter beside it would let anything swap the evidence after preparation,
     * and `all()` could not tell the two apart.
     */
    #[Test]
    public function itTakesEvidenceOnlyFromPreparation(): void
    {
        $public = array_map(
            static fn(ReflectionMethod $method): string => $method->getName(),
            (new ReflectionClass(CircularDependencyAnalysis::class))->getMethods(ReflectionMethod::IS_PUBLIC),
        );
        sort($public);

        self::assertSame(['__construct', 'all', 'prepare', 'reset'], $public);
    }

    #[Test]
    public function itReplacesResultsAcrossSequentialPrepares(): void
    {
        $analysis = new CircularDependencyAnalysis(new CircularDependencyDetector(), CycleRuleConfiguration::authored());

        $analysis->prepare(AdjacencyGraphBuilder::build([
            'App\\A' => ['App\\B'],
            'App\\B' => ['App\\A'],
        ]));
        self::assertCount(1, $analysis->all());

        $analysis->prepare(AdjacencyGraphBuilder::build([
            'App\\C' => ['App\\D'],
            'App\\D' => [],
        ]));

        self::assertSame([], $analysis->all());
    }

    #[Test]
    public function itFiltersByTheIgnoredRelationsOfTheRunsResolvedOptions(): void
    {
        $graph = self::attributeMappedRepository();

        $absent = new CircularDependencyAnalysis(new CircularDependencyDetector(), CycleRuleConfiguration::authored());
        $absent->prepare($graph);
        $empty = new CircularDependencyAnalysis(new CircularDependencyDetector(), CycleRuleConfiguration::authored(['ignore_relations' => []]));
        $empty->prepare($graph);
        $ignoring = new CircularDependencyAnalysis(
            new CircularDependencyDetector(),
            CycleRuleConfiguration::authored(['ignore_relations' => ['attribute_argument']]),
        );
        $ignoring->prepare($graph);

        self::assertCount(1, $absent->all());
        self::assertEquals($absent->all(), $empty->all());
        self::assertSame([], $ignoring->all());
    }

    #[Test]
    public function itSharesOneExplanationAcrossDistinctSiteMessagesInAComponent(): void
    {
        $configuration = CycleRuleConfiguration::authored([]);
        $analysis = new CircularDependencyAnalysis(new CircularDependencyDetector(), $configuration);
        $rule = new CircularDependencyRule(CycleRuleConfiguration::options($configuration), $analysis);
        $keys = [];
        $headings = [];
        foreach (['First', 'Second'] as $prefix) {
            $a = $prefix . '\A';
            $b = $prefix . '\B';
            $analysis->prepare(AdjacencyGraphBuilder::build([$a => [$b], $b => [$a]]));
            [$summary, $out, $back] = $rule->analyze(new AnalysisContext(new InMemoryMetricRepository()));
            self::assertNull($summary->cycleExplanation());
            $first = $out->cycleExplanation();
            $second = $back->cycleExplanation();
            self::assertNotNull($first);
            self::assertNotNull($second);
            self::assertSame($first->groupingKey(), $second->groupingKey());
            self::assertStringStartsWith('class:', (string) $first->groupingKey());
            self::assertSame($first, $second);
            self::assertSame('', $first->label());
            self::assertStringContainsString($a . ' → ' . $b, $out->message);
            self::assertStringContainsString($b . ' → ' . $a, $back->message);
            $keys[] = $first->groupingKey();
            $headings[] = $first->heading();
        }
        self::assertSame($headings[0], $headings[1]);
        self::assertNotSame($keys[0], $keys[1]);
    }

    #[Test]
    public function itSeparatesDifferentExamplePathsThroughTheSameMembers(): void
    {
        $configuration = CycleRuleConfiguration::authored([]);
        $analysis = new CircularDependencyAnalysis(new CircularDependencyDetector(), $configuration);
        $rule = new CircularDependencyRule(CycleRuleConfiguration::options($configuration), $analysis);
        $keys = $headings = [];
        foreach ([['B', 'C'], ['C', 'B']] as [$next, $last]) {
            $analysis->prepare(AdjacencyGraphBuilder::build(['A' => [$next], $next => [$last], $last => ['A']]));
            $site = $rule->analyze(new AnalysisContext(new InMemoryMetricRepository()))[1]->cycleExplanation();
            self::assertNotNull($site);
            $keys[] = $site->groupingKey();
            $headings[] = $site->heading();
        }
        self::assertNotSame($headings[0], $headings[1]);
        self::assertNotSame($keys[0], $keys[1]);
    }

    /**
     * Severity and the size ceiling judge the cycle the filter leaves: the
     * three-class component shrinks to a direct cycle once `C → A`, an
     * attribute-argument record, stops counting.
     */
    #[Test]
    public function itJudgesSizeCeilingAndDirectSeverityOnTheFilteredGraph(): void
    {
        $graph = AdjacencyGraphBuilder::typed([
            'App\\A' => [['App\\B', DependencyType::TypeHint]],
            'App\\B' => [['App\\A', DependencyType::TypeHint], ['App\\C', DependencyType::TypeHint]],
            'App\\C' => [['App\\A', DependencyType::AttributeArgument]],
        ]);

        foreach ([[], ['attribute_argument']] as $ignored) {
            foreach ([0, 2] as $ceiling) {
                $configuration = CycleRuleConfiguration::authored([
                    'ignore_relations' => $ignored,
                    'max_cycle_size' => $ceiling,
                    'direct_as_error' => true,
                ]);
                $analysis = new CircularDependencyAnalysis(new CircularDependencyDetector(), $configuration);
                $analysis->prepare($graph);
                $findings = (new CircularDependencyRule(CycleRuleConfiguration::options($configuration), $analysis))
                    ->analyze(new AnalysisContext(new InMemoryMetricRepository()));
                $case = \sprintf('ignored [%s], ceiling %d', implode(', ', $ignored), $ceiling);

                if ($ignored === []) {
                    self::assertCount($ceiling === 0 ? 5 : 0, $findings, $case);
                    if ($ceiling === 0) {
                        self::assertSame(3, $findings[0]->metricValue, $case);
                        self::assertSame(array_fill(0, 5, Severity::Warning), array_column($findings, 'severity'), $case);
                    }

                    continue;
                }

                self::assertCount(3, $findings, $case);
                self::assertSame(2, $findings[0]->metricValue, $case);
                self::assertSame(array_fill(0, 3, Severity::Error), array_column($findings, 'severity'), $case);
            }
        }
    }

    private static function attributeMappedRepository(): DependencyGraphInterface
    {
        return AdjacencyGraphBuilder::typed([
            'App\\E' => [['App\\Entity', DependencyType::Attribute], ['App\\Repo', DependencyType::AttributeArgument]],
            'App\\Repo' => [['App\\E', DependencyType::New_], ['App\\E', DependencyType::TypeHint]],
        ]);
    }
}
