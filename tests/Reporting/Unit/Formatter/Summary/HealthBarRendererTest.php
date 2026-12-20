<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Reporting\Unit\Formatter\Summary;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Definition\ComputedMetricDefinitionCatalogInterface;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\DrillDown\HealthScoreDrillDown;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Score\CoverageUnit;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Score\DecompositionItem;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Score\HealthCoverage;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Score\HealthScore;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricRepositoryInterface;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\SymbolInfo;
use Qualimetrix\Core\Symbol\SymbolLevel;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Reporting\Contract\Formatting\FormatterContext;
use Qualimetrix\Reporting\Contract\Report\Report;
use Qualimetrix\Reporting\Formatter\Ansi\AnsiColor;
use Qualimetrix\Reporting\Formatter\Summary\HealthBarRenderer;
use Qualimetrix\Reporting\Health\HealthScoreResolver;

#[CoversClass(HealthBarRenderer::class)]
final class HealthBarRendererTest extends TestCase
{
    private HealthBarRenderer $renderer;
    private AnsiColor $color;

    protected function setUp(): void
    {
        $resolver = new HealthScoreResolver(new HealthScoreDrillDown(self::createStub(ComputedMetricDefinitionCatalogInterface::class), new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Metadata\HealthDecompositionCatalog(new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Evaluation\ComputedMetricExpression())));
        $this->renderer = new HealthBarRenderer($resolver);
        $this->color = new AnsiColor(false);
    }

    #[Test]
    public function itRendersInsufficientDataWhenNoScores(): void
    {
        $report = $this->createReport();
        $lines = [];

        $this->renderer->render($report, new FormatterContext(), $this->color, 80, $lines);

        $output = implode("\n", $lines);
        self::assertStringContainsString('Health: insufficient data', $output);
    }

    #[Test]
    public function itRendersOverallAndDimensions(): void
    {
        $report = $this->createReport(healthScores: [
            'overall' => new HealthScore('overall', 75.3, 'Acceptable', 60.0, 30.0, HealthCoverage::notApplicable('fixture: this test is not about coverage')),
            'complexity' => new HealthScore('complexity', 82.0, 'Good', 60.0, 30.0, HealthCoverage::notApplicable('fixture: this test is not about coverage')),
            'coupling' => new HealthScore('coupling', 45.5, 'Needs work', 60.0, 30.0, HealthCoverage::notApplicable('fixture: this test is not about coverage')),
        ]);
        $lines = [];

        $this->renderer->render($report, new FormatterContext(), $this->color, 80, $lines);

        $output = implode("\n", $lines);
        self::assertStringContainsString('Health', $output);
        self::assertStringContainsString('75.3%', $output);
        self::assertStringContainsString('Acceptable', $output);
        self::assertStringContainsString('Complexity', $output);
        self::assertStringContainsString('82%', $output);
        self::assertStringContainsString('Coupling', $output);
        self::assertStringContainsString('45.5%', $output);
    }

    #[Test]
    public function itRendersBoundaryScoreZero(): void
    {
        $report = $this->createReport(healthScores: [
            'overall' => new HealthScore('overall', 0.0, 'Critical', 60.0, 30.0, HealthCoverage::notApplicable('fixture: this test is not about coverage')),
        ]);
        $lines = [];

        $this->renderer->render($report, new FormatterContext(), $this->color, 80, $lines);

        $output = implode("\n", $lines);
        self::assertStringContainsString('0%', $output);
        self::assertStringContainsString('Critical', $output);
    }

    #[Test]
    public function itRendersBoundaryScoreHundred(): void
    {
        $report = $this->createReport(healthScores: [
            'overall' => new HealthScore('overall', 100.0, 'Excellent', 60.0, 30.0, HealthCoverage::notApplicable('fixture: this test is not about coverage')),
        ]);
        $lines = [];

        $this->renderer->render($report, new FormatterContext(), $this->color, 80, $lines);

        $output = implode("\n", $lines);
        self::assertStringContainsString('100%', $output);
    }

    #[Test]
    public function itRendersNanScoreHandled(): void
    {
        $report = $this->createReport(healthScores: [
            'overall' => new HealthScore('overall', \NAN, 'N/A', 60.0, 30.0, HealthCoverage::notApplicable('fixture: this test is not about coverage')),
        ]);
        $lines = [];

        $this->renderer->render($report, new FormatterContext(), $this->color, 80, $lines);

        $output = implode("\n", $lines);
        // NaN formatted as dash
        self::assertStringContainsString('—%', $output);
    }

    #[Test]
    public function itRendersAsciiBar(): void
    {
        $report = $this->createReport(healthScores: [
            'overall' => new HealthScore('overall', 50.0, 'Needs work', 60.0, 30.0, HealthCoverage::notApplicable('fixture: this test is not about coverage')),
        ]);
        $lines = [];

        $this->renderer->render($report, new FormatterContext(), $this->color, 80, $lines);

        $output = implode("\n", $lines);
        $output = \Qualimetrix\Reporting\Formatter\Prose\ProseText::publish($output, \Qualimetrix\Reporting\Formatter\Prose\GlyphMode::Ascii)->body;
        self::assertStringContainsString('#', $output);
        self::assertStringContainsString('.', $output);
    }

    #[Test]
    public function itRendersUnicodeBar(): void
    {
        $report = $this->createReport(healthScores: [
            'overall' => new HealthScore('overall', 50.0, 'Needs work', 60.0, 30.0, HealthCoverage::notApplicable('fixture: this test is not about coverage')),
        ]);
        $lines = [];

        $this->renderer->render($report, new FormatterContext(), $this->color, 80, $lines);

        $output = implode("\n", $lines);
        self::assertStringContainsString('█', $output);
        self::assertStringContainsString('░', $output);
    }

    #[Test]
    public function itRendersNullScoreDimensionShowsNA(): void
    {
        $report = $this->createReport(healthScores: [
            'overall' => new HealthScore('overall', 80.0, 'Good', 60.0, 30.0, HealthCoverage::notApplicable('fixture: this test is not about coverage')),
            'typing' => new HealthScore('typing', null, 'No classes analyzed', 80.0, 50.0, HealthCoverage::notApplicable('fixture: this test is not about coverage')),
        ]);
        $lines = [];

        $this->renderer->render($report, new FormatterContext(), $this->color, 80, $lines);

        $output = implode("\n", $lines);
        self::assertStringContainsString('Typing', $output);
        self::assertStringContainsString('N/A', $output);
    }

    #[Test]
    public function itRendersNarrowTerminalSkipsBars(): void
    {
        $report = $this->createReport(healthScores: [
            'overall' => new HealthScore('overall', 70.0, 'Acceptable', 60.0, 30.0, HealthCoverage::notApplicable('fixture: this test is not about coverage')),
            'complexity' => new HealthScore('complexity', 85.0, 'Good', 60.0, 30.0, HealthCoverage::notApplicable('fixture: this test is not about coverage')),
        ]);
        $lines = [];

        // Terminal width < 80 => no bars for dimensions
        $this->renderer->render($report, new FormatterContext(), $this->color, 60, $lines);

        $output = implode("\n", $lines);
        self::assertStringContainsString('Complexity', $output);
        self::assertStringContainsString('85%', $output);
        // Dimension lines should not contain bar characters
        $dimensionLines = array_filter($lines, static fn(string $l): bool => str_contains($l, 'Complexity'));
        foreach ($dimensionLines as $line) {
            self::assertStringNotContainsString('█', $line);
            self::assertStringNotContainsString('░', $line);
        }
    }

    #[Test]
    public function itRendersNamespaceHeader(): void
    {
        $report = $this->createReport(healthScores: [
            'overall' => new HealthScore('overall', 60.0, 'Needs work', 60.0, 30.0, HealthCoverage::notApplicable('fixture: this test is not about coverage')),
        ]);
        $lines = [];

        $context = new FormatterContext(namespace: \Qualimetrix\Tests\Core\Unit\Pattern\NamespacePatternStub::subtree('App\\Service'));
        $this->renderer->render($report, $context, $this->color, 80, $lines);

        $output = implode("\n", $lines);
        self::assertStringContainsString('[namespace: subtree:App\\Service]', $output);
    }

    #[Test]
    public function itRendersClassHeader(): void
    {
        $report = $this->createReport(healthScores: [
            'overall' => new HealthScore('overall', 60.0, 'Needs work', 60.0, 30.0, HealthCoverage::notApplicable('fixture: this test is not about coverage')),
        ]);
        $lines = [];

        $context = new FormatterContext(class: 'App\\Service\\UserService');
        $this->renderer->render($report, $context, $this->color, 80, $lines);

        $output = implode("\n", $lines);
        self::assertStringContainsString('[class: App\\Service\\UserService]', $output);
    }

    #[Test]
    public function itRendersDecompositionItems(): void
    {
        $decomposition = [
            new DecompositionItem(
                metricKey: 'avg_ccn',
                humanName: 'Avg CCN',
                value: 12.5,
                goodValue: '≤ 5',
                direction: 'lower',
                explanation: 'Average cyclomatic complexity per method',
            ),
        ];

        $report = $this->createReport(healthScores: [
            'overall' => new HealthScore('overall', 40.0, 'Poor', 60.0, 30.0, HealthCoverage::notApplicable('fixture: this test is not about coverage')),
            'complexity' => new HealthScore('complexity', 35.0, 'Poor', 60.0, 30.0, HealthCoverage::notApplicable('fixture: this test is not about coverage'), $decomposition),
        ]);
        $lines = [];

        $this->renderer->render($report, new FormatterContext(), $this->color, 80, $lines);

        $output = implode("\n", $lines);
        self::assertStringContainsString('↳', $output);
        self::assertStringContainsString('Avg CCN', $output);
        self::assertStringContainsString('12.5', $output);
        self::assertStringContainsString('≤ 5', $output);
        self::assertStringContainsString('Average cyclomatic complexity per method', $output);
    }

    #[Test]
    public function itRendersScaleExplanationWhenDifferentThresholds(): void
    {
        $report = $this->createReport(healthScores: [
            'overall' => new HealthScore('overall', 70.0, 'Acceptable', 60.0, 30.0, HealthCoverage::notApplicable('fixture: this test is not about coverage')),
            'complexity' => new HealthScore('complexity', 85.0, 'Good', 60.0, 30.0, HealthCoverage::notApplicable('fixture: this test is not about coverage')),
            'typing' => new HealthScore('typing', 75.0, 'Needs work', 80.0, 50.0, HealthCoverage::notApplicable('fixture: this test is not about coverage')),
        ]);
        $lines = [];

        $this->renderer->render($report, new FormatterContext(), $this->color, 80, $lines);

        $output = implode("\n", $lines);
        self::assertStringContainsString('Labels reflect per-dimension scales', $output);
    }

    #[Test]
    public function itRendersNoScaleExplanationWhenSameThresholds(): void
    {
        $report = $this->createReport(healthScores: [
            'overall' => new HealthScore('overall', 70.0, 'Acceptable', 60.0, 30.0, HealthCoverage::notApplicable('fixture: this test is not about coverage')),
            'complexity' => new HealthScore('complexity', 85.0, 'Good', 60.0, 30.0, HealthCoverage::notApplicable('fixture: this test is not about coverage')),
            'coupling' => new HealthScore('coupling', 65.0, 'Acceptable', 60.0, 30.0, HealthCoverage::notApplicable('fixture: this test is not about coverage')),
        ]);
        $lines = [];

        $this->renderer->render($report, new FormatterContext(), $this->color, 80, $lines);

        $output = implode("\n", $lines);
        self::assertStringNotContainsString('Labels reflect per-dimension scales', $output);
    }

    #[Test]
    public function itRendersC2DeltaLargeExplains(): void
    {
        [$report, $context] = $this->createC2DeltaFixture(
            overallScore: 75.0,
            flatScore: 50.0,
        );
        $lines = [];

        $this->renderer->render($report, $context, $this->color, 80, $lines);

        $output = implode("\n", $lines);
        self::assertStringNotContainsString('direct classes:', $output);
        self::assertStringNotContainsString('sub-namespaces raise the score', $output);
    }

    #[Test]
    public function itRendersC2DeltaMediumShowsCompact(): void
    {
        [$report, $context] = $this->createC2DeltaFixture(
            overallScore: 75.0,
            flatScore: 68.0,
        );
        $lines = [];

        $this->renderer->render($report, $context, $this->color, 80, $lines);

        $output = implode("\n", $lines);
        self::assertStringNotContainsString('(direct:', $output);
        self::assertStringNotContainsString('sub-namespaces raise the score', $output);
    }

    #[Test]
    public function itRendersC2DeltaSmallHidden(): void
    {
        [$report, $context] = $this->createC2DeltaFixture(
            overallScore: 75.0,
            flatScore: 73.0,
        );
        $lines = [];

        $this->renderer->render($report, $context, $this->color, 80, $lines);

        $output = implode("\n", $lines);
        // Delta is 2 (<=5), so no hint at all
        self::assertStringNotContainsString('direct', $output);
    }

    #[Test]
    public function itRendersOnlyOverallWithoutException(): void
    {
        $report = $this->createReport(healthScores: [
            'overall' => new HealthScore('overall', 90.0, 'Excellent', 60.0, 30.0, HealthCoverage::notApplicable('fixture: this test is not about coverage')),
        ]);
        $lines = [];

        $this->renderer->render($report, new FormatterContext(), $this->color, 80, $lines);

        // Only overall, no dimensions => should still render and end with empty line
        $output = implode("\n", $lines);
        self::assertStringContainsString('90%', $output);
        self::assertNotEmpty($lines);
        self::assertSame('', $lines[\count($lines) - 1]);
    }

    /**
     * Verifies bar fill character count for a known score.
     */
    #[Test]
    public function itCalculatesBarWidthCorrectly(): void
    {
        // At terminal width 80, barWidth = max(20, min(30, 80-50)) = 30
        // Score 50% => filled = round(50/100 * 30) = 15
        $report = $this->createReport(healthScores: [
            'overall' => new HealthScore('overall', 50.0, 'Needs work', 60.0, 30.0, HealthCoverage::notApplicable('fixture: this test is not about coverage')),
        ]);
        $lines = [];

        $this->renderer->render($report, new FormatterContext(), $this->color, 80, $lines);

        $healthLine = $lines[0];
        // Count the visible fill and empty characters.
        if (preg_match('/([█░]{20,})/u', $healthLine, $matches) !== 1) {
            self::fail('Bar pattern not found in: ' . $healthLine);
        }
        $bar = $matches[1];
        self::assertSame(30, mb_strlen($bar));
        self::assertSame(15, substr_count($bar, '█'));
        self::assertSame(15, substr_count($bar, '░'));
    }

    /**
     * @return array<string, array{float, string}>
     */
    public static function colorRangeProvider(): array
    {
        return [
            'green score above warning' => [75.0, 'green'],
            'yellow score between warning and error' => [45.0, 'yellow'],
            'red score below error' => [20.0, 'red'],
        ];
    }

    #[DataProvider('colorRangeProvider')]
    #[Test]
    public function itColorsScoreByRange(float $score, string $expectedColor): void
    {
        $ansiColor = new AnsiColor(true);
        $resolver = new HealthScoreResolver(new HealthScoreDrillDown(self::createStub(ComputedMetricDefinitionCatalogInterface::class), new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Metadata\HealthDecompositionCatalog(new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Evaluation\ComputedMetricExpression())));
        $renderer = new HealthBarRenderer($resolver);

        $report = $this->createReport(healthScores: [
            'overall' => new HealthScore('overall', $score, 'Test', 60.0, 30.0, HealthCoverage::notApplicable('fixture: this test is not about coverage')),
        ]);
        $lines = [];

        $renderer->render($report, new FormatterContext(), $ansiColor, 80, $lines);

        $output = implode("\n", $lines);
        $ansiCodes = ['green' => "\e[32m", 'yellow' => "\e[33m", 'red' => "\e[31m"];
        self::assertStringContainsString($ansiCodes[$expectedColor], $output);
    }

    #[Test]
    public function itRendersNegativeScoreTreatedAsZero(): void
    {
        $report = $this->createReport(healthScores: [
            'overall' => new HealthScore('overall', -10.0, 'Critical', 60.0, 30.0, HealthCoverage::notApplicable('fixture: this test is not about coverage')),
        ]);
        $lines = [];

        $this->renderer->render($report, new FormatterContext(), $this->color, 80, $lines);

        $healthLine = $lines[0];
        // Negative score: filled = max(0, min(30, round(-10/100*30))) = 0
        if (preg_match('/([█░]{20,})/u', $healthLine, $matches) !== 1) {
            self::fail('Bar pattern not found in: ' . $healthLine);
        }
        self::assertSame(0, substr_count($matches[1], '█'));
    }

    #[Test]
    public function itRendersInfiniteScoreHandled(): void
    {
        $report = $this->createReport(healthScores: [
            'overall' => new HealthScore('overall', \INF, 'N/A', 60.0, 30.0, HealthCoverage::notApplicable('fixture: this test is not about coverage')),
        ]);
        $lines = [];

        $this->renderer->render($report, new FormatterContext(), $this->color, 80, $lines);

        $output = implode("\n", $lines);
        self::assertStringContainsString('—%', $output);
    }

    #[Test]
    public function itRendersIntegerScoreOmittingDecimal(): void
    {
        $report = $this->createReport(healthScores: [
            'overall' => new HealthScore('overall', 80.0, 'Good', 60.0, 30.0, HealthCoverage::notApplicable('fixture: this test is not about coverage')),
        ]);
        $lines = [];

        $this->renderer->render($report, new FormatterContext(), $this->color, 80, $lines);

        $output = implode("\n", $lines);
        // Integer value should not show .0
        self::assertStringContainsString('80%', $output);
        self::assertStringNotContainsString('80.0%', $output);
    }

    /**
     * Creates a fixture for C2 delta hint tests.
     *
     * Sets up a metric repository with a namespace that has health scores,
     * so the resolver finds subtree scores and the renderer can compare them
     * with the flat (direct) health.overall score.
     *
     * @return array{Report, FormatterContext}
     */
    /**
     * Creates a fixture for C2 delta hint tests.
     *
     * Sets up two namespaces: parent (App\Service) with flatScore and
     * a child (App\Service\Payment) with a score that, combined, yields
     * the desired overallScore as a weighted average.
     *
     * @return array{Report, FormatterContext}
     */
    private function createC2DeltaFixture(float $overallScore, float $flatScore): array
    {
        $nsPath = SymbolPath::forNamespace('App\\Service');
        $childPath = SymbolPath::forNamespace('App\\Service\\Payment');

        // Parent namespace: flat score with 5 classes
        $parentBag = MetricBag::fromArray([
            'health.overall' => $flatScore,
            'size.class-count.sum' => 5,
        ]);

        // Calculate child score so the weighted average = overallScore
        // weighted avg = (flatScore*5 + childScore*5) / 10 = overallScore
        // childScore = 2*overallScore - flatScore
        $childScore = 2.0 * $overallScore - $flatScore;

        $childBag = MetricBag::fromArray([
            'health.overall' => $childScore,
            'size.class-count.sum' => 5,
        ]);

        $nsInfo = new SymbolInfo($nsPath, RelativePath::fromString('src/Service'), null);
        $childInfo = new SymbolInfo($childPath, RelativePath::fromString('src/Service/Payment'), null);

        $metrics = self::createStub(MetricRepositoryInterface::class);
        $metrics->method('all')
            ->willReturnCallback(static fn(SymbolLevel $level): array => $level === SymbolLevel::Namespace_
                ? [$nsInfo, $childInfo]
                : []);
        $metrics->method('get')
            ->willReturnCallback(static fn(SymbolPath $path): MetricBag => match ($path->toCanonical()) {
                $nsPath->toCanonical() => $parentBag,
                $childPath->toCanonical() => $childBag,
                default => new MetricBag(),
            });

        $report = new Report(
            fileNamespaces: \Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex::fromRepository($metrics),
            findings: [],
            filesAnalyzed: 10,
            filesSkipped: 0,
            duration: 1.0,
            metrics: $metrics,
            health: new \Qualimetrix\Reporting\Contract\Report\ReportHealth(summary: new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Summary\HealthSummary([
                'overall' => new HealthScore('overall', $overallScore, 'Acceptable', 60.0, 30.0, HealthCoverage::notApplicable('fixture: this test is not about coverage')),
            ], [], [])),
        );

        $context = new FormatterContext(namespace: \Qualimetrix\Tests\Core\Unit\Pattern\NamespacePatternStub::exact('App\\Service'));

        return [$report, $context];
    }

    /**
     * ADR 0062: coverage is published alongside the score. The default format
     * showed the bar, the number and the label, and nothing about the share —
     * a score over a tenth of the classes was indistinguishable from one over
     * all of them on the surface most readers see.
     */
    #[Test]
    public function itPrintsWhatShareOfTheSubjectEachScoreWasComputedOver(): void
    {
        $report = $this->createReport(healthScores: [
            'overall' => new HealthScore('overall', 75.3, 'Acceptable', 60.0, 30.0, HealthCoverage::notApplicable('composes the other dimensions')),
            'cohesion' => new HealthScore('cohesion', 82.9, 'Excellent', 60.0, 30.0, HealthCoverage::over(0, 10, CoverageUnit::Classes, 'cohesion.tcc.count')),
        ]);
        $lines = [];

        $this->renderer->render($report, new FormatterContext(), $this->color, 80, $lines);

        $output = implode("\n", $lines);
        self::assertStringContainsString('not measured 0/10 classes', $output);
        self::assertStringContainsString('coverage: not applicable — composes the other dimensions', $output);
    }

    /**
     * A namespace drill-down gives every dimension the same reason, and six
     * copies of one sentence is how a published statement stops being read.
     * Said once it is still said — unlike the terminal-width test this replaces.
     */
    #[Test]
    public function itSaysOneSharedCoverageStatementOnce(): void
    {
        $reason = 'a subtree score is a class-weighted mean of namespace scores';
        $report = $this->createReport(healthScores: [
            'overall' => new HealthScore('overall', 75.3, 'Acceptable', 60.0, 30.0, HealthCoverage::notApplicable($reason)),
            'complexity' => new HealthScore('complexity', 82.0, 'Good', 60.0, 30.0, HealthCoverage::notApplicable($reason)),
            'cohesion' => new HealthScore('cohesion', 45.5, 'Needs work', 60.0, 30.0, HealthCoverage::notApplicable($reason)),
        ]);
        $lines = [];

        $this->renderer->render($report, new FormatterContext(), $this->color, 80, $lines);

        self::assertSame(1, substr_count(implode("\n", $lines), $reason));
    }

    /**
     * @param array<string, HealthScore> $healthScores
     */
    private function createReport(array $healthScores = []): Report
    {
        return new Report(
            fileNamespaces: \Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex::fromRepository(null),
            findings: [],
            filesAnalyzed: 10,
            filesSkipped: 0,
            duration: 1.0,
            health: new \Qualimetrix\Reporting\Contract\Report\ReportHealth(summary: new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Summary\HealthSummary($healthScores, [], [])),
        );
    }

    #[Test]
    public function itShowsNullableOverallAndInputWithoutManufacturingZero(): void
    {
        $coverage = \Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Score\HealthCoverage::over(0, 2, \Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Score\CoverageUnit::Classes, 'cohesion.tcc.count');
        $report = $this->createReport(healthScores: [
            'overall' => new HealthScore('overall', null, 'Not measured', 50.0, 25.0, HealthCoverage::notApplicable('composes dimensions')),
            'cohesion' => new HealthScore('cohesion', null, 'Not measured', 50.0, 25.0, $coverage, [
                new DecompositionItem('cohesion.tcc.avg', 'TCC', null, '> 0.5', 'higher', '', $coverage),
            ]),
        ]);
        $lines = [];
        $this->renderer->render($report, new FormatterContext(useColor: false), $this->color, 120, $lines);
        $body = implode("\n", $lines);
        self::assertStringContainsString('Health Not measured', $body);
        self::assertStringContainsString('TCC: not measured 0/2', $body);
        self::assertStringNotContainsString('0.0%', $body);
    }

}
