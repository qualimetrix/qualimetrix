<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Evidence\ComputedMetrics\Health\Unit;

use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Definition\ComputedMetricDefinitionCatalogInterface;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Score\CoverageUnit;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Score\HealthCoverage;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Summary\HealthSummaryBuilder;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Metadata\HealthMetricCatalog;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\NamespaceTree;

/**
 * A published score says what share of its subject it was computed over.
 *
 * The numbers below are the php-parser shape, so a reader can check them
 * against a run: 142 of 268 class symbols carry TCC, 260 carry LCOM, and
 * cohesion must report the narrow one.
 */
#[CoversClass(HealthSummaryBuilder::class)]
#[CoversClass(HealthCoverage::class)]
final class HealthScoreCoverageTest extends TestCase
{
    use MetricRepositoryTestHelper;

    #[Test]
    public function itReportsTheNarrowestInputRatherThanTheWidest(): void
    {
        $cohesion = $this->build([
            'health.cohesion' => 51.7,
            'cohesion.tcc.avg' => 0.17,
            'cohesion.tcc.count' => 142,
            'cohesion.lcom.avg' => 1.75,
            'cohesion.lcom.count' => 260,
            'size.symbol-class-count' => 268,
        ])['cohesion']->coverage;

        self::assertTrue($cohesion->applicable);
        self::assertSame(142, $cohesion->measured);
        self::assertSame(268, $cohesion->eligible);
        self::assertSame(142 / 268, $cohesion->ratio);
        self::assertSame(CoverageUnit::Classes, $cohesion->unit);
        self::assertSame('cohesion.tcc.count', $cohesion->basis);
        self::assertNull($cohesion->reason);
    }

    #[Test]
    public function itCountsCallablesForCallableAggregates(): void
    {
        $maintainability = $this->build([
            'health.maintainability' => 95.5,
            'maintainability.mi.avg' => 84.6,
            'maintainability.mi.count' => 2263,
            'size.symbol-method-count' => 2263,
            'size.symbol-class-count' => 268,
        ])['maintainability']->coverage;

        self::assertSame(2263, $maintainability->measured);
        self::assertSame(2263, $maintainability->eligible);
        self::assertSame(CoverageUnit::Callables, $maintainability->unit);
    }

    #[Test]
    public function itCountsDeclaringNamespacesForANamespaceCollectedAggregate(): void
    {
        $coupling = $this->build(
            [
                'health.coupling' => 44.2,
                'coupling.distance-own.avg' => 0.49,
                'coupling.distance-own.count' => 14,
                'coupling.ce-packages.avg' => 2.0,
                'coupling.ce-packages.count' => 268,
                'coupling.ce.avg' => 9.9,
                'coupling.ce.count' => 268,
                'size.symbol-class-count' => 268,
                'size.symbol-declaring-namespace-count' => 20,
            ],
        )['coupling']->coverage;

        self::assertSame(14, $coupling->measured);
        self::assertSame(20, $coupling->eligible);
        self::assertSame(CoverageUnit::DeclaringNamespaces, $coupling->unit);
        self::assertSame('coupling.distance-own.count', $coupling->basis);
    }

    /**
     * The denominator has to come from somewhere the aggregate's own walk
     * cannot reach, or the walk's losses are invisible. The leaf-only fold
     * dropped a namespace that both declares types and has sub-namespaces, and
     * with the tree as the denominator that namespace left both sides of the
     * ratio and the line read 100%. The fold now reaches it, so the numbers
     * below are a shape the product no longer produces — which is the point:
     * any future loss has to show here rather than cancel out.
     */
    #[Test]
    public function itShowsANamespaceTheAggregateNeverReachedAsAGap(): void
    {
        $coupling = $this->build(
            [
                'health.coupling' => 44.2,
                'coupling.distance-own.avg' => 0.49,
                // What a fold that lost a namespace saw: three of the four.
                'coupling.distance-own.count' => 3,
                'coupling.ce-packages.avg' => 2.0,
                'coupling.ce-packages.count' => 268,
                'coupling.ce.avg' => 9.9,
                'coupling.ce.count' => 268,
                'size.symbol-class-count' => 268,
                // What the run measured: the three leaves plus the leaf-and-parent.
                'size.symbol-declaring-namespace-count' => 4,
            ],
            // The tree the old denominator was read from reports three leaves,
            // which is exactly the number the fold produced.
            new NamespaceTree(['Deep\\A', 'Deep\\B', 'Other']),
        )['coupling']->coverage;

        self::assertSame(3, $coupling->measured);
        self::assertSame(4, $coupling->eligible);
        self::assertSame(0.75, $coupling->ratio);
    }

    /**
     * One namespace without edges to another has no distance, and the formula
     * scores the inputs that remain. The coverage is theirs; the absent one
     * stays visible in the decomposition.
     */
    #[Test]
    public function itCoversTheParticipatingCouplingInputsWhenDistanceIsAbsent(): void
    {
        $coupling = $this->build(
            [
                'health.coupling' => 100.0,
                'coupling.ce-packages.avg' => 1.0,
                'coupling.ce-packages.count' => 139,
                'coupling.ce.avg' => 1.69,
                'coupling.ce.count' => 140,
                'size.symbol-class-count' => 140,
                'size.symbol-declaring-namespace-count' => 1,
            ],
        )['coupling'];

        self::assertSame('measured', $coupling->coverage->state);
        self::assertSame(139, $coupling->coverage->measured);
        self::assertSame(140, $coupling->coverage->eligible);
        self::assertSame('coupling.ce-packages.count', $coupling->coverage->basis);
        self::assertSame('coupling.distance-own.avg', $coupling->decomposition[0]->metricKey);
        self::assertSame('not-measured', $coupling->decomposition[0]->coverage->state);
    }

    #[Test]
    public function itKeepsADistanceMeasuredForFewNamespacesTheNarrowestInput(): void
    {
        $coupling = $this->build(
            [
                'health.coupling' => 90.0,
                'coupling.distance-own.avg' => 0.0,
                'coupling.distance-own.count' => 1,
                'coupling.ce-packages.avg' => 1.0,
                'coupling.ce-packages.count' => 140,
                'coupling.ce.avg' => 1.69,
                'coupling.ce.count' => 140,
                'size.symbol-class-count' => 140,
                'size.symbol-declaring-namespace-count' => 20,
            ],
        )['coupling']->coverage;

        self::assertSame(0.05, $coupling->ratio);
        self::assertSame('coupling.distance-own.count', $coupling->basis);
    }

    #[Test]
    public function itReportsZeroCoverageWhenNoInputOfADimensionWasMeasured(): void
    {
        $coupling = $this->build(
            [
                'health.coupling' => 100.0,
                'size.symbol-class-count' => 140,
                'size.symbol-declaring-namespace-count' => 1,
            ],
        )['coupling']->coverage;

        self::assertSame('not-measured', $coupling->state);
        self::assertSame(0, $coupling->measured);
        self::assertSame(1, $coupling->eligible);
        self::assertSame('coupling.distance-own.count', $coupling->basis);
    }

    #[Test]
    public function itStatesWhyADimensionHasNoCoverageInsteadOfReportingZero(): void
    {
        $scores = $this->build([
            'health.typing' => 90.5,
            'health.overall' => 75.5,
            'design.type-coverage.param.total.sum' => 1237,
            'design.type-coverage.param.typed.sum' => 1101,
            'size.symbol-class-count' => 268,
        ]);

        foreach (['typing', 'overall'] as $dimension) {
            $coverage = $scores[$dimension]->coverage;
            self::assertFalse($coverage->applicable, $dimension);
            self::assertNull($coverage->measured, $dimension);
            self::assertNull($coverage->ratio, $dimension);
            self::assertNotNull($coverage->reason, $dimension);
        }

        self::assertStringContainsString('no .count is published', $scores['typing']->coverage->reason ?? '');
        self::assertStringContainsString('composes the other dimensions', $scores['overall']->coverage->reason ?? '');
    }

    #[Test]
    public function itRefusesToCallAnEmptyPopulationACoverageOfZero(): void
    {
        $cohesion = $this->build([
            'health.cohesion' => 100.0,
            'cohesion.tcc.count' => 0,
            'size.symbol-class-count' => 0,
        ])['cohesion']->coverage;

        self::assertFalse($cohesion->applicable);
        self::assertSame('no classes were measured', $cohesion->reason);
    }

    /**
     * The other half of the same question. An absent `.count` is a run that
     * measured nothing; an absent population is a denominator this product
     * never wrote, and answering zero turned that into "no classes were
     * measured" — a confident statement about the code, made out of the
     * reader's own failure. The population comes from the symbol list beside
     * the aggregates, so no run publishes a score without it.
     */
    #[Test]
    public function itRefusesAPopulationMetricThisRunNeverPublished(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('size.symbol-class-count');

        $this->build([
            'health.cohesion' => 51.7,
            'cohesion.tcc.avg' => 0.17,
            'cohesion.tcc.count' => 142,
        ]);
    }

    /**
     * @param array<string, int|float> $projectMetrics
     *
     * @return array<string, \Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Score\HealthScore>
     */
    private function build(array $projectMetrics, ?NamespaceTree $tree = null): array
    {
        $builder = new HealthSummaryBuilder(
            new HealthMetricCatalog(new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Metadata\HealthDecompositionCatalog(new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Evaluation\ComputedMetricExpression())),
            $this->defaultDefinitionCatalog(),
        );

        return $builder->build(
            $this->createMetricRepository(projectMetrics: MetricBag::fromArray($projectMetrics)),
            $tree ?? new NamespaceTree([]),
            [],
        )->healthScores;
    }

    #[Test]
    public function itCoversTheParticipatingLcomTermWhileKeepingMissingTccVisible(): void
    {
        $score = $this->build([
            'health.cohesion' => 80.0,
            'cohesion.lcom.avg' => 0,
            'cohesion.lcom.count' => 2,
            'size.symbol-class-count' => 3,
        ])['cohesion'];

        self::assertSame('measured', $score->coverage->state);
        self::assertSame('cohesion.lcom.count', $score->coverage->basis);
        self::assertSame(2, $score->coverage->measured);
        self::assertSame(3, $score->coverage->eligible);
        self::assertNull($score->decomposition[0]->value);
        self::assertSame('not-measured', $score->decomposition[0]->coverage->state);
        self::assertSame(0, $score->decomposition[0]->coverage->measured);
        self::assertSame(3, $score->decomposition[0]->coverage->eligible);
        self::assertSame(0.0, $score->decomposition[1]->value);
        self::assertSame('measured', $score->decomposition[1]->coverage->state);
    }

    #[Test]
    public function itDoesNotBorrowBuiltinCoverageForAnAuthoredLiteral(): void
    {
        $definition = new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Definition\ComputedMetricDefinition(
            'health.cohesion',
            ['project' => '80'],
            'Authored',
            [\Qualimetrix\Core\Symbol\SymbolLevel::Project],
            warningThreshold: 50.0,
            errorThreshold: 25.0,
        );
        $catalog = self::createStub(ComputedMetricDefinitionCatalogInterface::class);
        $catalog->method('all')->willReturn([$definition]);
        $score = (new HealthSummaryBuilder(new HealthMetricCatalog(new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Metadata\HealthDecompositionCatalog(new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Evaluation\ComputedMetricExpression())), $catalog))->build(
            $this->createMetricRepository(MetricBag::fromArray([
                'health.cohesion' => 80.0, 'cohesion.tcc.avg' => 0.2, 'cohesion.tcc.count' => 2,
                'size.symbol-class-count' => 3,
            ])),
            new NamespaceTree([]),
            [],
        )->healthScores['cohesion'];

        self::assertFalse($score->coverage->applicable);
        self::assertSame([], $score->decomposition);
        self::assertSame([], $score->worstContributors);
    }

    #[Test]
    public function itUsesOnlyTheSelectedAuthoredInputAndItsPopulation(): void
    {
        $definition = new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Definition\ComputedMetricDefinition(
            'health.cohesion',
            ['namespace' => "m['cohesion.lcom.avg']"],
            'Authored',
            [\Qualimetrix\Core\Symbol\SymbolLevel::Namespace_, \Qualimetrix\Core\Symbol\SymbolLevel::Project],
            warningThreshold: 50.0,
            errorThreshold: 25.0,
        );
        $catalog = self::createStub(ComputedMetricDefinitionCatalogInterface::class);
        $catalog->method('all')->willReturn([$definition]);
        $score = (new HealthSummaryBuilder(new HealthMetricCatalog(new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Metadata\HealthDecompositionCatalog(new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Evaluation\ComputedMetricExpression())), $catalog))->build(
            $this->createMetricRepository(MetricBag::fromArray([
                'health.cohesion' => 2.0, 'cohesion.lcom.avg' => 2.0, 'cohesion.lcom.count' => 2,
                'cohesion.tcc.avg' => 0.2, 'cohesion.tcc.count' => 1, 'size.symbol-class-count' => 3,
            ])),
            new NamespaceTree([]),
            [],
        )->healthScores['cohesion'];

        self::assertSame('cohesion.lcom.count', $score->coverage->basis);
        self::assertSame(2, $score->coverage->measured);
        self::assertCount(1, $score->decomposition);
        self::assertSame('cohesion.lcom.avg', $score->decomposition[0]->metricKey);
        self::assertSame('unspecified', $score->decomposition[0]->goodValue);
        self::assertSame('neutral', $score->decomposition[0]->direction);
        self::assertSame('', $score->decomposition[0]->explanation);
    }

    #[Test]
    public function itDoesNotAssignJointBreadthToAnAuthoredCeAverage(): void
    {
        $definition = new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Definition\ComputedMetricDefinition(
            'health.coupling',
            ['project' => "100 - m['coupling.ce.avg']"],
            'Authored',
            [\Qualimetrix\Core\Symbol\SymbolLevel::Project],
            warningThreshold: 50.0,
            errorThreshold: 25.0,
        );
        $catalog = self::createStub(ComputedMetricDefinitionCatalogInterface::class);
        $catalog->method('all')->willReturn([$definition]);
        $score = (new HealthSummaryBuilder(new HealthMetricCatalog(new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Metadata\HealthDecompositionCatalog(new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Evaluation\ComputedMetricExpression())), $catalog))->build(
            $this->createMetricRepository(MetricBag::fromArray([
                'health.coupling' => 99.5, 'coupling.ce.avg' => 0.5, 'coupling.ce.count' => 2,
                'coupling.ce-packages.avg' => 1, 'size.symbol-class-count' => 2,
            ])),
            new NamespaceTree([]),
            [],
        )->healthScores['coupling'];

        self::assertCount(1, $score->decomposition);
        $item = $score->decomposition[0];
        self::assertSame('coupling.ce.avg', $item->metricKey);
        self::assertSame(0.5, $item->value);
        self::assertSame('unspecified', $item->goodValue);
        self::assertSame('neutral', $item->direction);
        self::assertSame('', $item->explanation);
    }

    #[Test]
    public function itKeepsExpectedMissingDistanceAsNullWithAnExplicitZeroOfN(): void
    {
        $score = $this->build([
            'health.coupling' => 50.0,
            'coupling.ce-packages.avg' => 0, 'coupling.ce-packages.count' => 2,
            'coupling.ce.avg' => 0, 'coupling.ce.count' => 2,
            'size.symbol-class-count' => 2, 'size.symbol-declaring-namespace-count' => 4,
        ])['coupling'];
        self::assertNull($score->decomposition[0]->value);
        self::assertSame('coupling.distance-own.avg', $score->decomposition[0]->metricKey);
        self::assertSame('not-measured', $score->decomposition[0]->coverage->state);
        self::assertSame(0, $score->decomposition[0]->coverage->measured);
        self::assertSame(4, $score->decomposition[0]->coverage->eligible);
        self::assertSame(0.0, $score->decomposition[1]->value);
        self::assertSame(2, $score->decomposition[1]->coverage->measured);
    }

    #[Test]
    public function itPreservesAnEnabledBuiltinNullableScoreAndItsExpectedInputs(): void
    {
        $definition = new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Definition\ComputedMetricDefinition(
            'health.cohesion',
            ['namespace' => '80'],
            'Builtin',
            [\Qualimetrix\Core\Symbol\SymbolLevel::Namespace_, \Qualimetrix\Core\Symbol\SymbolLevel::Project],
            warningThreshold: 50.0,
            errorThreshold: 25.0,
            applicability: ['namespace' => \Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Definition\ComputedMetricApplicability::always()],
        );
        $catalog = self::createStub(ComputedMetricDefinitionCatalogInterface::class);
        $catalog->method('all')->willReturn([$definition]);
        $score = (new HealthSummaryBuilder(new HealthMetricCatalog(new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Metadata\HealthDecompositionCatalog(new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Evaluation\ComputedMetricExpression())), $catalog))->build(
            $this->createMetricRepository(MetricBag::fromArray(['size.symbol-class-count' => 2])),
            new NamespaceTree([]),
            [],
        )->healthScores['cohesion'];
        self::assertNull($score->score);
        self::assertSame('Not measured', $score->label);
        self::assertSame('not-measured', $score->coverage->state);
        self::assertCount(2, $score->decomposition);
        self::assertNull($score->decomposition[0]->value);
        self::assertNull($score->decomposition[1]->value);
    }

    #[Test]
    public function itDoesNotInventHealthForAnUnaggregatedProject(): void
    {
        $definition = new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Definition\ComputedMetricDefinition(
            'health.cohesion',
            ['namespace' => '80'],
            'Builtin',
            [\Qualimetrix\Core\Symbol\SymbolLevel::Namespace_, \Qualimetrix\Core\Symbol\SymbolLevel::Project],
            warningThreshold: 50.0,
            errorThreshold: 25.0,
            applicability: ['namespace' => \Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Definition\ComputedMetricApplicability::always()],
        );
        $catalog = self::createStub(ComputedMetricDefinitionCatalogInterface::class);
        $catalog->method('all')->willReturn([$definition]);
        $scores = (new HealthSummaryBuilder(new HealthMetricCatalog(new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Metadata\HealthDecompositionCatalog(new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Evaluation\ComputedMetricExpression())), $catalog))->build(
            $this->createMetricRepository(new MetricBag()),
            new NamespaceTree([]),
            [],
        )->healthScores;

        self::assertSame([], $scores);
    }

    #[Test]
    public function itRefusesAnImpossibleMeasuredPopulation(): void
    {
        $this->expectException(LogicException::class);
        HealthCoverage::over(3, 2, CoverageUnit::Classes, 'cohesion.lcom.count');
    }

    #[Test]
    public function itDoesNotCoverAnUnenteredAuthoredFormulaBranch(): void
    {
        $definition = new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Definition\ComputedMetricDefinition(
            'health.cohesion',
            ['project' => 'm["cohesion.lcom.avg"] > 0 ? 80 : m["cohesion.tcc.avg"]'],
            'Authored',
            [\Qualimetrix\Core\Symbol\SymbolLevel::Project],
            warningThreshold: 50.0,
            errorThreshold: 25.0,
        );
        $catalog = self::createStub(ComputedMetricDefinitionCatalogInterface::class);
        $catalog->method('all')->willReturn([$definition]);
        $score = (new HealthSummaryBuilder(new HealthMetricCatalog(new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Metadata\HealthDecompositionCatalog(new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Evaluation\ComputedMetricExpression())), $catalog))->build(
            $this->createMetricRepository(MetricBag::fromArray([
                'health.cohesion' => 80.0, 'cohesion.lcom.avg' => 2.0, 'cohesion.lcom.count' => 2,
                'cohesion.tcc.avg' => 0.2, 'cohesion.tcc.count' => 1, 'size.symbol-class-count' => 3,
            ])),
            new NamespaceTree([]),
            [],
        )->healthScores['cohesion'];
        self::assertSame('cohesion.lcom.count', $score->coverage->basis);
        self::assertSame(2, $score->coverage->measured);
        self::assertCount(1, $score->decomposition);
        self::assertSame('cohesion.lcom.avg', $score->decomposition[0]->metricKey);
    }

    #[Test]
    public function itCoversOnlyPresentTermsOfAnAuthoredNullableMean(): void
    {
        $definition = new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Definition\ComputedMetricDefinition(
            'health.cohesion',
            ['project' => 'clamp(weighted_mean(m["cohesion.tcc.avg"] ?? null, 2, m["cohesion.lcom.avg"] ?? null, 1), 0, 100)'],
            'Authored',
            [\Qualimetrix\Core\Symbol\SymbolLevel::Project],
            warningThreshold: 50.0,
            errorThreshold: 25.0,
        );
        $catalog = self::createStub(ComputedMetricDefinitionCatalogInterface::class);
        $catalog->method('all')->willReturn([$definition]);
        $score = (new HealthSummaryBuilder(new HealthMetricCatalog(new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Metadata\HealthDecompositionCatalog(new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Evaluation\ComputedMetricExpression())), $catalog))->build(
            $this->createMetricRepository(MetricBag::fromArray([
                'health.cohesion' => 2.0, 'cohesion.lcom.avg' => 2.0, 'cohesion.lcom.count' => 2, 'size.symbol-class-count' => 3,
            ])),
            new NamespaceTree([]),
            [],
        )->healthScores['cohesion'];
        self::assertSame('cohesion.lcom.count', $score->coverage->basis);
        self::assertSame(2, $score->coverage->measured);
        self::assertCount(1, $score->decomposition);
    }

    #[Test]
    public function itKeepsAnAuthoredTypingAbsenceOutOfBuiltinHealthRecords(): void
    {
        $definition = new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Definition\ComputedMetricDefinition(
            'health.typing',
            ['project' => 'null'],
            'Authored',
            [\Qualimetrix\Core\Symbol\SymbolLevel::Project],
            warningThreshold: 50.0,
            errorThreshold: 25.0,
        );
        $catalog = self::createStub(ComputedMetricDefinitionCatalogInterface::class);
        $catalog->method('all')->willReturn([$definition, \Qualimetrix\Analysis\Evidence\ComputedMetrics\ComputedMetricDefaults::getDefaults()['health.overall']]);
        $scores = (new HealthSummaryBuilder(new HealthMetricCatalog(new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Metadata\HealthDecompositionCatalog(new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Evaluation\ComputedMetricExpression())), $catalog))->build(
            $this->createMetricRepository(MetricBag::fromArray(['health.overall' => 80.0])),
            new NamespaceTree([]),
            [],
        )->healthScores;
        self::assertArrayHasKey('overall', $scores);
        self::assertArrayNotHasKey('typing', $scores);
    }

    /** @return iterable<string, array{float}> */
    public static function invalidCoverageCounts(): iterable
    {
        yield 'negative' => [-1.0];
        yield 'fractional' => [0.5];
        yield 'infinite' => [\INF];
        yield 'not a number' => [\NAN];
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidCoverageCounts')]
    public function itRefusesInvalidPublishedCoverageCounts(float $count): void
    {
        $this->expectException(LogicException::class);
        $this->build([
            'health.cohesion' => 80.0, 'cohesion.lcom.avg' => 1.0, 'cohesion.lcom.count' => $count,
            'size.symbol-class-count' => 3,
        ]);
    }

}
