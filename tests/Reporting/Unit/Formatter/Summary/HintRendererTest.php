<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Reporting\Unit\Formatter\Summary;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Definition\ComputedMetricDefinitionCatalogInterface;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\DrillDown\WorstClassDrillDown;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Offender\WorstOffender;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Score\HealthCoverage;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Score\HealthScore;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Offender\WorstOffenderEvidence;
use Qualimetrix\Analysis\Evidence\Prioritization\Impact\RankedIssue;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Location;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\ProductIdentity;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\MetricSubject;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Reporting\Contract\Formatting\FormatterContext;
use Qualimetrix\Reporting\Contract\Formatting\ReportRunFacts;
use Qualimetrix\Reporting\Contract\Report\Report;
use Qualimetrix\Reporting\Contract\Report\ReportHealth;
use Qualimetrix\Reporting\DrillDown\FindingFilter;
use Qualimetrix\Reporting\Formatter\Ansi\AnsiColor;
use Qualimetrix\Reporting\Formatter\Summary\HintRenderer;
use Qualimetrix\Reporting\Formatter\Summary\OffenderListRenderer;

#[CoversClass(HintRenderer::class)]
final class HintRendererTest extends TestCase
{
    private HintRenderer $renderer;
    private AnsiColor $color;

    protected function setUp(): void
    {
        $definitionCatalog = self::createStub(ComputedMetricDefinitionCatalogInterface::class);
        $offenderList = new OffenderListRenderer(new FindingFilter(), new WorstClassDrillDown());
        $this->renderer = new HintRenderer($offenderList);
        $this->color = new AnsiColor(false);
    }

    /** @return iterable<string, array{string, string}> */
    public static function shellNamespaceCases(): iterable
    {
        yield 'global' => ['', 'regex:^$'];
        yield 'backslash' => ['Shop\\Cart', 'subtree:Shop\\Cart'];
        yield 'apostrophe and metacharacters' => ["Shop'\$(touch NOT_EXECUTED);(Cart)", "subtree:Shop'\$(touch NOT_EXECUTED);(Cart)"];
    }

    #[Test]
    #[DataProvider('shellNamespaceCases')]
    public function itProducesAPasteableNamespaceHint(string $namespace, string $selector): void
    {
        $offender = new WorstOffender(\Qualimetrix\Core\Symbol\MetricSubject::aggregate(SymbolPath::forNamespace($namespace)), 40.0, 'Needs work', 'Fixture', new WorstOffenderEvidence(1, 1, [], [], null), [50.0, 30.0]);
        $score = new HealthScore('overall', 40.0, 'Needs work', 60.0, 30.0, HealthCoverage::notApplicable('fixture'));
        $report = new Report(
            fileNamespaces: \Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex::fromRepository(null),
            findings: [],
            filesAnalyzed: 1,
            filesSkipped: 0,
            duration: 0,
            health: new \Qualimetrix\Reporting\Contract\Report\ReportHealth(summary: new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Summary\HealthSummary(['overall' => $score], [$offender], [])),
        );
        $lines = [];
        $this->renderer->render($report, new FormatterContext(), $this->color, $lines);
        preg_match('/(--namespace=.+?) to drill down/', implode("\n", $lines), $match);
        self::assertArrayHasKey(1, $match);
        $process = new \Symfony\Component\Process\Process(['sh', '-c', 'printf "%s" ' . $match[1]]);
        $process->run();
        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        self::assertSame('--namespace=' . $selector, $process->getOutput());
    }

    #[Test]
    public function itShowsHintDetailWhenNotInDetailMode(): void
    {
        // Report must be non-empty (has findings) for --detail hint to appear
        $finding = new Finding(
            location: new Location(RelativePath::fromString('src/Service.php'), 10),
            subject: MetricSubject::declaration(DeclarationPath::of(SymbolPath::forClass('App\\Service', 'Service'), RelativePath::fromString('src/Service.php'), DeclarationOrdinal::fromRank(0))),
            symbolPath: SymbolPath::forClass('App\\Service', 'Service'),
            ruleName: 'complexity.ccn',
            code: 'complexity.ccn',
            message: 'Test',
            severity: Severity::Error,
        );

        $report = new Report(
            fileNamespaces: \Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex::fromRepository(null),
            findings: [$finding],
            filesAnalyzed: 1,
            filesSkipped: 0,
            duration: 1.0,
        );

        $context = new FormatterContext();
        $lines = [];

        $this->renderer->render($report, $context, $this->color, $lines);

        $output = implode("\n", $lines);
        // `--detail` switches the section on under a cap; "top" would claim a
        // ranking, and `--top` is a different option that does rank.
        self::assertStringContainsString('--detail to list violations (up to 200; --detail=all for every one)', $output);
        self::assertStringNotContainsString('top', $output);
    }

    #[Test]
    public function itHidesHintDetailInDetailMode(): void
    {
        $finding = new Finding(
            location: new Location(RelativePath::fromString('src/Service.php'), 10),
            subject: MetricSubject::declaration(DeclarationPath::of(SymbolPath::forClass('App\\Service', 'Service'), RelativePath::fromString('src/Service.php'), DeclarationOrdinal::fromRank(0))),
            symbolPath: SymbolPath::forClass('App\\Service', 'Service'),
            ruleName: 'complexity.ccn',
            code: 'complexity.ccn',
            message: 'Test',
            severity: Severity::Error,
        );

        $report = new Report(
            fileNamespaces: \Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex::fromRepository(null),
            findings: [$finding],
            filesAnalyzed: 1,
            filesSkipped: 0,
            duration: 1.0,
        );

        $context = new FormatterContext(detailLimit: 200);
        $lines = [];

        $this->renderer->render($report, $context, $this->color, $lines);

        $output = implode("\n", $lines);
        self::assertStringNotContainsString('--detail', $output);
    }

    #[Test]
    public function itShowsHintForScopedReporting(): void
    {
        $report = $this->createNonEmptyReport();
        $context = new FormatterContext(run: new ReportRunFacts(scopedReporting: true, hasDeclaredLayers: true));
        $lines = [];

        $this->renderer->render($report, $context, $this->color, $lines);

        $output = implode("\n", $lines);
        self::assertStringContainsString('scoped analysis', $output);
        self::assertStringContainsString('violations filtered to changed files only', $output);
    }

    #[Test]
    public function itShowsProjectLevelDrillDownHint(): void
    {
        $worstNs = new WorstOffender(
            subject: \Qualimetrix\Core\Symbol\MetricSubject::aggregate(SymbolPath::forNamespace('App\\Service')),
            healthOverall: 40.0,
            label: 'Poor',
            reason: 'Many violations',
            evidence: new WorstOffenderEvidence(
                violationCount: 10,
                classCount: 5,
            ),
            overallThresholds: [50.0, 30.0],
        );

        $report = new Report(
            fileNamespaces: \Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex::fromRepository(null),
            findings: [],
            filesAnalyzed: 10,
            filesSkipped: 0,
            duration: 1.0,
            health: new \Qualimetrix\Reporting\Contract\Report\ReportHealth(summary: new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Summary\HealthSummary([
                'overall' => new HealthScore('overall', 60.0, 'Needs work', 60.0, 30.0, HealthCoverage::notApplicable('fixture: this test is not about coverage')),
            ], [$worstNs], [])),
        );

        $context = new FormatterContext();
        $lines = [];

        $this->renderer->render($report, $context, $this->color, $lines);

        $output = implode("\n", $lines);
        self::assertStringContainsString("--namespace='subtree:App\\Service'", $output);
        self::assertStringContainsString('to drill down', $output);
    }

    #[Test]
    public function itShowsClassDrillDownHintInNamespaceScope(): void
    {
        $worstClass = new WorstOffender(
            subject: MetricSubject::declaration(DeclarationPath::of(SymbolPath::forClass('App\\Service', 'PaymentService'), RelativePath::fromString('src/PaymentService.php'), DeclarationOrdinal::fromRank(0))),
            healthOverall: 35.0,
            label: 'Poor',
            reason: 'Low cohesion',
            evidence: new WorstOffenderEvidence(
                violationCount: 4,
                classCount: 0,
            ),
            overallThresholds: [50.0, 30.0],
        );

        $report = new Report(
            fileNamespaces: \Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex::fromRepository(null),
            findings: [],
            filesAnalyzed: 10,
            filesSkipped: 0,
            duration: 1.0,
            health: new \Qualimetrix\Reporting\Contract\Report\ReportHealth(summary: new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Summary\HealthSummary([
                'overall' => new HealthScore('overall', 60.0, 'Needs work', 60.0, 30.0, HealthCoverage::notApplicable('fixture: this test is not about coverage')),
            ], [], [$worstClass])),
        );

        // Namespace-level context — drill-down hint should suggest --class, not --namespace
        $context = new FormatterContext(namespace: \Qualimetrix\Tests\Core\Unit\Pattern\NamespacePatternStub::subtree('App\\Service'));
        $lines = [];

        $this->renderer->render($report, $context, $this->color, $lines);

        $output = implode("\n", $lines);
        self::assertStringContainsString("--class='App\\Service\\PaymentService'", $output);
        self::assertStringContainsString('to drill deeper', $output);
        self::assertStringNotContainsString('--namespace=', $output);
    }

    #[Test]
    public function itAlwaysShowsHtmlFormatHint(): void
    {
        $report = $this->createNonEmptyReport();
        $context = new FormatterContext(detailLimit: 200);
        $lines = [];

        $this->renderer->render($report, $context, $this->color, $lines);

        $output = implode("\n", $lines);
        self::assertStringContainsString('--format=html -o report.html', $output);
    }

    #[Test]
    public function itEscapesBackslashesInNamespaceHint(): void
    {
        $worstNs = new WorstOffender(
            subject: \Qualimetrix\Core\Symbol\MetricSubject::aggregate(SymbolPath::forNamespace('App\\Service\\Payment')),
            healthOverall: 40.0,
            label: 'Poor',
            reason: 'Issues',
            evidence: new WorstOffenderEvidence(
                violationCount: 5,
                classCount: 3,
            ),
            overallThresholds: [50.0, 30.0],
        );

        $report = new Report(
            fileNamespaces: \Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex::fromRepository(null),
            findings: [],
            filesAnalyzed: 10,
            filesSkipped: 0,
            duration: 1.0,
            health: new \Qualimetrix\Reporting\Contract\Report\ReportHealth(summary: new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Summary\HealthSummary([
                'overall' => new HealthScore('overall', 60.0, 'Needs work', 60.0, 30.0, HealthCoverage::notApplicable('fixture: this test is not about coverage')),
            ], [$worstNs], [])),
        );

        $context = new FormatterContext();
        $lines = [];

        $this->renderer->render($report, $context, $this->color, $lines);

        $output = implode("\n", $lines);
        // The complete explicit selector is single-quoted for shell safety.
        self::assertStringContainsString("'subtree:App\\Service\\Payment'", $output);
    }

    #[Test]
    public function itSkipsDrillDownHintWhenNoHealthScores(): void
    {
        $report = new Report(
            fileNamespaces: \Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex::fromRepository(null),
            findings: [],
            filesAnalyzed: 10,
            filesSkipped: 0,
            duration: 1.0,
            health: new \Qualimetrix\Reporting\Contract\Report\ReportHealth(summary: new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Summary\HealthSummary([], [], [])),
        );

        $context = new FormatterContext();
        $lines = [];

        $this->renderer->render($report, $context, $this->color, $lines);

        $output = implode("\n", $lines);
        self::assertStringNotContainsString('--namespace=', $output);
        self::assertStringNotContainsString('--class=', $output);
    }

    #[Test]
    public function itSkipsDrillDownHintInClassScope(): void
    {
        $report = new Report(
            fileNamespaces: \Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex::fromRepository(null),
            findings: [],
            filesAnalyzed: 10,
            filesSkipped: 0,
            duration: 1.0,
            health: new \Qualimetrix\Reporting\Contract\Report\ReportHealth(summary: new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Summary\HealthSummary([
                'overall' => new HealthScore('overall', 60.0, 'Needs work', 60.0, 30.0, HealthCoverage::notApplicable('fixture: this test is not about coverage')),
            ], [], [])),
        );

        // Class-level context — no deeper drill-down possible
        $context = new FormatterContext(class: 'App\\Service\\UserService');
        $lines = [];

        $this->renderer->render($report, $context, $this->color, $lines);

        $output = implode("\n", $lines);
        self::assertStringNotContainsString('--namespace=', $output);
        self::assertStringNotContainsString('--class=', $output);
    }

    #[Test]
    public function itSeparatesHintsWithPipe(): void
    {
        $report = $this->createNonEmptyReport();
        $context = new FormatterContext(run: new ReportRunFacts(scopedReporting: true, hasDeclaredLayers: true));
        $lines = [];

        $this->renderer->render($report, $context, $this->color, $lines);

        $output = $lines[0];
        // Hints should be separated by ' | '
        self::assertStringContainsString(' | ', $output);
        self::assertStringStartsWith('Hints: ', $output);
    }

    #[Test]
    public function itHidesHintDetailWhenReportIsEmpty(): void
    {
        // isEmpty() returns true when findings === []
        $report = new Report(
            fileNamespaces: \Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex::fromRepository(null),
            findings: [],
            filesAnalyzed: 10,
            filesSkipped: 0,
            duration: 1.0,
        );

        // isEmpty() is true AND detail is not enabled => hint shown
        // BUT !report->isEmpty() is false, so detail hint is skipped
        $context = new FormatterContext();
        $lines = [];

        $this->renderer->render($report, $context, $this->color, $lines);

        $output = implode("\n", $lines);
        // Report is empty (no findings), so --detail hint should be shown
        // Actually: !$report->isEmpty() means findings !== [], so for empty report detail hint is hidden
        self::assertStringNotContainsString('--detail', $output);
    }

    #[Test]
    public function itAddsTheDocumentationPointerAsItsOwnLineBelowHints(): void
    {
        $report = $this->createNonEmptyReport();
        $context = new FormatterContext();
        $lines = [];

        $this->renderer->render($report, $context, $this->color, $lines);

        self::assertCount(2, $lines);
        self::assertStringStartsWith('Hints: ', $lines[0]);
        self::assertSame(ProductIdentity::pointerText(), $lines[1]);
    }

    #[Test]
    public function itExplainsTheFindingShownFirst(): void
    {
        $file = RelativePath::fromString('src/A.php');
        $make = static fn(string $code, Severity $severity): Finding => new Finding(
            location: new Location($file, 1),
            symbolPath: SymbolPath::forFile($file),
            subject: MetricSubject::aggregate(SymbolPath::forFile($file)),
            ruleName: $code,
            code: $code,
            message: 'x',
            severity: $severity,
        );
        $first = $make('code-smell.goto', Severity::Info);
        $error = $make('size.method-count', Severity::Error);
        $warning = $make('complexity.ccn', Severity::Warning);
        $report = $this->createNonEmptyReport();
        $report = new Report($report->fileNamespaces, [$first, $error, $warning], 1, 0, 1.0);
        $ranked = $report->withHealth(new ReportHealth(topIssues: [new RankedIssue($warning, 9.0, null, 5, 1)]));

        foreach (['size.method-count' => $report, 'complexity.ccn' => $ranked] as $code => $one) {
            $lines = [];
            $this->renderer->render($one, new FormatterContext(), $this->color, $lines);
            self::assertSame('Explain a rule: qmx man rule ' . $code, $lines[1]);
        }
    }

    private function createNonEmptyReport(): Report
    {
        return new Report(
            fileNamespaces: \Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex::fromRepository(null),
            findings: [],
            filesAnalyzed: 10,
            filesSkipped: 0,
            duration: 1.0,
        );
    }
}
