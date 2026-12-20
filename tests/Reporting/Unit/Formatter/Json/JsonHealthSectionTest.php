<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Reporting\Unit\Formatter\Json;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Definition\ComputedMetricDefinitionCatalogInterface;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\DrillDown\HealthScoreDrillDown;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Score\CoverageUnit;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Score\DecompositionItem;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Score\HealthContributor;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Score\HealthCoverage;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Score\HealthScore;
use Qualimetrix\Reporting\Contract\Formatting\FormatterContext;
use Qualimetrix\Reporting\Contract\Report\Report;
use Qualimetrix\Reporting\Formatter\Json\JsonHealthSection;
use Qualimetrix\Reporting\Formatter\Json\JsonSanitizer;
use Qualimetrix\Reporting\Health\HealthScoreResolver;

#[CoversClass(JsonHealthSection::class)]
final class JsonHealthSectionTest extends TestCase
{
    private JsonHealthSection $section;

    protected function setUp(): void
    {
        $resolver = new HealthScoreResolver(new HealthScoreDrillDown(self::createStub(ComputedMetricDefinitionCatalogInterface::class), new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Metadata\HealthDecompositionCatalog(new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Evaluation\ComputedMetricExpression())));
        $this->section = new JsonHealthSection($resolver, new JsonSanitizer());
    }

    /**
     * @param array<string, HealthScore> $healthScores
     */
    private function buildReport(array $healthScores = []): Report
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
    public function itReturnsNullWhenNoHealthScoresWithNamespaceFilter(): void
    {
        $report = $this->buildReport();
        $context = new FormatterContext(namespace: \Qualimetrix\Tests\Core\Unit\Pattern\NamespacePatternStub::subtree('App\\Service'));

        self::assertNull($this->section->format($report, $context));
    }

    #[Test]
    public function itReturnsNullForEmptyScoresWithoutNamespace(): void
    {
        $report = $this->buildReport();
        $context = new FormatterContext();

        self::assertNull($this->section->format($report, $context));
    }

    #[Test]
    public function itReturnsCorrectStructure(): void
    {
        $decomposition = new DecompositionItem(
            metricKey: 'ccn_avg',
            humanName: 'Average Cyclomatic Complexity',
            value: 5.2,
            goodValue: '< 10',
            direction: 'lower-is-better',
            explanation: 'Average complexity across methods',
        );

        $contributor = new HealthContributor(
            className: 'UserService',
            symbolPath: 'App\\Service::UserService',
            metricValues: ['complexity.ccn' => 15.0, 'size.loc' => 200],
        );

        $healthScore = new HealthScore(
            name: 'complexity',
            score: 72.5,
            label: 'Good',
            warningThreshold: 60.0,
            errorThreshold: 40.0,
            coverage: HealthCoverage::notApplicable('fixture: this test is not about coverage'),
            decomposition: [$decomposition],
            worstContributors: [$contributor],
        );

        $report = $this->buildReport(['complexity' => $healthScore]);
        $context = new FormatterContext();

        $result = $this->section->format($report, $context);

        self::assertNotNull($result);
        self::assertArrayHasKey('complexity', $result);

        $complexity = $result['complexity'];
        self::assertSame(72.5, $complexity['score']);
        self::assertSame('Good', $complexity['label']);
        self::assertSame(60.0, $complexity['threshold']['warning']);
        self::assertSame(40.0, $complexity['threshold']['error']);

        // Decomposition
        self::assertCount(1, $complexity['decomposition']);
        $decomItem = $complexity['decomposition'][0];
        self::assertSame('ccn_avg', $decomItem['metric']);
        self::assertSame('Average Cyclomatic Complexity', $decomItem['humanName']);
        self::assertSame(5.2, $decomItem['value']);
        self::assertSame('< 10', $decomItem['good']);
        self::assertSame('lower-is-better', $decomItem['direction']);

        // Worst contributors
        self::assertCount(1, $complexity['worstContributors']);
        $contrib = $complexity['worstContributors'][0];
        self::assertSame('UserService', $contrib['className']);
        self::assertSame('App\\Service::UserService', $contrib['symbolPath']);
        self::assertSame(15.0, $contrib['metrics']['complexity.ccn']);
        self::assertSame(200, $contrib['metrics']['size.loc']);
    }

    #[Test]
    public function itSanitizesNonFiniteValues(): void
    {
        $decomposition = new DecompositionItem(
            metricKey: 'mi_avg',
            humanName: 'Maintainability Index',
            value: \NAN,
            goodValue: '> 70',
            direction: 'higher-is-better',
            explanation: 'Average MI',
        );

        $contributor = new HealthContributor(
            className: 'BadService',
            symbolPath: 'App::BadService',
            metricValues: ['maintainability.mi' => \INF, 'size.loc' => 50],
        );

        $healthScore = new HealthScore(
            name: 'maintainability',
            score: \INF,
            label: 'N/A',
            warningThreshold: \NAN,
            errorThreshold: -\INF,
            coverage: HealthCoverage::notApplicable('fixture: this test is not about coverage'),
            decomposition: [$decomposition],
            worstContributors: [$contributor],
        );

        $report = $this->buildReport(['maintainability' => $healthScore]);
        $context = new FormatterContext();

        $result = $this->section->format($report, $context);

        self::assertNotNull($result);
        $maint = $result['maintainability'];

        self::assertNull($maint['score']);
        self::assertNull($maint['threshold']['warning']);
        self::assertNull($maint['threshold']['error']);
        self::assertNull($maint['decomposition'][0]['value']);
        self::assertNull($maint['worstContributors'][0]['metrics']['maintainability.mi']);
        self::assertSame(50, $maint['worstContributors'][0]['metrics']['size.loc']);
    }

    #[Test]
    public function itFormatsWithNullScore(): void
    {
        $healthScore = new HealthScore(
            name: 'cohesion',
            score: null,
            label: 'N/A',
            warningThreshold: 60.0,
            errorThreshold: 40.0,
            coverage: HealthCoverage::notApplicable('fixture: this test is not about coverage'),
        );

        $report = $this->buildReport(['cohesion' => $healthScore]);
        $context = new FormatterContext();

        $result = $this->section->format($report, $context);

        self::assertNotNull($result);
        self::assertNull($result['cohesion']['score']);
        self::assertSame([], $result['cohesion']['decomposition']);
        self::assertSame([], $result['cohesion']['worstContributors']);
    }

    #[Test]
    public function itFormatsMultipleHealthScores(): void
    {
        $scores = [
            'complexity' => new HealthScore(
                name: 'complexity',
                score: 80.0,
                label: 'Good',
                warningThreshold: 60.0,
                errorThreshold: 40.0,
                coverage: HealthCoverage::notApplicable('fixture: this test is not about coverage'),
            ),
            'cohesion' => new HealthScore(
                name: 'cohesion',
                score: 55.0,
                label: 'Fair',
                warningThreshold: 70.0,
                errorThreshold: 50.0,
                coverage: HealthCoverage::notApplicable('fixture: this test is not about coverage'),
            ),
        ];

        $report = $this->buildReport($scores);
        $context = new FormatterContext();

        $result = $this->section->format($report, $context);

        self::assertNotNull($result);
        self::assertCount(2, $result);
        self::assertArrayHasKey('complexity', $result);
        self::assertArrayHasKey('cohesion', $result);
        self::assertSame(80.0, $result['complexity']['score']);
        self::assertSame(55.0, $result['cohesion']['score']);
    }

    /**
     * The coverage record is the one the HTML payload carries too; this pins
     * what `--format=json` publishes from it, in both states, key for key.
     */
    #[Test]
    public function itPublishesCoverageWithTheSameKeysInBothStates(): void
    {
        $scores = [
            'coupling' => new HealthScore(
                name: 'coupling',
                score: 51.0,
                label: 'Fair',
                warningThreshold: 50.0,
                errorThreshold: 25.0,
                coverage: HealthCoverage::over(166, 168, CoverageUnit::DeclaringNamespaces, 'coupling.distance-own.count'),
            ),
            'typing' => new HealthScore(
                name: 'typing',
                score: 99.0,
                label: 'Excellent',
                warningThreshold: 80.0,
                errorThreshold: 50.0,
                coverage: HealthCoverage::notApplicable('no .count is published'),
            ),
        ];

        $result = $this->section->format($this->buildReport($scores), new FormatterContext());

        self::assertNotNull($result);
        self::assertSame(
            [
                'state' => 'measured',
                'measured' => 166,
                'eligible' => 168,
                'ratio' => 166 / 168,
                'unit' => 'namespaces declaring a type',
                'basis' => 'coupling.distance-own.count',
                'reason' => null,
            ],
            $result['coupling']['coverage'],
        );
        self::assertSame(
            [
                'state' => 'not-applicable',
                'measured' => null,
                'eligible' => null,
                'ratio' => null,
                'unit' => null,
                'basis' => null,
                'reason' => 'no .count is published',
            ],
            $result['typing']['coverage'],
        );
    }

    #[Test]
    public function itPreservesNullBeforeNumericFormattingAndKeepsMeasuredZero(): void
    {
        $coverage = HealthCoverage::over(0, 3, CoverageUnit::Classes, 'cohesion.tcc.count');
        $score = new HealthScore('cohesion', null, 'Not measured', 50.0, 25.0, $coverage, [
            new DecompositionItem('cohesion.tcc.avg', 'TCC', null, '> 0.5', 'higher', '', coverage: $coverage),
            new DecompositionItem('cohesion.lcom.avg', 'LCOM', 0.0, '< 2', 'lower', '', coverage: HealthCoverage::over(3, 3, CoverageUnit::Classes, 'cohesion.lcom.count')),
        ]);
        $json = $this->section->format($this->buildReport(['cohesion' => $score]), new FormatterContext());

        self::assertIsArray($json);
        self::assertNull($json['cohesion']['score']);
        self::assertNull($json['cohesion']['decomposition'][0]['value']);
        self::assertSame('not-measured', $json['cohesion']['decomposition'][0]['coverage']['state']);
        self::assertSame(0.0, $json['cohesion']['decomposition'][1]['value']);
        self::assertSame('measured', $json['cohesion']['decomposition'][1]['coverage']['state']);
    }

}
