<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Reporting\Unit\Formatter\Summary;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Definition\ComputedMetricDefinitionCatalogInterface;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\DrillDown\HealthScoreDrillDown;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\DrillDown\WorstClassDrillDown;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Offender\WorstOffender;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Score\DecompositionItem;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Score\HealthCoverage;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Score\HealthScore;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Metadata\HealthMetricCatalog;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Offender\WorstOffenderEvidence;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex;
use Qualimetrix\Analysis\Evidence\Prioritization\Debt\DebtCalculator;
use Qualimetrix\Analysis\Evidence\Prioritization\Debt\RemediationTimeRegistry;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Location;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Reporting\Contract\Formatting\FormatterContext;
use Qualimetrix\Reporting\Contract\Formatting\GroupBy;
use Qualimetrix\Reporting\Contract\Formatting\ReportRunFacts;
use Qualimetrix\Reporting\Contract\Report\Report;
use Qualimetrix\Reporting\Contract\Report\ReportHealth;
use Qualimetrix\Reporting\Contract\Report\ReportSelection;
use Qualimetrix\Reporting\Coverage\ReportCoverage;
use Qualimetrix\Reporting\DrillDown\FindingFilter;
use Qualimetrix\Reporting\DrillDown\OutOfScopeFindings;
use Qualimetrix\Reporting\Formatter\Detail\DetailedFindingRenderer;
use Qualimetrix\Reporting\Formatter\Summary\FindingSummaryRenderer;
use Qualimetrix\Reporting\Formatter\Summary\HealthBarRenderer;
use Qualimetrix\Reporting\Formatter\Summary\HintRenderer;
use Qualimetrix\Reporting\Formatter\Summary\OffenderListRenderer;
use Qualimetrix\Reporting\Formatter\Summary\SummaryFormatter;
use Qualimetrix\Reporting\Formatter\Summary\TopIssuesRenderer;
use Qualimetrix\Reporting\Health\HealthScoreResolver;
use Qualimetrix\Tests\Analysis\Evidence\Prioritization\Support\StubRemediationMinutes;
use Qualimetrix\Tests\Analysis\Finding\Support\StubChannelDeclarationRegistry;

#[CoversClass(SummaryFormatter::class)]
final class SummaryFormatterTest extends TestCase
{
    private SummaryFormatter $formatter;
    private FormatterContext $plainContext;

    protected function setUp(): void
    {
        $registry = new RemediationTimeRegistry(StubChannelDeclarationRegistry::alwaysHigherMagnitude(), StubRemediationMinutes::withRealValues());
        $debtCalculator = new DebtCalculator($registry);
        $hintProvider = new HealthMetricCatalog(new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Metadata\HealthDecompositionCatalog(new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Evaluation\ComputedMetricExpression()));
        $definitionCatalog = self::createStub(ComputedMetricDefinitionCatalogInterface::class);
        $namespaceDrillDown = new HealthScoreDrillDown($definitionCatalog, new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Metadata\HealthDecompositionCatalog(new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Evaluation\ComputedMetricExpression()));
        $findingFilter = new FindingFilter();
        $offenderListRenderer = new OffenderListRenderer($findingFilter, new WorstClassDrillDown());
        $this->formatter = new SummaryFormatter(
            new DetailedFindingRenderer($debtCalculator),
            new HealthBarRenderer(new HealthScoreResolver($namespaceDrillDown)),
            $offenderListRenderer,
            new TopIssuesRenderer(),
            new FindingSummaryRenderer($registry),
            new HintRenderer($offenderListRenderer),
        );
        $this->plainContext = new FormatterContext(useColor: false, terminalWidth: 120);
    }

    #[Test]
    public function itPublishesPopulationBeforeEmptyDataReturnsAndKeepsReasonsVerbose(): void
    {
        $trace = new \Qualimetrix\Analysis\Finding\Population\PopulationTrace();
        $trace->record('fixture.rule', new \Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel('fixture.channel'), \Qualimetrix\Core\Symbol\SymbolLevel::Project, \Qualimetrix\Analysis\Finding\Contract\Population\PopulationIdentity::selector('project:fixture', 'project'), 'published', 'The fixture value is absent.');
        $report = new \Qualimetrix\Reporting\Contract\Report\Report(
            fileNamespaces: \Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex::fromRepository(null),
            findings: [],
            filesAnalyzed: 0,
            filesSkipped: 0,
            duration: 0,
            population: $trace->freeze(),
        );
        $compact = $this->formatter->format($report, new FormatterContext(useColor: false))->body;
        self::assertSame(1, substr_count($compact, 'Rule population incomplete'));
        self::assertStringContainsString('project: 0 judged, 1 not judged', $compact);
        self::assertStringNotContainsString('The fixture value is absent.', $compact);
        $verbose = $this->formatter->format($report, (new FormatterContext(useColor: false, verbose: true))->withDetail(true))->body;
        self::assertStringContainsString('fixture.rule / fixture.channel (project), gate published: The fixture value is absent.', $verbose);
        self::assertStringContainsString('examples: project:fixture', $verbose);
        self::assertStringNotContainsString('metrics not collected', $compact);

        $reduced = $report->withHealth(new ReportHealth(metricsNotCollectedReason: 'only architecture rules were selected'));
        $empty = $this->formatter->format($reduced, $this->plainContext)->body;
        self::assertSame(1, substr_count($empty, 'metrics not collected: only architecture rules were selected'));
        self::assertStringContainsString('project: 0 judged, 1 not judged', $empty);
        self::assertStringContainsString('No violations found.', $empty);
    }

    #[Test]
    public function itKeepsDetailDebtAndLayerHintsWithoutMetrics(): void
    {
        self::assertFalse($this->formatter->needsMetrics());
        $finding = self::finding(new Location(RelativePath::fromString('src/A.php'), 1), SymbolPath::forClass('Shop', 'A'), 'architecture.coverage-gap', 'architecture.coverage-gap', 'Missing layer', Severity::Warning);
        $report = new Report(
            fileNamespaces: FileNamespaceIndex::fromRepository(null),
            findings: [$finding],
            filesAnalyzed: 1,
            filesSkipped: 0,
            duration: 0,
            coverage: new ReportCoverage(1, 1, 0, 0),
            health: new ReportHealth(techDebtMinutes: 15, metricsNotCollectedReason: 'only architecture rules were selected'),
        );
        $context = new FormatterContext(useColor: false, run: new ReportRunFacts(hasDeclaredLayers: true), detailLimit: 0);
        $body = $this->formatter->format($report, $context)->body;

        self::assertSame(1, substr_count($body, 'metrics not collected: only architecture rules were selected'));
        self::assertStringContainsString('Analysis complete', $body);
        self::assertStringContainsString('1 violation (1 warning) | Tech debt: 15min', $body);
        self::assertStringContainsString('debug:layer-assignment', $body);
        self::assertStringContainsString('Missing layer', $body);
        self::assertStringNotContainsString('min/kLOC', $body);
        self::assertStringNotContainsString('Top issues', $body);
    }

    #[Test]
    public function itSelectsTheWorstDetailFindingBeforeGroupingByFile(): void
    {
        $warning = self::finding(new Location(RelativePath::fromString('src/A.php'), 1), SymbolPath::forClass('Shop', 'A'), 'complexity.ccn', 'complexity.ccn', 'Hidden warning', Severity::Warning);
        $low = self::finding(new Location(RelativePath::fromString('src/B.php'), 1), SymbolPath::forClass('Shop', 'B'), 'complexity.ccn', 'complexity.ccn', 'Hidden low impact', Severity::Error);
        $high = self::finding(new Location(RelativePath::fromString('src/Z.php'), 1), SymbolPath::forClass('Shop', 'Z'), 'complexity.ccn', 'complexity.ccn', 'Shown high impact', Severity::Error);
        $ranked = [new \Qualimetrix\Analysis\Evidence\Prioritization\Impact\RankedIssue($high, 50, null, 5, 3), new \Qualimetrix\Analysis\Evidence\Prioritization\Impact\RankedIssue($low, 10, null, 5, 3)];
        $report = new \Qualimetrix\Reporting\Contract\Report\Report(
            fileNamespaces: \Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex::fromRepository(null),
            findings: [$warning, $low, $high],
            filesAnalyzed: 3,
            filesSkipped: 0,
            duration: 0,
            health: new \Qualimetrix\Reporting\Contract\Report\ReportHealth(topIssues: $ranked),
        );
        $output = $this->formatter->format($report, new FormatterContext(useColor: false, detailLimit: 1, topIssuesLimit: 0))->body;

        self::assertStringContainsString('Shown high impact', $output);
        self::assertStringNotContainsString('Hidden warning', $output);
        self::assertStringNotContainsString('Hidden low impact', $output);
        self::assertStringContainsString('... and 2 more.', $output);
    }

    #[Test]
    public function itNamesAnUncomparedEntryWithoutClaimingABreach(): void
    {
        $finding = self::finding(
            location: new Location(RelativePath::fromString('src/A.php'), 1),
            symbolPath: SymbolPath::forFile(RelativePath::fromString('src/A.php')),
            ruleName: 'code-smell.goto',
            code: 'code-smell.goto',
            message: 'Original message',
            severity: Severity::Warning,
            metricValue: 31,
            recommendation: 'Recommended repair',
        )->reportedUncompared(new \Qualimetrix\Analysis\Finding\Contract\Channel\AcceptedLevel([25.0], 1), 'analysis-incomplete');
        $output = $this->formatter->format($this->createReport(findings: [$finding]), $this->plainContext->withDetail(true))->body;
        self::assertStringContainsString('accepted at 25; not compared: analysis-incomplete', $output);
        self::assertStringNotContainsString('now 31', $output);
        $ranked = new \Qualimetrix\Analysis\Evidence\Prioritization\Impact\RankedIssue($finding, 1.0, null, 5, 1);
        $report = new Report(
            fileNamespaces: \Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex::fromRepository(null),
            findings: [$finding],
            filesAnalyzed: 1,
            filesSkipped: 0,
            duration: 0.0,
            health: new \Qualimetrix\Reporting\Contract\Report\ReportHealth(topIssues: [$ranked, $ranked]),
        );
        $topOutput = $this->formatter->format($report, new FormatterContext(useColor: false, topIssuesLimit: 1))->body;
        self::assertSame(1, substr_count($topOutput, 'accepted at 25; not compared: analysis-incomplete'));
        self::assertStringNotContainsString('now 31', $topOutput);
    }

    #[Test]
    public function itReturnsNameAsSummary(): void
    {
        self::assertSame('summary', $this->formatter->getName());
    }

    #[Test]
    public function itReturnsDefaultGroupByAsNone(): void
    {
        self::assertSame(GroupBy::None, $this->formatter->getDefaultGroupBy());
    }

    #[Test]
    public function itFormatsZeroFindings(): void
    {
        $report = $this->createReport(findings: [], filesAnalyzed: 42, duration: 1.5);

        $output = $this->formatter->format($report, $this->plainContext)->body;

        self::assertStringContainsString('Qualimetrix', $output);
        self::assertStringContainsString('42 files analyzed', $output);
        self::assertStringContainsString('1.5s', $output);
        self::assertStringContainsString('No violations found.', $output);
        self::assertStringNotContainsString('Worst namespaces', $output);
        self::assertStringNotContainsString('Worst classes', $output);
    }

    #[Test]
    public function itFormatsSingleFileWithoutNamespacesOrClasses(): void
    {
        $report = $this->createReport(
            findings: [],
            filesAnalyzed: 1,
            duration: 0.1,
            worstNamespaces: [
                new WorstOffender(
                    subject: \Qualimetrix\Core\Symbol\MetricSubject::aggregate(SymbolPath::forNamespace('App')),
                    healthOverall: 30.0,
                    label: 'Poor',
                    reason: 'test',
                    evidence: new WorstOffenderEvidence(
                        violationCount: 1,
                        classCount: 1,
                    ),
                    overallThresholds: [50.0, 30.0],
                ),
            ],
            worstClasses: [
                new WorstOffender(
                    subject: \Qualimetrix\Core\Symbol\MetricSubject::declaration(\Qualimetrix\Core\Symbol\DeclarationPath::of(SymbolPath::forClass('App', 'Foo'), RelativePath::fromString('src/Foo.php'), \Qualimetrix\Core\Symbol\DeclarationOrdinal::fromRank(0))),
                    healthOverall: 30.0,
                    label: 'Poor',
                    reason: 'test',
                    evidence: new WorstOffenderEvidence(
                        violationCount: 1,
                        classCount: 0,
                    ),
                    overallThresholds: [50.0, 30.0],
                ),
            ],
        );

        $output = $this->formatter->format($report, $this->plainContext)->body;

        self::assertStringContainsString('1 file analyzed', $output);
        self::assertStringNotContainsString('1 files', $output);
        // Both worst sections skipped for single file
        self::assertStringNotContainsString('Worst namespaces', $output);
        self::assertStringNotContainsString('Worst classes', $output);
    }

    #[Test]
    public function itFormatsWithHealthScores(): void
    {
        $report = $this->createReport(
            findings: [],
            filesAnalyzed: 100,
            duration: 5.0,
            healthScores: [
                'overall' => new HealthScore('overall', 72.0, 'Excellent', 50.0, 30.0, HealthCoverage::notApplicable('fixture: this test is not about coverage')),
                'complexity' => new HealthScore('complexity', 85.0, 'Excellent', 50.0, 25.0, HealthCoverage::notApplicable('fixture: this test is not about coverage')),
                'cohesion' => new HealthScore('cohesion', 40.0, 'Poor', 50.0, 25.0, HealthCoverage::notApplicable('fixture: this test is not about coverage'), [
                    new DecompositionItem('cohesion.tcc.avg', 'TCC (avg)', 0.3, 'above 0.5', 'higher_is_better', 'methods share few common fields'),
                ]),
            ],
        );

        $output = $this->formatter->format($report, $this->plainContext)->body;

        self::assertStringContainsString('Health', $output);
        self::assertStringContainsString('72%', $output);
        self::assertStringContainsString('Excellent', $output);
        self::assertStringContainsString('Complexity', $output);
        self::assertStringContainsString('85%', $output);
        self::assertStringContainsString('Cohesion', $output);
        self::assertStringContainsString('40%', $output);
        self::assertStringContainsString('TCC (avg)', $output);
        self::assertStringContainsString('0.3', $output);
        self::assertStringContainsString('above 0.5', $output);
    }

    #[Test]
    public function itFormatsWithWorstOffenders(): void
    {
        $report = $this->createReport(
            findings: [
                self::finding(
                    location: new Location(RelativePath::fromString('src/Service/UserService.php'), 42),
                    symbolPath: SymbolPath::forMethod('App\Service', 'UserService', 'calculate'),
                    ruleName: 'complexity.ccn',
                    code: 'complexity.ccn',
                    message: 'Too complex',
                    severity: Severity::Error,
                ),
            ],
            filesAnalyzed: 50,
            duration: 2.0,
            worstNamespaces: [
                new WorstOffender(
                    subject: \Qualimetrix\Core\Symbol\MetricSubject::aggregate(SymbolPath::forNamespace('App\Service')),
                    healthOverall: 35.0,
                    label: 'Poor',
                    reason: 'high complexity, low cohesion',
                    evidence: new WorstOffenderEvidence(
                        violationCount: 15,
                        classCount: 8,
                    ),
                    overallThresholds: [50.0, 30.0],
                ),
            ],
            worstClasses: [
                new WorstOffender(
                    subject: \Qualimetrix\Core\Symbol\MetricSubject::declaration(\Qualimetrix\Core\Symbol\DeclarationPath::of(SymbolPath::forClass('App\Service', 'UserService'), RelativePath::fromString('src/Service/UserService.php'), \Qualimetrix\Core\Symbol\DeclarationOrdinal::fromRank(0))),
                    healthOverall: 22.0,
                    label: 'Critical',
                    reason: 'high coupling',
                    evidence: new WorstOffenderEvidence(
                        violationCount: 5,
                        classCount: 0,
                    ),
                    overallThresholds: [50.0, 30.0],
                ),
            ],
        );

        $output = $this->formatter->format($report, $this->plainContext)->body;

        self::assertStringContainsString('Worst namespaces', $output);
        self::assertStringContainsString('App\Service', $output);
        self::assertStringContainsString('8 classes in subtree', $output);
        self::assertStringContainsString('15 violations', $output);

        self::assertStringContainsString('Worst classes', $output);
        self::assertStringContainsString('UserService', $output);
        self::assertStringContainsString('5 violations', $output);
    }

    #[Test]
    public function itFormatsFindingSummary(): void
    {
        $report = $this->createReport(
            findings: [
                self::finding(
                    location: new Location(RelativePath::fromString('a.php'), 1),
                    symbolPath: SymbolPath::forClass('App', 'A'),
                    ruleName: 'test',
                    code: 'test',
                    message: 'Msg1',
                    severity: Severity::Error,
                ),
                self::finding(
                    location: new Location(RelativePath::fromString('b.php'), 1),
                    symbolPath: SymbolPath::forClass('App', 'B'),
                    ruleName: 'test',
                    code: 'test',
                    message: 'Msg2',
                    severity: Severity::Warning,
                ),
            ],
            filesAnalyzed: 2,
            duration: 0.1,
            techDebtMinutes: 90,
        );

        $output = $this->formatter->format($report, $this->plainContext)->body;

        self::assertStringContainsString('2 violations', $output);
        self::assertStringContainsString('1 error', $output);
        self::assertStringContainsString('1 warning', $output);
        self::assertStringContainsString('Tech debt: 1h 30min', $output);
    }

    #[Test]
    public function itFormatsScopedReporting(): void
    {
        $report = $this->createReport(
            findings: [],
            filesAnalyzed: 5,
            duration: 0.5,
            healthScores: [
                'overall' => new HealthScore('overall', 72.0, 'Excellent', 50.0, 30.0, HealthCoverage::notApplicable('fixture: this test is not about coverage')),
            ],
        );

        $context = new FormatterContext(useColor: false, run: new ReportRunFacts(scopedReporting: true, hasDeclaredLayers: true), terminalWidth: 120);
        $output = $this->formatter->format($report, $context)->body;

        // Header annotated with scoped label
        self::assertStringContainsString('(scoped)', $output);
        // Health bars ARE shown (full graph is always available)
        self::assertStringContainsString('72%', $output);
        // Hint about scoped analysis
        self::assertStringContainsString('scoped analysis', $output);
    }

    #[Test]
    public function itFormatsMissingMetrics(): void
    {
        $report = $this->createReport(
            findings: [],
            filesAnalyzed: 10,
            duration: 0.3,
            healthScores: [],
        );

        $output = $this->formatter->format($report, $this->plainContext)->body;

        self::assertStringContainsString('Health: insufficient data', $output);
    }

    #[Test]
    public function itFormatsWithColorContainingAnsiCodes(): void
    {
        $colorContext = new FormatterContext(useColor: true, terminalWidth: 120);

        $report = $this->createReport(
            findings: [
                self::finding(
                    location: new Location(RelativePath::fromString('a.php'), 1),
                    symbolPath: SymbolPath::forClass('App', 'A'),
                    ruleName: 'test',
                    code: 'test',
                    message: 'Msg',
                    severity: Severity::Error,
                ),
            ],
            filesAnalyzed: 1,
            duration: 0.1,
        );

        $output = $this->formatter->format($report, $colorContext)->body;

        self::assertStringContainsString("\e[", $output);
        // Error summary should be bold red
        self::assertStringContainsString("\e[1;31m", $output);
    }

    #[Test]
    public function itFormatsWithoutAnsiCodesWhenColorDisabled(): void
    {
        $report = $this->createReport(
            findings: [
                self::finding(
                    location: new Location(RelativePath::fromString('a.php'), 1),
                    symbolPath: SymbolPath::forClass('App', 'A'),
                    ruleName: 'test',
                    code: 'test',
                    message: 'Msg',
                    severity: Severity::Error,
                ),
            ],
            filesAnalyzed: 1,
            duration: 0.1,
        );

        $output = $this->formatter->format($report, $this->plainContext)->body;

        self::assertStringNotContainsString("\e[", $output);
    }

    #[Test]
    public function itRendersInAsciiMode(): void
    {
        $originalEnv = getenv('QMX_ASCII');
        putenv('QMX_ASCII=1');

        try {
            $report = $this->createReport(
                findings: [],
                filesAnalyzed: 10,
                duration: 0.5,
                healthScores: [
                    'overall' => new HealthScore('overall', 72.0, 'Excellent', 50.0, 30.0, HealthCoverage::notApplicable('fixture: this test is not about coverage')),
                    'complexity' => new HealthScore('complexity', 85.0, 'Excellent', 50.0, 25.0, HealthCoverage::notApplicable('fixture: this test is not about coverage')),
                ],
            );

            $output = $this->formatter->format($report, $this->plainContext)->body;

            $unicodeLines = explode("\n", $output);
            $output = \Qualimetrix\Reporting\Formatter\Prose\ProseText::publish($output, \Qualimetrix\Reporting\Formatter\Prose\GlyphMode::Ascii)->body;
            $asciiLines = explode("\n", $output);
            foreach ($unicodeLines as $line => $unicode) {
                self::assertSame(mb_strpos($unicode, '%'), mb_strpos($asciiLines[$line], '%'));
            }
            self::assertStringContainsString('#', $output);
            self::assertStringNotContainsString('█', $output);
            self::assertStringNotContainsString('░', $output);
        } finally {
            if ($originalEnv === false) {
                putenv('QMX_ASCII');
            } else {
                putenv('QMX_ASCII=' . $originalEnv);
            }
        }
    }

    #[Test]
    public function itShowsHintsForFindings(): void
    {
        $report = $this->createReport(
            findings: [
                self::finding(
                    location: new Location(RelativePath::fromString('a.php'), 1),
                    symbolPath: SymbolPath::forClass('App', 'A'),
                    ruleName: 'test',
                    code: 'test',
                    message: 'Msg',
                    severity: Severity::Error,
                ),
            ],
            filesAnalyzed: 1,
            duration: 0.1,
        );

        $output = $this->formatter->format($report, $this->plainContext)->body;

        self::assertStringContainsString('--detail', $output);
    }

    #[Test]
    public function itShowsDrillDownHintForWorstOffender(): void
    {
        $report = $this->createReport(
            findings: [],
            filesAnalyzed: 10,
            duration: 0.5,
            healthScores: [
                'overall' => new HealthScore('overall', 72.0, 'Excellent', 50.0, 30.0, HealthCoverage::notApplicable('fixture: this test is not about coverage')),
            ],
            worstNamespaces: [
                new WorstOffender(
                    subject: \Qualimetrix\Core\Symbol\MetricSubject::aggregate(SymbolPath::forNamespace('App\Service')),
                    healthOverall: 35.0,
                    label: 'Poor',
                    reason: 'high complexity',
                    evidence: new WorstOffenderEvidence(
                        violationCount: 5,
                        classCount: 3,
                    ),
                    overallThresholds: [50.0, 30.0],
                ),
            ],
        );

        $output = $this->formatter->format($report, $this->plainContext)->body;

        // Uses single quotes for shell escaping
        self::assertStringContainsString("--namespace='subtree:App\\Service'", $output);
    }

    #[Test]
    public function itAppliesNamespaceFilterBoundaryAware(): void
    {
        $offenderMatch = new WorstOffender(
            subject: \Qualimetrix\Core\Symbol\MetricSubject::aggregate(SymbolPath::forNamespace('App\Payment\Gateway')),
            healthOverall: 30.0,
            label: 'Poor',
            reason: 'test',
            evidence: new WorstOffenderEvidence(
                violationCount: 3,
                classCount: 2,
            ),
            overallThresholds: [50.0, 30.0],
        );

        $offenderNoMatch = new WorstOffender(
            subject: \Qualimetrix\Core\Symbol\MetricSubject::aggregate(SymbolPath::forNamespace('App\PaymentGateway')),
            healthOverall: 25.0,
            label: 'Critical',
            reason: 'test',
            evidence: new WorstOffenderEvidence(
                violationCount: 5,
                classCount: 4,
            ),
            overallThresholds: [50.0, 30.0],
        );

        $report = $this->createReport(
            findings: [],
            filesAnalyzed: 50,
            duration: 1.0,
            healthScores: [
                'overall' => new HealthScore('overall', 72.0, 'Excellent', 50.0, 30.0, HealthCoverage::notApplicable('fixture: this test is not about coverage')),
            ],
            worstNamespaces: [$offenderMatch, $offenderNoMatch],
        );

        $context = new FormatterContext(useColor: false, namespace: \Qualimetrix\Tests\Core\Unit\Pattern\NamespacePatternStub::subtree('App\Payment'), terminalWidth: 120);
        $output = $this->formatter->format($report, $context)->body;

        self::assertStringContainsString('App\Payment\Gateway', $output);
        self::assertStringNotContainsString('App\PaymentGateway', $output);
    }

    #[Test]
    public function itAppliesNamespaceFilterToFindings(): void
    {
        $report = $this->createReport(
            findings: [
                self::finding(
                    location: new Location(RelativePath::fromString('a.php'), 1),
                    symbolPath: SymbolPath::forClass('App\Service', 'UserService'),
                    ruleName: 'test',
                    code: 'test',
                    message: 'In scope',
                    severity: Severity::Error,
                ),
                self::finding(
                    location: new Location(RelativePath::fromString('b.php'), 1),
                    symbolPath: SymbolPath::forClass('App\Controller', 'HomeController'),
                    ruleName: 'test',
                    code: 'test',
                    message: 'Out of scope',
                    severity: Severity::Warning,
                ),
            ],
            filesAnalyzed: 10,
            duration: 0.5,
        );

        $context = new FormatterContext(useColor: false, namespace: \Qualimetrix\Tests\Core\Unit\Pattern\NamespacePatternStub::subtree('App\Service'), terminalWidth: 120);
        $output = $this->formatter->format($this->selected($report, $context), $context)->body;

        // Only 1 finding in scope; the other is named as outside it
        self::assertStringContainsString('1 violation in this scope (1 error)', $output);
        self::assertStringContainsString('1 outside it (1 warning) decide the exit code', $output);
    }

    #[Test]
    public function itAppliesClassFilterToFindings(): void
    {
        $report = $this->createReport(
            findings: [
                self::finding(
                    location: new Location(RelativePath::fromString('a.php'), 1),
                    symbolPath: SymbolPath::forMethod('App\Service', 'UserService', 'calculate'),
                    ruleName: 'test',
                    code: 'test',
                    message: 'Match',
                    severity: Severity::Error,
                ),
                self::finding(
                    location: new Location(RelativePath::fromString('b.php'), 1),
                    symbolPath: SymbolPath::forClass('App\Service', 'OrderService'),
                    ruleName: 'test',
                    code: 'test',
                    message: 'No match',
                    severity: Severity::Warning,
                ),
            ],
            filesAnalyzed: 10,
            duration: 0.5,
        );

        $context = new FormatterContext(useColor: false, class: 'App\Service\UserService', terminalWidth: 120);
        $output = $this->formatter->format($this->selected($report, $context), $context)->body;

        self::assertStringContainsString('1 violation in this scope (1 error)', $output);
        self::assertStringContainsString('1 outside it (1 warning) decide the exit code', $output);
    }

    #[Test]
    public function itShowsNoFindingsInScopeMessage(): void
    {
        $report = $this->createReport(
            findings: [
                self::finding(
                    location: new Location(RelativePath::fromString('a.php'), 1),
                    symbolPath: SymbolPath::forClass('App\Other', 'Foo'),
                    ruleName: 'test',
                    code: 'test',
                    message: 'Msg',
                    severity: Severity::Error,
                ),
            ],
            filesAnalyzed: 10,
            duration: 0.5,
        );

        $context = new FormatterContext(useColor: false, namespace: \Qualimetrix\Tests\Core\Unit\Pattern\NamespacePatternStub::subtree('App\Service'), terminalWidth: 120);
        $output = $this->formatter->format($this->selected($report, $context), $context)->body;

        self::assertStringContainsString('No violations in this scope.', $output);
    }

    #[Test]
    public function itAppliesClassFilterWithExactMatch(): void
    {
        $offenderMatch = new WorstOffender(
            subject: \Qualimetrix\Core\Symbol\MetricSubject::declaration(\Qualimetrix\Core\Symbol\DeclarationPath::of(SymbolPath::forClass('App\Service', 'UserService'), RelativePath::fromString('src/Service/UserService.php'), \Qualimetrix\Core\Symbol\DeclarationOrdinal::fromRank(0))),
            healthOverall: 22.0,
            label: 'Critical',
            reason: 'test',
            evidence: new WorstOffenderEvidence(
                violationCount: 5,
                classCount: 0,
            ),
            overallThresholds: [50.0, 30.0],
        );

        $offenderNoMatch = new WorstOffender(
            subject: \Qualimetrix\Core\Symbol\MetricSubject::declaration(\Qualimetrix\Core\Symbol\DeclarationPath::of(SymbolPath::forClass('App\Service', 'OrderService'), RelativePath::fromString('src/Service/OrderService.php'), \Qualimetrix\Core\Symbol\DeclarationOrdinal::fromRank(0))),
            healthOverall: 30.0,
            label: 'Poor',
            reason: 'test',
            evidence: new WorstOffenderEvidence(
                violationCount: 3,
                classCount: 0,
            ),
            overallThresholds: [50.0, 30.0],
        );

        $report = $this->createReport(
            findings: [],
            filesAnalyzed: 10,
            duration: 0.5,
            healthScores: [
                'overall' => new HealthScore('overall', 72.0, 'Excellent', 50.0, 30.0, HealthCoverage::notApplicable('fixture: this test is not about coverage')),
            ],
            worstClasses: [$offenderMatch, $offenderNoMatch],
        );

        $userServiceCanonical = $offenderMatch->symbolPath->toString();
        $context = new FormatterContext(useColor: false, class: $userServiceCanonical, terminalWidth: 120);
        $output = $this->formatter->format($report, $context)->body;

        self::assertStringContainsString('UserService', $output);
        self::assertStringNotContainsString('OrderService', $output);
    }

    #[Test]
    public function itShowsPlusNMoreForTruncatedList(): void
    {
        $offenders = [];
        for ($i = 0; $i < 5; $i++) {
            $offenders[] = new WorstOffender(
                subject: \Qualimetrix\Core\Symbol\MetricSubject::aggregate(SymbolPath::forNamespace('App\Ns' . $i)),
                healthOverall: 20.0 + $i * 5,
                label: 'Poor',
                reason: 'test',
                evidence: new WorstOffenderEvidence(
                    violationCount: $i + 1,
                    classCount: $i + 2,
                ),
                overallThresholds: [50.0, 30.0],
            );
        }

        $report = $this->createReport(
            findings: [],
            filesAnalyzed: 50,
            duration: 1.0,
            healthScores: [
                'overall' => new HealthScore('overall', 60.0, 'Fair', 50.0, 30.0, HealthCoverage::notApplicable('fixture: this test is not about coverage')),
            ],
            worstNamespaces: $offenders,
        );

        $output = $this->formatter->format($report, $this->plainContext)->body;

        // First 3 shown
        self::assertStringContainsString('App\Ns0', $output);
        self::assertStringContainsString('App\Ns1', $output);
        self::assertStringContainsString('App\Ns2', $output);
        // 4th and 5th not shown
        self::assertStringNotContainsString('App\Ns3', $output);
        self::assertStringNotContainsString('App\Ns4', $output);
        // "+2 more" shown
        self::assertStringContainsString('+2 more', $output);
    }

    #[Test]
    public function itShowsNoPlusMoreForExactly3Offenders(): void
    {
        $offenders = [];
        for ($i = 0; $i < 3; $i++) {
            $offenders[] = new WorstOffender(
                subject: \Qualimetrix\Core\Symbol\MetricSubject::aggregate(SymbolPath::forNamespace('App\Ns' . $i)),
                healthOverall: 20.0 + $i * 5,
                label: 'Poor',
                reason: 'test',
                evidence: new WorstOffenderEvidence(
                    violationCount: 1,
                    classCount: 1,
                ),
                overallThresholds: [50.0, 30.0],
            );
        }

        $report = $this->createReport(
            findings: [],
            filesAnalyzed: 50,
            duration: 1.0,
            healthScores: [
                'overall' => new HealthScore('overall', 60.0, 'Fair', 50.0, 30.0, HealthCoverage::notApplicable('fixture: this test is not about coverage')),
            ],
            worstNamespaces: $offenders,
        );

        $output = $this->formatter->format($report, $this->plainContext)->body;

        self::assertStringNotContainsString('+', $output);
    }

    #[Test]
    public function itDoesNotShowZeroTechDebt(): void
    {
        $report = $this->createReport(
            findings: [
                self::finding(
                    location: new Location(RelativePath::fromString('a.php'), 1),
                    symbolPath: SymbolPath::forClass('App', 'A'),
                    ruleName: 'test',
                    code: 'test',
                    message: 'Msg',
                    severity: Severity::Warning,
                ),
            ],
            filesAnalyzed: 1,
            duration: 0.1,
            techDebtMinutes: 0,
        );

        $output = $this->formatter->format($report, $this->plainContext)->body;

        self::assertStringNotContainsString('Tech debt', $output);
    }

    #[Test]
    public function itAlwaysShowsHtmlHint(): void
    {
        // Even without health scores
        $report = $this->createReport(findings: [], filesAnalyzed: 10, duration: 0.5);

        $output = $this->formatter->format($report, $this->plainContext)->body;

        self::assertStringContainsString('--format=html', $output);
    }

    #[Test]
    public function itShowsScopedReportingHint(): void
    {
        $report = $this->createReport(findings: [], filesAnalyzed: 5, duration: 0.5);

        $context = new FormatterContext(useColor: false, run: new ReportRunFacts(scopedReporting: true, hasDeclaredLayers: true), terminalWidth: 120);
        $output = $this->formatter->format($report, $context)->body;

        self::assertStringContainsString('scoped analysis', $output);
    }

    #[Test]
    public function itAnnotatesHeaderWithNamespaceFilter(): void
    {
        $report = $this->createReport(findings: [], filesAnalyzed: 10, duration: 0.5);

        $context = new FormatterContext(useColor: false, namespace: \Qualimetrix\Tests\Core\Unit\Pattern\NamespacePatternStub::subtree('App\Service'), terminalWidth: 120);
        $output = $this->formatter->format($report, $context)->body;

        self::assertStringContainsString('[namespace: subtree:App\Service]', $output);
    }

    #[Test]
    public function itAnnotatesHeaderWithClassFilter(): void
    {
        $report = $this->createReport(findings: [], filesAnalyzed: 10, duration: 0.5);

        $context = new FormatterContext(useColor: false, class: 'App\Service\UserService', terminalWidth: 120);
        $output = $this->formatter->format($report, $context)->body;

        self::assertStringContainsString('[class: App\Service\UserService]', $output);
    }

    #[Test]
    public function itRendersNanScoreAsDash(): void
    {
        $report = $this->createReport(
            findings: [],
            filesAnalyzed: 10,
            duration: 0.5,
            healthScores: [
                'overall' => new HealthScore('overall', \NAN, 'Unknown', 50.0, 30.0, HealthCoverage::notApplicable('fixture: this test is not about coverage')),
            ],
        );

        $output = $this->formatter->format($report, $this->plainContext)->body;

        self::assertStringContainsString('—%', $output);
        self::assertStringNotContainsString('NAN', $output);
    }

    #[Test]
    public function itColorsScoreBoundaryAtWarningThreshold(): void
    {
        $colorContext = new FormatterContext(useColor: true, terminalWidth: 120);

        // Score exactly at warning threshold (50.0) should be yellow (not green)
        $report = $this->createReport(
            findings: [],
            filesAnalyzed: 10,
            duration: 0.5,
            healthScores: [
                'overall' => new HealthScore('overall', 50.0, 'Poor', 50.0, 30.0, HealthCoverage::notApplicable('fixture: this test is not about coverage')),
            ],
        );

        $output = $this->formatter->format($report, $colorContext)->body;

        // Yellow = \e[33m, Green = \e[32m
        // 50.0 is NOT > 50.0, so should be yellow
        self::assertStringContainsString("\e[33m50%\e[0m", $output);
    }

    #[Test]
    public function itColorsScoreGreenAboveWarningThreshold(): void
    {
        $colorContext = new FormatterContext(useColor: true, terminalWidth: 120);

        $report = $this->createReport(
            findings: [],
            filesAnalyzed: 10,
            duration: 0.5,
            healthScores: [
                'overall' => new HealthScore('overall', 50.1, 'Fair', 50.0, 30.0, HealthCoverage::notApplicable('fixture: this test is not about coverage')),
            ],
        );

        $output = $this->formatter->format($report, $colorContext)->body;

        // 50.1 > 50.0 → green
        self::assertStringContainsString("\e[32m", $output);
    }

    #[Test]
    public function itColorsScoreRedAtErrorThreshold(): void
    {
        $colorContext = new FormatterContext(useColor: true, terminalWidth: 120);

        $report = $this->createReport(
            findings: [],
            filesAnalyzed: 10,
            duration: 0.5,
            healthScores: [
                'overall' => new HealthScore('overall', 30.0, 'Poor', 50.0, 30.0, HealthCoverage::notApplicable('fixture: this test is not about coverage')),
            ],
        );

        $output = $this->formatter->format($report, $colorContext)->body;

        // 30.0 is NOT > 30.0 → red
        self::assertStringContainsString("\e[31m30%\e[0m", $output);
    }

    #[Test]
    public function itShowsTechDebtInScopedMode(): void
    {
        $report = $this->createReport(
            findings: [
                self::finding(
                    location: new Location(RelativePath::fromString('a.php'), 1),
                    symbolPath: SymbolPath::forClass('App\Service', 'Foo'),
                    ruleName: 'complexity.ccn',
                    code: 'complexity.ccn',
                    message: 'Msg',
                    severity: Severity::Error,
                ),
                self::finding(
                    location: new Location(RelativePath::fromString('b.php'), 1),
                    symbolPath: SymbolPath::forClass('App\Service', 'Bar'),
                    ruleName: 'coupling.cbo',
                    code: 'coupling.cbo',
                    message: 'Msg',
                    severity: Severity::Error,
                ),
            ],
            filesAnalyzed: 10,
            duration: 0.5,
            techDebtMinutes: 120,
        );

        $context = new FormatterContext(useColor: false, namespace: \Qualimetrix\Tests\Core\Unit\Pattern\NamespacePatternStub::subtree('App\Service'), terminalWidth: 120);
        $output = $this->formatter->format($report, $context)->body;

        // Scoped tech debt computed from filtered findings (30min + 45min = 1h 15min)
        self::assertStringContainsString('Tech debt: 1h 15min', $output);
    }

    #[Test]
    public function itShowsTechDebtInClassScopedMode(): void
    {
        $report = $this->createReport(
            findings: [
                self::finding(
                    location: new Location(RelativePath::fromString('a.php'), 1),
                    symbolPath: SymbolPath::forMethod('App\Service', 'UserService', 'calculate'),
                    ruleName: 'design.god-class',
                    code: 'design.god-class',
                    message: 'God class',
                    severity: Severity::Error,
                ),
                self::finding(
                    location: new Location(RelativePath::fromString('b.php'), 1),
                    symbolPath: SymbolPath::forClass('App\Service', 'OrderService'),
                    ruleName: 'coupling.cbo',
                    code: 'coupling.cbo',
                    message: 'Out of scope',
                    severity: Severity::Error,
                ),
            ],
            filesAnalyzed: 10,
            duration: 0.5,
        );

        $context = new FormatterContext(useColor: false, class: 'App\Service\UserService', terminalWidth: 120);
        $output = $this->formatter->format($this->selected($report, $context), $context)->body;

        // Only god-class finding matches (120min = 2h)
        self::assertStringContainsString('Tech debt: 2h', $output);
        self::assertStringContainsString('1 violation', $output);
    }

    #[Test]
    public function itHidesTechDebtInScopedModeWithNoFindings(): void
    {
        $report = $this->createReport(
            findings: [
                self::finding(
                    location: new Location(RelativePath::fromString('a.php'), 1),
                    symbolPath: SymbolPath::forClass('App\Other', 'Foo'),
                    ruleName: 'test',
                    code: 'test',
                    message: 'Msg',
                    severity: Severity::Error,
                ),
            ],
            filesAnalyzed: 10,
            duration: 0.5,
            techDebtMinutes: 120,
        );

        $context = new FormatterContext(useColor: false, namespace: \Qualimetrix\Tests\Core\Unit\Pattern\NamespacePatternStub::subtree('App\Service'), terminalWidth: 120);
        $output = $this->formatter->format($this->selected($report, $context), $context)->body;

        // No findings in scope, so no tech debt line
        self::assertStringNotContainsString('Tech debt', $output);
    }

    #[Test]
    public function itAppendsFindingSectionInDetailMode(): void
    {
        $report = $this->createReport(
            findings: [
                self::finding(
                    location: new Location(RelativePath::fromString('src/Foo.php'), 10),
                    symbolPath: SymbolPath::forClass('App', 'Foo'),
                    ruleName: 'complexity.ccn',
                    code: 'complexity.ccn',
                    message: 'Cyclomatic complexity is 15',
                    severity: Severity::Error,
                    recommendation: 'Cyclomatic complexity: 15 (threshold: 10) — too many code paths',
                ),
            ],
            filesAnalyzed: 1,
            duration: 0.1,
        );

        $context = new FormatterContext(useColor: false, terminalWidth: 120, detailLimit: 0);
        $output = $this->formatter->format($report, $context)->body;

        // Should contain summary section
        self::assertStringContainsString('1 violation', $output);

        // Should contain detailed findings section
        self::assertStringContainsString('Violations', $output);
        self::assertStringContainsString('src/Foo.php (1 violation)', $output);
        self::assertStringContainsString('too many code paths', $output);
        self::assertStringContainsString('[complexity.ccn]', $output);
        self::assertStringContainsString('ERROR', $output);
    }

    #[Test]
    public function itDoesNotShowDetailForEmptyReport(): void
    {
        $report = $this->createReport(
            findings: [],
            filesAnalyzed: 10,
            duration: 0.5,
        );

        $context = new FormatterContext(useColor: false, terminalWidth: 120, detailLimit: 0);
        $output = $this->formatter->format($report, $context)->body;

        self::assertStringNotContainsString('Violations', $output);
        self::assertStringContainsString('No violations found.', $output);
    }

    #[Test]
    public function itShowsScopedFindingsOnlyInDetailWithNamespaceFilter(): void
    {
        // Findings are pre-filtered by CheckFindingProjection before reaching the formatter.
        // Only in-scope findings are included in the report.
        $report = $this->createReport(
            findings: [
                self::finding(
                    location: new Location(RelativePath::fromString('a.php'), 1),
                    symbolPath: SymbolPath::forClass('App\Service', 'UserService'),
                    ruleName: 'test',
                    code: 'test',
                    message: 'In scope',
                    severity: Severity::Error,
                ),
            ],
            filesAnalyzed: 10,
            duration: 0.5,
        );

        $context = new FormatterContext(useColor: false, namespace: \Qualimetrix\Tests\Core\Unit\Pattern\NamespacePatternStub::subtree('App\Service'), terminalWidth: 120, detailLimit: 0);
        $output = $this->formatter->format($report, $context)->body;

        self::assertStringContainsString('In scope', $output);
        self::assertStringNotContainsString('Out of scope', $output);
    }

    #[Test]
    public function itDoesNotShowDetailHintWhenDetailActive(): void
    {
        $report = $this->createReport(
            findings: [
                self::finding(
                    location: new Location(RelativePath::fromString('a.php'), 1),
                    symbolPath: SymbolPath::forClass('App', 'A'),
                    ruleName: 'test',
                    code: 'test',
                    message: 'Msg',
                    severity: Severity::Error,
                ),
            ],
            filesAnalyzed: 1,
            duration: 0.1,
        );

        $context = new FormatterContext(useColor: false, terminalWidth: 120, detailLimit: 0);
        $output = $this->formatter->format($report, $context)->body;

        // Should NOT hint --detail since we're already in detail mode
        self::assertStringNotContainsString('--detail to', $output);
    }

    #[Test]
    public function itShowsNamespaceHealthScoresWhenFilteringByNamespace(): void
    {
        $nsPath = SymbolPath::forNamespace('App\Service');
        $nsMetrics = \Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag::fromArray([
            'health.overall' => 45.0,
            'health.complexity' => 60.0,
            'health.cohesion' => 30.0,
            'health.coupling' => 55.0,
            'health.typing' => 70.0,
            'health.maintainability' => 50.0,
            'size.class-count' => 5,
        ]);

        $metrics = self::createStub(\Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricRepositoryInterface::class);
        $metrics->method('has')->willReturnCallback(
            static fn(SymbolPath $sp): bool => $sp->toCanonical() === $nsPath->toCanonical(),
        );
        $metrics->method('get')->willReturnCallback(
            static fn(SymbolPath $sp): \Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag => $sp->toCanonical() === $nsPath->toCanonical()
                ? $nsMetrics
                : new \Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag(),
        );
        $metrics->method('all')->willReturnCallback(
            static fn(\Qualimetrix\Core\Symbol\SymbolLevel $level): array => $level === \Qualimetrix\Core\Symbol\SymbolLevel::Namespace_
                ? [new \Qualimetrix\Core\Symbol\SymbolInfo($nsPath, \Qualimetrix\Core\Path\RelativePath::fromString('src/Service'), 0)]
                : [],
        );

        $report = new Report(
            fileNamespaces: \Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex::fromRepository($metrics),
            findings: [],
            filesAnalyzed: 50,
            filesSkipped: 0,
            duration: 1.0,
            metrics: $metrics,
            health: new \Qualimetrix\Reporting\Contract\Report\ReportHealth(summary: new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Summary\HealthSummary([
                'overall' => new HealthScore('overall', 72.0, 'Fair', 50.0, 30.0, HealthCoverage::notApplicable('fixture: this test is not about coverage')),
                'complexity' => new HealthScore('complexity', 85.0, 'Excellent', 50.0, 25.0, HealthCoverage::notApplicable('fixture: this test is not about coverage')),
            ], [], [])),
        );

        $context = new FormatterContext(useColor: false, namespace: \Qualimetrix\Tests\Core\Unit\Pattern\NamespacePatternStub::subtree('App\Service'), terminalWidth: 120);
        $output = $this->formatter->format($report, $context)->body;

        // Should show namespace-level score (45%) not project-level (72%)
        self::assertStringContainsString('45%', $output);
        self::assertStringNotContainsString('72%', $output);
        // Should show namespace-level dimension scores
        self::assertStringContainsString('60%', $output); // complexity
        self::assertStringContainsString('30%', $output); // cohesion
    }

    #[Test]
    public function itSelectsReportWorstClassesWithoutRebuildingFromMetrics(): void
    {
        $classPath = SymbolPath::forClass('App\Service', 'UserService');
        $classMetrics = \Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag::fromArray([
            'health.overall' => 25.0,
            'health.complexity' => 20.0,
            'health.cohesion' => 15.0,
        ]);

        $nsPath = SymbolPath::forNamespace('App\Service');
        $nsMetrics = \Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag::fromArray([
            'health.overall' => 40.0,
            'health.complexity' => 50.0,
        ]);

        $metrics = self::createStub(\Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricRepositoryInterface::class);
        $metrics->method('has')->willReturnCallback(
            static fn(SymbolPath $sp): bool => $sp->toCanonical() === $nsPath->toCanonical(),
        );
        $metrics->method('get')->willReturnCallback(
            static fn(SymbolPath $sp): \Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag => match ($sp->toCanonical()) {
                $nsPath->toCanonical() => $nsMetrics,
                $classPath->toCanonical() => $classMetrics,
                default => new \Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag(),
            },
        );
        $subject = \Qualimetrix\Core\Symbol\MetricSubject::declaration(\Qualimetrix\Core\Symbol\DeclarationPath::of($classPath, \Qualimetrix\Core\Path\RelativePath::fromString('src/Service/UserService.php'), \Qualimetrix\Core\Symbol\DeclarationOrdinal::fromRank(0)));
        $metrics->method('allClassDeclarations')->willReturn([new \Qualimetrix\Core\Symbol\SymbolInfo($subject, \Qualimetrix\Core\Path\RelativePath::fromString('src/Service/UserService.php'), 1)]);
        $metrics->method('getSubject')->willReturn($classMetrics);

        $report = new Report(
            fileNamespaces: \Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex::fromRepository($metrics),
            findings: [],
            filesAnalyzed: 50,
            filesSkipped: 0,
            duration: 1.0,
            metrics: $metrics,
            health: new \Qualimetrix\Reporting\Contract\Report\ReportHealth(summary: new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Summary\HealthSummary([
                'overall' => new HealthScore('overall', 72.0, 'Fair', 50.0, 30.0, HealthCoverage::notApplicable('fixture: this test is not about coverage')),
            ], [], [new WorstOffender(
                $subject,
                42.0,
                'Poor',
                'carried reason',
                new WorstOffenderEvidence(2, 0, ['size.method-count' => 32], ['complexity' => 20.0, 'cohesion' => 15.0]),
                [50.0, 30.0],
            )])),
        );

        $context = new FormatterContext(useColor: false, namespace: \Qualimetrix\Tests\Core\Unit\Pattern\NamespacePatternStub::subtree('App\Service'), terminalWidth: 120);
        $output = $this->formatter->format($report, $context)->body;

        // Namespace selection reads the complete report snapshot.
        self::assertStringContainsString('UserService', $output);
        self::assertStringContainsString('Worst classes', $output);
    }

    #[Test]
    public function itFallsBackToProjectWhenNoNsMetricsForNamespaceFilter(): void
    {
        $metrics = self::createStub(\Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricRepositoryInterface::class);
        $metrics->method('has')->willReturn(false);
        $metrics->method('get')->willReturn(new \Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag());
        $metrics->method('all')->willReturn([]);

        $report = new Report(
            fileNamespaces: \Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex::fromRepository($metrics),
            findings: [],
            filesAnalyzed: 50,
            filesSkipped: 0,
            duration: 1.0,
            metrics: $metrics,
            health: new \Qualimetrix\Reporting\Contract\Report\ReportHealth(summary: new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Summary\HealthSummary([
                'overall' => new HealthScore('overall', 72.0, 'Fair', 50.0, 30.0, HealthCoverage::notApplicable('fixture: this test is not about coverage')),
            ], [], [])),
        );

        $context = new FormatterContext(useColor: false, namespace: \Qualimetrix\Tests\Core\Unit\Pattern\NamespacePatternStub::subtree('App\NonExistent'), terminalWidth: 120);
        $output = $this->formatter->format($report, $context)->body;

        // No health data for non-existent namespace — shows "insufficient data"
        self::assertStringContainsString('Health: insufficient data', $output);
        self::assertStringNotContainsString('72%', $output);
    }

    #[Test]
    public function itShowsRemainingCountOnDetailTruncation(): void
    {
        $findings = [];
        for ($i = 0; $i < 8; $i++) {
            $findings[] = self::finding(
                location: new Location(RelativePath::fromString('src/File' . $i . '.php'), $i + 1),
                symbolPath: SymbolPath::forClass('App', 'Class' . $i),
                ruleName: 'complexity.ccn',
                code: 'complexity.ccn',
                message: 'Too complex #' . $i,
                severity: Severity::Error,
                recommendation: 'Cyclomatic complexity too high #' . $i,
            );
        }

        $report = $this->createReport(
            findings: $findings,
            filesAnalyzed: 8,
            duration: 0.5,
        );

        $context = new FormatterContext(useColor: false, terminalWidth: 120, detailLimit: 5);
        $output = $this->formatter->format($report, $context)->body;

        // Should show truncation message: 8 total - 5 shown = 3 remaining
        self::assertStringContainsString('... and 3 more. Use --detail=all', $output);
    }

    #[Test]
    public function itIncludesAllRulesInDebtBreakdownWhenDetailLimitTruncates(): void
    {
        $findings = [];

        // 3 findings of rule A
        for ($i = 0; $i < 3; $i++) {
            $findings[] = self::finding(
                location: new Location(RelativePath::fromString('src/Foo' . $i . '.php'), 10),
                symbolPath: SymbolPath::forClass('App', 'Foo' . $i),
                ruleName: 'complexity.ccn',
                code: 'complexity.ccn',
                message: 'Complex',
                severity: Severity::Error,
            );
        }

        // 1 finding of rule B (will be beyond detailLimit=2)
        $findings[] = self::finding(
            location: new Location(RelativePath::fromString('src/Bar.php'), 5),
            symbolPath: SymbolPath::forClass('App', 'Bar'),
            ruleName: 'cohesion.lcom',
            code: 'cohesion.lcom',
            message: 'LCOM high',
            severity: Severity::Warning,
        );

        $report = $this->createReport(findings: $findings, filesAnalyzed: 4, duration: 0.01);
        $context = new FormatterContext(useColor: false, terminalWidth: 120, detailLimit: 2);
        $output = $this->formatter->format($report, $context)->body;

        // Debt breakdown must show ALL rules, not just those within the display limit
        self::assertStringContainsString('Technical debt by rule:', $output);
        self::assertStringContainsString('complexity.ccn', $output);
        self::assertStringContainsString('cohesion.lcom', $output);
        // Finding counts in breakdown must reflect all findings
        self::assertStringContainsString('3 violations', $output);
        self::assertStringContainsString('1 violation)', $output);
    }

    /**
     */
    #[Test]
    public function itCutsTheDetailListAfterSortingIt(): void
    {
        // Producer order: the warning first; the cut must still keep the error.
        $report = $this->createReport(
            findings: [
                self::finding(
                    location: new Location(RelativePath::fromString('src/Z.php'), 1),
                    symbolPath: SymbolPath::forClass('App', 'Z'),
                    ruleName: 'complexity.ccn',
                    code: 'complexity.ccn',
                    message: 'late',
                    severity: Severity::Warning,
                ),
                self::finding(
                    location: new Location(RelativePath::fromString('src/A.php'), 1),
                    symbolPath: SymbolPath::forClass('App', 'A'),
                    ruleName: 'cohesion.lcom',
                    code: 'cohesion.lcom',
                    message: 'early',
                    severity: Severity::Error,
                ),
            ],
            filesAnalyzed: 2,
        );
        $context = new FormatterContext(
            useColor: false,
            groupBy: GroupBy::Severity,
            terminalWidth: 120,
            detailLimit: 1,
            isGroupByExplicit: true,
        );

        $output = $this->formatter->format($report, $context)->body;
        $listing = (string) strstr((string) strstr($output, 'Violations'), 'Technical debt by rule:', true);

        self::assertStringContainsString('Errors (1)', $listing);
        self::assertStringNotContainsString('Warnings', $listing);
        self::assertStringContainsString('... and 1 more', $output);
    }

    /**
     * Narrows a report the way the presenter does before any formatter runs:
     * the findings become the selection, and what it left out is counted.
     */
    private function selected(Report $report, FormatterContext $context): Report
    {
        $selected = (new FindingFilter())->filterFindings($report->findings, $context, FileNamespaceIndex::fromRepository($report->metrics));

        return new Report(
            fileNamespaces: \Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex::fromRepository(null),
            findings: $selected,
            filesAnalyzed: $report->filesAnalyzed,
            filesSkipped: $report->filesSkipped,
            duration: $report->duration,
            selection: new ReportSelection(outOfScope: OutOfScopeFindings::between($report->findings, $selected)),
            health: new \Qualimetrix\Reporting\Contract\Report\ReportHealth(summary: new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Summary\HealthSummary($report->healthScores, $report->worstNamespaces, $report->worstClasses), techDebtMinutes: $report->techDebtMinutes),
        );
    }

    /**
     * @param list<Finding> $findings
     * @param array<string, HealthScore> $healthScores
     * @param list<WorstOffender> $worstNamespaces
     * @param list<WorstOffender> $worstClasses
     */
    private function createReport(
        array $findings = [],
        int $filesAnalyzed = 0,
        float $duration = 0.0,
        array $healthScores = [],
        array $worstNamespaces = [],
        array $worstClasses = [],
        int $techDebtMinutes = 0,
    ): Report {
        $errorCount = 0;
        $warningCount = 0;

        foreach ($findings as $v) {
            if ($v->severity === Severity::Error) {
                $errorCount++;
            } else {
                $warningCount++;
            }
        }

        return new Report(
            fileNamespaces: \Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex::fromRepository(null),
            findings: $findings,
            filesAnalyzed: $filesAnalyzed,
            filesSkipped: 0,
            duration: $duration,
            health: new \Qualimetrix\Reporting\Contract\Report\ReportHealth(summary: new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Summary\HealthSummary($healthScores, $worstNamespaces, $worstClasses), techDebtMinutes: $techDebtMinutes),
        );
    }

    /** @param list<\Qualimetrix\Analysis\Finding\Contract\Location> $relatedLocations */
    private static function finding(\Qualimetrix\Analysis\Finding\Contract\Location $location, \Qualimetrix\Core\Symbol\SymbolPath $symbolPath, string $ruleName, string $code, string $message, \Qualimetrix\Analysis\Finding\Contract\Severity $severity, int|float|null $metricValue = null, array $relatedLocations = [], ?string $recommendation = null, int|float|null $threshold = null, ?\Qualimetrix\Core\Symbol\SymbolPath $dependencyTarget = null, ?\Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType $dependencyType = null, ?\Qualimetrix\Analysis\Finding\Contract\Channel\AcceptedLevel $acceptedLevel = null, ?\Qualimetrix\Analysis\Finding\Contract\OccurrenceKey $occurrenceKey = null, ?\Qualimetrix\Core\Symbol\MetricSubject $subject = null): Finding
    {
        $subject ??= match ($symbolPath->getType()) {
            \Qualimetrix\Core\Symbol\SymbolType::File, \Qualimetrix\Core\Symbol\SymbolType::Namespace_, \Qualimetrix\Core\Symbol\SymbolType::Project => \Qualimetrix\Core\Symbol\MetricSubject::aggregate($symbolPath),
            default => \Qualimetrix\Core\Symbol\MetricSubject::declaration(\Qualimetrix\Core\Symbol\DeclarationPath::of($symbolPath, $location->file ?? \Qualimetrix\Core\Path\RelativePath::fromString('tests/Reporting/fixture.php'), \Qualimetrix\Core\Symbol\DeclarationOrdinal::fromRank(0))),
        };
        return new Finding(location: $location, subject: $subject, symbolPath: $symbolPath, ruleName: $ruleName, code: $code, message: $message, severity: $severity, metricValue: $metricValue, relatedLocations: $relatedLocations, recommendation: $recommendation, threshold: $threshold, dependencyTarget: $dependencyTarget, dependencyType: $dependencyType, acceptedLevel: $acceptedLevel, occurrenceKey: $occurrenceKey);
    }

    #[Test]
    public function itShowsBothNonfailureAbsencesBeforeReturningWithoutScores(): void
    {
        $summary = new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Evaluation\ComputedMetricEvaluationSummary([
            new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Evaluation\ComputedMetricValueAbsence(
                'computed.custom',
                \Qualimetrix\Core\Symbol\SymbolLevel::Project,
                2,
                1,
                ['missing.input'],
                [\Qualimetrix\Core\Symbol\MetricSubject::aggregate(\Qualimetrix\Core\Symbol\SymbolPath::forProject())],
            ),
        ]);
        $report = new Report(
            fileNamespaces: \Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex::fromRepository(null),
            findings: [],
            filesAnalyzed: 1,
            filesSkipped: 0,
            duration: 0.0,
            computedMetricEvaluation: $summary,
        );
        $body = $this->formatter->format($report, new FormatterContext(useColor: false))->body;
        self::assertStringContainsString('Computed metric computed.custom (project): not measured', $body);
        self::assertStringContainsString('missing keys [missing.input] for 2 subject(s)', $body);
        self::assertStringContainsString('no value for 1 subject(s)', $body);
        $withScores = new \Qualimetrix\Reporting\Contract\Report\Report(
            fileNamespaces: \Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex::fromRepository(null),
            findings: [],
            filesAnalyzed: 1,
            filesSkipped: 0,
            duration: 0.0,
            computedMetricEvaluation: $summary,
            health: new \Qualimetrix\Reporting\Contract\Report\ReportHealth(summary: new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Summary\HealthSummary([
                'overall' => new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Score\HealthScore('overall', 0.0, 'Critical', 50.0, 25.0, \Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Score\HealthCoverage::notApplicable('composes dimensions')),
            ], [], [])),
        );
        $alongside = $this->formatter->format($withScores, new FormatterContext(useColor: false))->body;
        self::assertStringContainsString('missing keys [missing.input] for 2 subject(s)', $alongside);
        self::assertStringContainsString('no value for 1 subject(s)', $alongside);
        $expected = 'Computed metric computed.custom (project): not measured — missing keys [missing.input] for 2 subject(s); no value for 1 subject(s); examples: project:';
        self::assertContains($expected, explode("\n", $body));
        self::assertContains($expected, explode("\n", $alongside));
        self::assertSame(1, substr_count($body, 'Computed metric computed.custom'));
        self::assertSame(1, substr_count($alongside, 'Computed metric computed.custom'));

    }

}
