<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Reporting\Unit\Health;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Definition\ComputedMetricDefinitionCatalogInterface;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\DrillDown\HealthScoreDrillDown;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Score\HealthCoverage;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Score\HealthScore;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\SymbolInfo;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Reporting\Contract\Formatting\FormatterContext;
use Qualimetrix\Reporting\Contract\Report\Report;
use Qualimetrix\Reporting\Health\HealthScoreResolver;
use Qualimetrix\Tests\Analysis\Evidence\ComputedMetrics\Health\Unit\MetricRepositoryTestHelper;

#[CoversClass(HealthScoreResolver::class)]
final class HealthScoreResolverTest extends TestCase
{
    use MetricRepositoryTestHelper;

    private HealthScoreResolver $resolver;

    protected function setUp(): void
    {
        $this->resolver = new HealthScoreResolver(
            new HealthScoreDrillDown(self::createStub(ComputedMetricDefinitionCatalogInterface::class), new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Metadata\HealthDecompositionCatalog(new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Evaluation\ComputedMetricExpression())),
        );
    }

    #[Test]
    public function itReturnsProjectHealthScoresWhenNoFilter(): void
    {
        $projectScores = [
            'complexity' => new HealthScore('complexity', 80.0, 'Good', 50.0, 25.0, HealthCoverage::notApplicable('fixture: this test is not about coverage')),
            'overall' => new HealthScore('overall', 75.0, 'Good', 50.0, 25.0, HealthCoverage::notApplicable('fixture: this test is not about coverage')),
        ];

        $report = new Report(
            fileNamespaces: \Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex::fromRepository(null),
            findings: [],
            filesAnalyzed: 5,
            filesSkipped: 0,
            duration: 1.0,
            health: new \Qualimetrix\Reporting\Contract\Report\ReportHealth(summary: new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Summary\HealthSummary($projectScores, [], [])),
        );

        $context = new FormatterContext();

        $result = $this->resolver->resolve($report, $context);

        self::assertSame($projectScores, $result);
    }

    #[Test]
    public function itReturnsProjectHealthScoresWhenNoMetrics(): void
    {
        $projectScores = [
            'complexity' => new HealthScore('complexity', 80.0, 'Good', 50.0, 25.0, HealthCoverage::notApplicable('fixture: this test is not about coverage')),
        ];

        $report = new Report(
            fileNamespaces: \Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex::fromRepository(null),
            findings: [],
            filesAnalyzed: 5,
            filesSkipped: 0,
            duration: 1.0,
            metrics: null,
            health: new \Qualimetrix\Reporting\Contract\Report\ReportHealth(summary: new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Summary\HealthSummary($projectScores, [], [])),
        );

        $context = new FormatterContext(namespace: \Qualimetrix\Tests\Core\Unit\Pattern\NamespacePatternStub::subtree('App'));

        $result = $this->resolver->resolve($report, $context);

        // Without metrics, project-level scores are returned even with namespace filter
        self::assertSame($projectScores, $result);
    }

    #[Test]
    public function itNamespaceFilterReturnsSubtreeHealthScores(): void
    {
        $nsPath = SymbolPath::forNamespace('App\\Service');
        $nsSymbol = new SymbolInfo($nsPath, null, null);

        $metrics = $this->createMetricRepository(
            projectMetrics: new MetricBag(),
            namespaces: [$nsSymbol],
            namespaceMetrics: [
                $nsPath->toCanonical() => (new MetricBag())
                    ->with('health.complexity', 70.0)
                    ->with('health.overall', 65.0)
                    ->with('size.class-count.sum', 3),
            ],
        );

        $report = new Report(
            fileNamespaces: \Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex::fromRepository($metrics),
            findings: [],
            filesAnalyzed: 5,
            filesSkipped: 0,
            duration: 1.0,
            metrics: $metrics,
            health: new \Qualimetrix\Reporting\Contract\Report\ReportHealth(summary: new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Summary\HealthSummary([], [], [])),
        );

        $context = new FormatterContext(namespace: \Qualimetrix\Tests\Core\Unit\Pattern\NamespacePatternStub::subtree('App\\Service'));

        $result = $this->resolver->resolve($report, $context);

        // Should return namespace-specific health scores
        self::assertNotEmpty($result);
        self::assertArrayHasKey('complexity', $result);
    }

    #[Test]
    public function itNamespaceFilterReturnsEmptyWhenNoMatchingNamespaces(): void
    {
        $metrics = $this->createMetricRepository(new MetricBag());

        $report = new Report(
            fileNamespaces: \Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex::fromRepository($metrics),
            findings: [],
            filesAnalyzed: 5,
            filesSkipped: 0,
            duration: 1.0,
            metrics: $metrics,
            health: new \Qualimetrix\Reporting\Contract\Report\ReportHealth(summary: new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Summary\HealthSummary([], [], [])),
        );

        $context = new FormatterContext(namespace: \Qualimetrix\Tests\Core\Unit\Pattern\NamespacePatternStub::subtree('NonExistent'));

        $result = $this->resolver->resolve($report, $context);

        self::assertSame([], $result);
    }

    #[Test]
    public function itClassFilterReturnsClassHealthScores(): void
    {
        $classPath = SymbolPath::forClass('App', 'UserService');
        $classPathSubject = self::exactClassSubject($classPath, 'src/UserService.php');
        $classSymbol = new SymbolInfo($classPathSubject, RelativePath::fromString('src/UserService.php'), null);

        $metrics = $this->createMetricRepository(
            projectMetrics: new MetricBag(),
            classes: [$classSymbol],
            classMetrics: [
                $classPathSubject->toCanonical() => (new MetricBag())
                    ->with('health.complexity', 85.0)
                    ->with('health.cohesion', 70.0)
                    ->with('health.overall', 78.0),
            ],
        );

        $report = new Report(
            fileNamespaces: \Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex::fromRepository($metrics),
            findings: [],
            filesAnalyzed: 5,
            filesSkipped: 0,
            duration: 1.0,
            metrics: $metrics,
            health: new \Qualimetrix\Reporting\Contract\Report\ReportHealth(summary: new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Summary\HealthSummary([], [], [])),
        );

        $context = new FormatterContext(class: 'App\\UserService');

        $result = $this->resolver->resolve($report, $context);

        self::assertNotEmpty($result);
        self::assertArrayHasKey('complexity', $result);
    }

    #[Test]
    public function itClassFilterDoesNotBorrowProjectWhenClassNotFound(): void
    {
        $projectScores = [
            'complexity' => new HealthScore('complexity', 80.0, 'Good', 50.0, 25.0, HealthCoverage::notApplicable('fixture: this test is not about coverage')),
        ];

        $metrics = $this->createMetricRepository(new MetricBag());

        $report = new Report(
            fileNamespaces: \Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex::fromRepository($metrics),
            findings: [],
            filesAnalyzed: 5,
            filesSkipped: 0,
            duration: 1.0,
            metrics: $metrics,
            health: new \Qualimetrix\Reporting\Contract\Report\ReportHealth(summary: new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Summary\HealthSummary($projectScores, [], [])),
        );

        $context = new FormatterContext(class: 'App\\NonExistent');

        $result = $this->resolver->resolve($report, $context);

        self::assertSame([], $result);
    }

    #[Test]
    public function itKeepsAnExistingClassWithNoScoreLocal(): void
    {
        $subject = self::exactClassSubject(SymbolPath::forClass('App', 'Bare'), 'src/Bare.php');
        $repository = $this->createMetricRepository(
            new MetricBag(),
            classes: [new SymbolInfo($subject, RelativePath::fromString('src/Bare.php'), 1)],
            classMetrics: [$subject->toCanonical() => new MetricBag()],
        );
        $report = new Report(
            fileNamespaces: \Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex::fromRepository($repository),
            findings: [],
            filesAnalyzed: 1,
            filesSkipped: 0,
            duration: 0.0,
            metrics: $repository,
            health: new \Qualimetrix\Reporting\Contract\Report\ReportHealth(summary: new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Summary\HealthSummary([
                'overall' => new HealthScore('overall', 80.0, 'Good', 50.0, 25.0, HealthCoverage::notApplicable('project')),
            ], [], [])),
        );
        self::assertSame([], $this->resolver->resolve($report, new FormatterContext(class: 'App\\Bare')));
    }

}
