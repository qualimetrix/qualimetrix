<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Evidence\ComputedMetrics\Health\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Offender\HealthReasonBuilder;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Offender\OffenderThresholds;

#[CoversClass(HealthReasonBuilder::class)]
final class HealthReasonBuilderTest extends TestCase
{
    private HealthReasonBuilder $builder;
    private OffenderThresholds $thresholds;

    protected function setUp(): void
    {
        $catalog = self::createStub(\Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Definition\ComputedMetricDefinitionCatalogInterface::class);
        $catalog->method('all')->willReturn(array_values(\Qualimetrix\Analysis\Evidence\ComputedMetrics\ComputedMetricDefaults::getDefaults()));
        $this->thresholds = OffenderThresholds::fromCatalog($catalog);
        $this->builder = new HealthReasonBuilder();
    }

    #[Test]
    public function itReturnsEmptyStringForEmptyInput(): void
    {
        self::assertSame('', $this->builder->buildReason([], $this->thresholds));
    }

    #[Test]
    public function itReturnsEmptyStringWhenAllAboveWarningThreshold(): void
    {
        // Default warning threshold for health dimensions is 50.0
        $scores = [
            'complexity' => 80.0,
            'cohesion' => 90.0,
            'coupling' => 75.0,
        ];

        self::assertSame('', $this->builder->buildReason($scores, $this->thresholds));
    }

    #[Test]
    public function itNamesTheScoreBelowTheCatalogWarning(): void
    {
        $scores = [
            'complexity' => 20.0,
            'cohesion' => 80.0,
        ];

        $reason = $this->builder->buildReason($scores, $this->thresholds);

        self::assertSame('Ranking (at or below catalog warning): complexity', $reason);
    }

    #[Test]
    public function itReturnsUpToTwoWorstReasons(): void
    {
        $scores = [
            'complexity' => 10.0,
            'cohesion' => 20.0,
            'coupling' => 30.0,
            'maintainability' => 80.0,
        ];

        $reason = $this->builder->buildReason($scores, $this->thresholds);

        self::assertSame('Ranking (at or below catalog warning): complexity, cohesion', $reason);
    }

    #[Test]
    public function itIncludesEqualityInRankingContext(): void
    {
        $scores = [
            'complexity' => 50.0,
        ];

        $reason = $this->builder->buildReason($scores, $this->thresholds);

        self::assertSame('Ranking (at or below catalog warning): complexity', $reason);
    }

    #[Test]
    public function itOmitsScoresJustAboveTheCatalogWarning(): void
    {
        $scores = [
            'complexity' => 50.1,
        ];

        $reason = $this->builder->buildReason($scores, $this->thresholds);

        self::assertSame('', $reason);
    }

    #[Test]
    public function itKeepsTheCatalogComparisonWhenHigherScoresTriggerFindings(): void
    {
        $catalog = self::createStub(\Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Definition\ComputedMetricDefinitionCatalogInterface::class);
        $catalog->method('all')->willReturn([
            new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Definition\ComputedMetricDefinition(
                'health.typing',
                ['class' => '10'],
                'Custom score',
                [\Qualimetrix\Core\Symbol\SymbolLevel::Class_],
                inverted: false,
                warningThreshold: 20.0,
                errorThreshold: 30.0,
            ),
        ]);
        $thresholds = OffenderThresholds::fromCatalog($catalog);

        self::assertSame('Ranking (at or below catalog warning): typing', $this->builder->buildReason(['typing' => 10.0], $thresholds));
        self::assertSame('', $this->builder->buildReason(['typing' => 25.0], $thresholds));
    }

    #[Test]
    public function itExcludesUnknownAndOverallDimensions(): void
    {
        $scores = [
            'unknown_dim' => 10.0,
            'overall' => 0.0,
        ];

        $reason = $this->builder->buildReason($scores, $this->thresholds);

        self::assertSame('', $reason);
    }
}
