<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Evidence\Prioritization\Unit\Debt;

use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Finding\ComputedMetricChannelFamily;
use Qualimetrix\Analysis\Evidence\Prioritization\Debt\RemediationTimeRegistry;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelDeclaration;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelDeclarationRegistryInterface;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Location;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Core\Observation\WorseDirection;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\MetricSubject;
use Qualimetrix\Core\Symbol\SymbolLevel;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Tests\Analysis\Evidence\Prioritization\Support\StubRemediationMinutes;
use Qualimetrix\Tests\Analysis\Finding\Support\StubChannelDeclarationRegistry;

#[CoversClass(RemediationTimeRegistry::class)]
final class RemediationTimeRegistryTest extends TestCase
{
    private RemediationTimeRegistry $registry;

    protected function setUp(): void
    {
        $this->registry = new RemediationTimeRegistry(
            StubChannelDeclarationRegistry::alwaysHigherMagnitude(),
            StubRemediationMinutes::withRealValues(),
        );
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function knownRulesProvider(): iterable
    {
        foreach (StubRemediationMinutes::withRealValues() as $ruleName => $minutes) {
            yield $ruleName => [$ruleName, $minutes];
        }
    }

    #[Test]
    #[DataProvider('knownRulesProvider')]
    public function itReturnsTheInjectedBaseMinutesForKnownRule(string $ruleName, int $expectedMinutes): void
    {
        self::assertSame($expectedMinutes, $this->registry->getBaseMinutes($ruleName));
    }

    /**
     * No fallback remains: `MINUTES_BY_RULE` and `DEFAULT_MINUTES` are gone,
     * and every registered rule declares its own minutes on its own class
     * (see {@see \Qualimetrix\Governance\RuleDeclaration\RuleRemediationMinutesCoverageTest}). A name absent from the
     * injected map is not a legitimately unknown rule to silently default
     * for — it means a finding carries a rule name no rule declared.
     */
    #[Test]
    public function itThrowsForARuleNameNotInTheInjectedMap(): void
    {
        try {
            $this->registry->getBaseMinutes('unknown.rule');
            self::fail('A rule name absent from the injected map must not be given a default cost');
        } catch (LogicException $exception) {
            self::assertStringContainsString('unknown.rule', $exception->getMessage());
        }
    }

    #[Test]
    public function itThrowsWhenTheInjectedMapIsEmpty(): void
    {
        $registry = new RemediationTimeRegistry(StubChannelDeclarationRegistry::alwaysHigherMagnitude());

        self::expectException(LogicException::class);

        $registry->getBaseMinutes('complexity.ccn');
    }

    #[Test]
    public function itUsesTheCompiledSitePriceEvenWhenTheRuleNamesTheAggregate(): void
    {
        $declarations = StubChannelDeclarationRegistry::withDefaults();
        $declarations->declare('fixture.site', ChannelDeclaration::aggregateSite());
        $registry = new RemediationTimeRegistry($declarations, ['fixture.aggregate' => 120, 'fixture.site' => 0]);

        self::assertSame(120, $registry->getMinutesForFinding($this->createFinding('fixture.aggregate')));
        self::assertSame(0, $registry->getMinutesForFinding($this->createFinding('fixture.aggregate', code: 'fixture.site')));
    }

    #[Test]
    public function itPricesRuntimeChannelsByTheirProducerAndScalesByChannelDirection(): void
    {
        $declarations = StubChannelDeclarationRegistry::withDefaults();
        $declarations->declare('computed.example', ChannelDeclaration::magnitude(WorseDirection::Lower, SymbolLevel::Class_));
        $producer = ComputedMetricChannelFamily::OPEN_PRODUCER_RULE_NAME;
        $registry = new RemediationTimeRegistry($declarations, [$producer => 10]);

        self::assertSame(23, $registry->getMinutesForFinding($this->createFinding($producer, 1, 10, 'computed.example')));
    }

    #[Test]
    public function itRejectsAnUnknownRuleEvenWhenTheChannelHasACompiledPrice(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('unknown.rule');
        $this->registry->getMinutesForFinding($this->createFinding('unknown.rule', code: 'complexity.ccn'));
    }

    #[Test]
    public function itRejectsAnUnknownRuleAndChannel(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('unknown.rule');
        $this->registry->getMinutesForFinding($this->createFinding('unknown.rule'));
    }

    #[Test]
    public function itUsesBaseMinutesForFindingWithoutMetricValue(): void
    {
        $finding = $this->createFinding('complexity.ccn');

        self::assertSame(30, $this->registry->getMinutesForFinding($finding));
    }

    #[Test]
    public function itUsesBaseMinutesForFindingWithoutThreshold(): void
    {
        $finding = $this->createFinding('complexity.ccn', metricValue: 25);

        self::assertSame(30, $this->registry->getMinutesForFinding($finding));
    }

    #[Test]
    public function itGivesBaseDebtForMinorCcnOvershoot(): void
    {
        // CCN=21, threshold=20: ln(1.05)=0.049 < 1 → base * max(1, 0.049) = 30 * 1 = 30
        $finding = $this->createFinding('complexity.ccn', metricValue: 21, threshold: 20);

        $minutes = $this->registry->getMinutesForFinding($finding);

        self::assertSame(30, $minutes);
    }

    #[Test]
    public function itGivesBaseDebtForModerateCcnOvershoot(): void
    {
        // CCN=50, threshold=20: ln(2.5)=0.916 < 1 → base * max(1, 0.916) = 30 * 1 = 30
        $finding = $this->createFinding('complexity.ccn', metricValue: 50, threshold: 20);

        $minutes = $this->registry->getMinutesForFinding($finding);

        self::assertSame(30, $minutes);
    }

    #[Test]
    public function itScalesDebtAboveBaseForLargeOvershoot(): void
    {
        // CCN=60, threshold=20: ln(3.0)=1.099 > 1 → 30 * 1.099 ≈ 33
        $finding = $this->createFinding('complexity.ccn', metricValue: 60, threshold: 20);

        $minutes = $this->registry->getMinutesForFinding($finding);

        self::assertSame(33, $minutes);
    }

    #[Test]
    public function itGivesLargeDebtForExtremeOvershoot(): void
    {
        // NPath=1000000, threshold=200: ln(5000)=8.517 → 30 * 8.517 ≈ 256
        $finding = $this->createFinding('complexity.npath', metricValue: 1000000, threshold: 200);

        $minutes = $this->registry->getMinutesForFinding($finding);

        self::assertSame(256, $minutes);
    }

    #[Test]
    public function itHandlesInvertedRuleForMaintainabilityIndex(): void
    {
        // Direction is read from the declaration, not from a private copy —
        // maintainability.mi is declared Lower (a magnitude decreasing
        // below its threshold is worse), so the overshoot ratio flips.
        $registry = new RemediationTimeRegistry(
            new StubChannelDeclarationRegistry([
                'maintainability.mi' => ChannelDeclaration::magnitude(WorseDirection::Lower, SymbolLevel::Callable),
            ]),
            StubRemediationMinutes::withRealValues(),
        );

        // MI=30, threshold=50 (inverted): ratio=50/30=1.667, ln(1.667)=0.511, max(1, 0.511)=1 → 60*1=60
        $finding = $this->createFinding('maintainability.mi', metricValue: 30, threshold: 50);

        $minutes = $registry->getMinutesForFinding($finding);

        self::assertSame(60, $minutes);
    }

    #[Test]
    public function itHandlesInvertedRuleForTypeCoverage(): void
    {
        $registry = new RemediationTimeRegistry(
            new StubChannelDeclarationRegistry([
                'design.type-coverage.param' => ChannelDeclaration::magnitude(WorseDirection::Lower, SymbolLevel::Class_),
            ]),
            StubRemediationMinutes::withRealValues(),
        );

        // Type coverage=40, threshold=80 (inverted): ratio=80/40=2, ln(2)=0.693, max(1, 0.693)=1 → 15*1=15
        $finding = $this->createFinding('design.type-coverage.param', metricValue: 40, threshold: 80);

        $minutes = $registry->getMinutesForFinding($finding);

        self::assertSame(15, $minutes);
    }

    #[Test]
    public function itHandlesComputedHealthWithInvertedMetricReadFromDefinition(): void
    {
        // The computed-metric family resolves its direction from
        // ComputedMetricDefinition::$inverted, not from a metricValue <
        // threshold heuristic — modelled here by declaring the family's
        // channel Lower directly, as the real registry would for an
        // inverted definition.
        $registry = new RemediationTimeRegistry(
            new StubChannelDeclarationRegistry([
                ComputedMetricChannelFamily::OPEN_PRODUCER_RULE_NAME
                    => ChannelDeclaration::magnitude(WorseDirection::Lower, SymbolLevel::Class_),
            ]),
            StubRemediationMinutes::withRealValues(),
        );

        // health score=30 (below threshold=50): ratio=50/30=1.667, ln=0.511, max(1, 0.511)=1 → 15*1=15
        $finding = $this->createFinding(ComputedMetricChannelFamily::OPEN_PRODUCER_RULE_NAME, metricValue: 30, threshold: 50);

        $minutes = $registry->getMinutesForFinding($finding);

        self::assertSame(15, $minutes);
    }

    #[Test]
    public function itHandlesComputedHealthWithNormalMetric(): void
    {
        $registry = new RemediationTimeRegistry(
            new StubChannelDeclarationRegistry([
                ComputedMetricChannelFamily::OPEN_PRODUCER_RULE_NAME
                    => ChannelDeclaration::magnitude(WorseDirection::Higher, SymbolLevel::Class_),
            ]),
            StubRemediationMinutes::withRealValues(),
        );

        // Normal computed metric value > threshold: ratio=100/50=2, ln(2)=0.693, max(1, 0.693)=1 → 15*1=15
        $finding = $this->createFinding(ComputedMetricChannelFamily::OPEN_PRODUCER_RULE_NAME, metricValue: 100, threshold: 50);

        $minutes = $registry->getMinutesForFinding($finding);

        self::assertSame(15, $minutes);
    }

    #[Test]
    public function itUsesBaseMinutesForZeroThreshold(): void
    {
        $finding = $this->createFinding('complexity.ccn', metricValue: 25, threshold: 0);

        self::assertSame(30, $this->registry->getMinutesForFinding($finding));
    }

    #[Test]
    public function itUsesBaseMinutesForZeroMetricValue(): void
    {
        $finding = $this->createFinding('complexity.ccn', metricValue: 0, threshold: 20);

        self::assertSame(30, $this->registry->getMinutesForFinding($finding));
    }

    #[Test]
    public function itUsesBaseMinutesWhenMetricEqualsThreshold(): void
    {
        // Ratio = 1, ln(1) = 0 → base fallback
        $finding = $this->createFinding('complexity.ccn', metricValue: 20, threshold: 20);

        self::assertSame(30, $this->registry->getMinutesForFinding($finding));
    }

    #[Test]
    public function itGivesBaseMinutesForMinorOvershootOnSmallRule(): void
    {
        // Small overshoot: ratio=6/5=1.2, ln(1.2)=0.182, max(1, 0.182)=1 → 5*1=5
        $finding = $this->createFinding('code-smell.debug-code', metricValue: 6, threshold: 5);

        $minutes = $this->registry->getMinutesForFinding($finding);

        self::assertSame(5, $minutes);
    }

    /**
     * The fail-closed policy, asserted directly against a synthetic channel
     * whose declaration carries no direction — not by comparing two tables
     * that would agree from birth. A channel this happens to today is
     * `coupling.class-rank` (see the dedicated test below); this one proves
     * the policy itself, independent of any specific rule.
     */
    #[Test]
    public function itDoesNotScaleAFindingOnAChannelWhoseDeclarationCarriesNoDirection(): void
    {
        $registry = new RemediationTimeRegistry(
            new StubChannelDeclarationRegistry([
                'code-smell.goto' => ChannelDeclaration::occurrence(SymbolLevel::Callable),
            ]),
            StubRemediationMinutes::withRealValues(),
        );

        // Base for code-smell.goto is 15. A huge overshoot would scale to
        // far more than 15 if direction were assumed rather than read.
        $finding = $this->createFinding('code-smell.goto', metricValue: 1000, threshold: 1);

        self::assertSame(15, $registry->getMinutesForFinding($finding));
    }

    /**
     * Same policy, on an unregistered channel entirely (no static
     * declaration and not a resolvable computed metric) —
     * {@see ChannelDeclarationRegistryInterface::declarationFor()} returns
     * `null`, which must be treated identically to an `occurrence`
     * declaration: not scaled.
     */
    #[Test]
    public function itDoesNotScaleAFindingOnAChannelWithNoDeclarationAtAll(): void
    {
        $registry = new RemediationTimeRegistry(
            new StubChannelDeclarationRegistry(),
            StubRemediationMinutes::withRealValues(),
        );

        $finding = $this->createFinding('complexity.ccn', metricValue: 1000, threshold: 1);

        self::assertSame(30, $registry->getMinutesForFinding($finding));
    }

    /**
     * `coupling.class-rank` takes the flat base time: its declaration is
     * `occurrence` (a project-wide normalised PageRank rescaled per class
     * count is not comparable across runs — see
     * `ClassRankRule::channelDeclarations()`), so it is one of the channels
     * the fail-closed policy above applies to, even though it emits both a
     * `metricValue` and a `threshold` today.
     */
    #[Test]
    public function itTakesTheFlatBaseTimeForClassRankRegardlessOfMetricAndThreshold(): void
    {
        $registry = new RemediationTimeRegistry(
            new StubChannelDeclarationRegistry([
                'coupling.class-rank' => ChannelDeclaration::occurrence(SymbolLevel::Class_),
            ]),
            StubRemediationMinutes::withRealValues(),
        );

        $finding = $this->createFinding('coupling.class-rank', metricValue: 0.9, threshold: 0.01);

        self::assertSame(30, $registry->getMinutesForFinding($finding));
    }

    private function createFinding(
        string $ruleName,
        int|float|null $metricValue = null,
        int|float|null $threshold = null,
        ?string $code = null,
    ): Finding {
        return new Finding(
            location: new Location(RelativePath::fromString('src/Test.php'), 1),
            subject: MetricSubject::declaration(DeclarationPath::of(SymbolPath::forClass('App', 'TestClass'), RelativePath::fromString('src/Test.php'), DeclarationOrdinal::fromRank(0))),
            symbolPath: SymbolPath::forClass('App', 'TestClass'),
            ruleName: $ruleName,
            code: $code ?? $ruleName,
            message: 'Test violation',
            severity: Severity::Warning,
            metricValue: $metricValue,
            threshold: $threshold,
        );
    }
}
