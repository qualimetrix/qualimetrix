<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Evidence\ComputedMetrics\Health\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Metadata\MetricHintCatalog;

#[CoversClass(MetricHintCatalog::class)]
final class MetricHintCatalogTest extends TestCase
{
    private MetricHintCatalog $provider;

    protected function setUp(): void
    {
        $this->provider = new MetricHintCatalog();
    }

    // --- getLabel ---

    #[Test]
    public function itGetLabelForKnownKey(): void
    {
        self::assertSame('Cyclomatic', $this->provider->getLabel('complexity.ccn'));
        self::assertSame('Cyclomatic (avg)', $this->provider->getLabel('complexity.ccn.avg'));
        self::assertSame('LCOM4', $this->provider->getLabel('cohesion.lcom'));
        self::assertSame('LOC', $this->provider->getLabel('size.loc'));
    }

    #[Test]
    public function itGetLabelForUnknownKey(): void
    {
        self::assertNull($this->provider->getLabel('nonexistent'));
    }

    #[Test]
    public function itGetLabelWithSuffixResolution(): void
    {
        // ccn.min is not explicitly defined, but ccn is — should resolve via suffix stripping
        self::assertSame('Cyclomatic', $this->provider->getLabel('complexity.ccn.min'));
        self::assertSame('CBO', $this->provider->getLabel('coupling.cbo.sum'));
    }

    #[Test]
    public function itGetLabelPreferExactMatch(): void
    {
        // ccn.avg is explicitly defined — should return its own label, not ccn's
        self::assertSame('Cyclomatic (avg)', $this->provider->getLabel('complexity.ccn.avg'));
    }

    /**
     * `coupling.cbo-own` is a base key, not a suffix of `coupling.cbo`, so it
     * resolves to nothing unless it has an entry of its own — and a report
     * then prints the raw key with an empty target where a label belongs.
     */
    #[Test]
    public function itDescribesTheOwnScopeCboLikeItsSiblings(): void
    {
        self::assertSame('CBO (own)', $this->provider->getLabel('coupling.cbo-own'));
        self::assertSame('lower_is_better', $this->provider->getDirection('coupling.cbo-own'));
        self::assertSame($this->provider->getGoodValue('coupling.cbo'), $this->provider->getGoodValue('coupling.cbo-own'));
        self::assertNotSame('', $this->provider->getExplanation('coupling.cbo-own', 30.0));
        self::assertArrayHasKey('coupling.cbo-own', $this->provider->metricHints());
    }

    #[Test]
    public function itDescribesTheInclusiveClassRankHotspotHintBoundaryTruthfully(): void
    {
        $ranges = $this->provider->metricHints()['coupling.class-rank-share']['ranges'];
        self::assertSame(['max' => 5, 'text' => 'At most hotspot share'], $ranges[1]);
    }

    #[Test]
    public function itDescribesRfcAsAResponseSetRatherThanAnInterface(): void
    {
        $hint = $this->provider->metricHints()['coupling.rfc'];
        self::assertSame('Response for a Class', $hint['label']);
        self::assertSame([
            ['max' => 20, 'text' => 'Small response set'],
            ['max' => 50, 'text' => 'Moderate response set'],
            ['max' => 100, 'text' => 'Large response set'],
            ['above' => true, 'text' => 'Very large response set'],
        ], $hint['ranges']);
        self::assertSame('large response set', $this->provider->getExplanation('coupling.rfc', 51));
        self::assertSame('limited response set', $this->provider->getExplanation('coupling.rfc', 10));
    }

    #[Test]
    public function itDescribesAggregateCeAsOneJointBreadthTerm(): void
    {
        $target = 'joint breadth at most 4 (3 * Ce pkg avg + 0.5 * sqrt(Ce avg))';
        foreach (['coupling.ce.avg', 'coupling.ce-packages.avg'] as $key) {
            self::assertSame($target, $this->provider->getGoodValue($key));
            self::assertSame(
                $this->provider->getExplanation($key, 0.0),
                $this->provider->getExplanation($key, 100.0),
                'one component cannot determine whether the joint penalty applies',
            );
            self::assertSame([
                ['above' => true, 'text' => 'Joint breadth target: 3 * Ce pkg avg + 0.5 * sqrt(Ce avg) at most 4; neither component has an independent threshold'],
            ], $this->provider->metricHints()[$key]['ranges']);
        }
    }

    #[Test]
    public function itKeepsTheMaximumCeCeilingSeparateFromAverageBreadth(): void
    {
        self::assertSame('30 or less', $this->provider->getGoodValue('coupling.ce.max'));
        self::assertSame('below 3', $this->provider->getGoodValue('coupling.ce'));
        self::assertSame('no class exceeds the outgoing dependency ceiling', $this->provider->getExplanation('coupling.ce.max', 30.0));
        self::assertSame('maximum exceeds the outgoing dependency ceiling', $this->provider->getExplanation('coupling.ce.max', 30.1));
        self::assertSame(
            ['max' => 30, 'text' => 'No class exceeds the outgoing dependency ceiling'],
            $this->provider->metricHints()['coupling.ce.max']['ranges'][0] ?? null,
        );
    }

    // --- getExplanation ---

    #[Test]
    public function itDescribesTheMeasuredInputWithoutInferringCauses(): void
    {
        foreach ([0.0, 4.0, 100.0] as $value) {
            self::assertSame('decision count plus the base score', $this->provider->getExplanation('complexity.ccn', $value));
            self::assertSame('mean across measured callables', $this->provider->getExplanation('complexity.cognitive.avg', $value));
            self::assertSame('95th percentile across measured callables', $this->provider->getExplanation('complexity.ccn.p95', $value));
            self::assertSame('highest measured callable score', $this->provider->getExplanation('complexity.cognitive.max', $value));
            self::assertSame('lowest measured callable index', $this->provider->getExplanation('maintainability.mi.min', $value));
            self::assertSame('share of eligible declarations with types', $this->provider->getExplanation('design.type-coverage.all', $value));
        }
    }

    #[Test]
    public function itComparesInstabilityWithBothEndsOfTheReferenceRange(): void
    {
        foreach ([0.1, 0.9] as $value) {
            self::assertSame('outside the reference range', $this->provider->getExplanation('coupling.instability', $value));
        }
        foreach ([0.3, 0.5, 0.7] as $value) {
            self::assertSame('within the reference range', $this->provider->getExplanation('coupling.instability', $value));
        }
    }

    #[Test]
    public function itGetExplanationNeutral(): void
    {
        self::assertSame('', $this->provider->getExplanation('size.loc', 100.0));
        self::assertSame('', $this->provider->getExplanation('size.lloc', 50.0));
    }

    #[Test]
    public function itGetExplanationUnknownKey(): void
    {
        self::assertSame('', $this->provider->getExplanation('nonexistent', 5.0));
    }

    #[Test]
    public function itDistinguishesComponentsFromTheirMean(): void
    {
        self::assertSame('connected components in the method graph', $this->provider->getExplanation('cohesion.lcom', 5.0));
        self::assertSame('mean component count across measured classes', $this->provider->getExplanation('cohesion.lcom.avg', 1.5));
        self::assertSame('share of directly connected method pairs', $this->provider->getExplanation('cohesion.tcc', 0.5));
        self::assertSame('mean share of directly connected method pairs across measured classes', $this->provider->getExplanation('cohesion.tcc.avg', 0.5));
        self::assertSame('mean namespace distance weighted by eligible type count', $this->provider->getExplanation('coupling.distance-own.avg', 0.3));
    }

    // --- getGoodValue ---

    #[Test]
    public function itGetGoodValueKnown(): void
    {
        self::assertSame('below 4', $this->provider->getGoodValue('complexity.ccn'));
        self::assertSame('above 0.5', $this->provider->getGoodValue('cohesion.tcc'));
        self::assertSame('0.3 – 0.7', $this->provider->getGoodValue('coupling.instability'));
    }

    #[Test]
    public function itGetGoodValueNeutral(): void
    {
        self::assertNull($this->provider->getGoodValue('size.loc'));
    }

    #[Test]
    public function itGetGoodValueUnknown(): void
    {
        self::assertNull($this->provider->getGoodValue('nonexistent'));
    }

    // --- getDirection ---

    #[Test]
    public function itGetDirectionKnown(): void
    {
        self::assertSame('lower_is_better', $this->provider->getDirection('complexity.ccn'));
        self::assertSame('higher_is_better', $this->provider->getDirection('cohesion.tcc'));
        self::assertSame('range', $this->provider->getDirection('coupling.instability'));
        self::assertSame('neutral', $this->provider->getDirection('size.loc'));
    }

    #[Test]
    public function itGetDirectionUnknown(): void
    {
        self::assertNull($this->provider->getDirection('nonexistent'));
    }
}
