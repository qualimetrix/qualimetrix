<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Reporting\Unit\Formatter\Html;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Definition\ComputedMetricDefinition;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Definition\ComputedMetricDefinitionCatalogInterface;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Score\CoverageUnit;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Score\HealthCoverage;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Score\HealthScore;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\CallableWithMetrics;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricDefinition;
use Qualimetrix\Analysis\Evidence\Measurement\Repository\InMemoryMetricRepository;
use Qualimetrix\Analysis\Evidence\Prioritization\Debt\DebtCalculator;
use Qualimetrix\Analysis\Evidence\Prioritization\Debt\RemediationTimeRegistry;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Location;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\ProductIdentity;
use Qualimetrix\Core\Symbol\CallableKind;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\MetricSubject;
use Qualimetrix\Core\Symbol\SymbolLevel;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Reporting\Contract\Formatting\FormatterContext;
use Qualimetrix\Reporting\Contract\Report\Report;
use Qualimetrix\Reporting\Formatter\Html\HtmlTreeBuilder;
use Qualimetrix\Reporting\Formatter\Html\HtmlTreeNode;
use Qualimetrix\Reporting\ReportBuilder;
use Qualimetrix\Tests\Analysis\Evidence\Prioritization\Support\StubRemediationMinutes;
use Qualimetrix\Tests\Analysis\Finding\Support\StubChannelDeclarationRegistry;

#[CoversClass(HtmlTreeBuilder::class)]
#[CoversClass(HtmlTreeNode::class)]
final class HtmlTreeBuilderTest extends TestCase
{
    private HtmlTreeBuilder $builder;
    /** @var list<ComputedMetricDefinition> */
    private array $definitions = [];

    protected function setUp(): void
    {
        $this->builder = new HtmlTreeBuilder(
            new DebtCalculator(new RemediationTimeRegistry(StubChannelDeclarationRegistry::alwaysHigherMagnitude(), StubRemediationMinutes::withRealValues())),
            $this->catalog(),
            new \Qualimetrix\Reporting\Formatter\Html\HtmlProjectMetadata(new \Qualimetrix\Infrastructure\Composer\ComposerManifestReader()),
            new \Qualimetrix\Reporting\Publication\Structured\FindingRecord(new RemediationTimeRegistry(StubChannelDeclarationRegistry::alwaysHigherMagnitude(), StubRemediationMinutes::withRealValues())),
        );
    }

    #[Test]
    public function itPublishesTheGlobalNamespaceBagWithoutClasses(): void
    {
        $metrics = self::repository();
        $bag = ['size.loc.sum' => 9, 'health.overall' => 92.07, 'coupling.instability' => 0.5];
        $metrics->add(SymbolPath::forNamespace(''), MetricBag::fromArray($bag), null, null);

        $report = ReportBuilder::create()->metrics($metrics)->build();
        $tree = $this->builder->build($report, new FormatterContext())['tree'];
        self::assertArrayHasKey('children', $tree);
        $node = $tree['children'][0];

        self::assertSame('(no namespace)', $node['name']);
        self::assertSame($bag, (array) $node['metrics']);
        self::assertArrayNotHasKey('children', $node);
    }

    #[Test]
    public function itPreservesRepositoryMetricsWithoutInventingLocOrHealth(): void
    {
        $metrics = self::repository();
        $metrics->add(SymbolPath::forFile(RelativePath::fromString('Pair.php')), MetricBag::fromArray(['size.loc' => 100]), RelativePath::fromString('Pair.php'), 1);
        self::addClass($metrics, '', 'Pair', MetricBag::fromArray(['size.class-loc' => 10, 'health.complexity' => 80.0]), RelativePath::fromString('Pair.php'), 2);
        $metrics->add(SymbolPath::forNamespace(''), MetricBag::fromArray(['size.loc.sum' => 100]), null, null);

        $report = ReportBuilder::create()->metrics($metrics)->build();
        $result = $this->builder->build($report, new FormatterContext());
        $namespace = $result['tree']['children'][0];
        $class = $namespace['children'][0];

        self::assertSame(['size.class-loc' => 10, 'health.complexity' => 80.0], (array) $class['metrics']);
        self::assertSame(['size.loc.sum' => 100], (array) $namespace['metrics']);
        self::assertSame([], (array) $result['tree']['metrics']);
        self::assertSame([], (array) $result['summary']['healthScores']);
    }

    #[Test]
    public function itPublishesEveryBagInAClasslessNamespaceChain(): void
    {
        $metrics = self::repository();
        $bags = [
            'App' => ['size.loc.sum' => 13, 'health.overall' => 72.0],
            'App\\Nested' => ['size.loc.sum' => 7, 'health.complexity' => 88.0],
            'App\\Nested\\Leaf' => ['size.loc.sum' => 3, 'coupling.instability' => 0.75],
        ];
        foreach ($bags as $namespace => $bag) {
            $metrics->add(SymbolPath::forNamespace($namespace), MetricBag::fromArray($bag), null, null);
        }

        $report = ReportBuilder::create()->metrics($metrics)->build();
        $node = $this->builder->build($report, new FormatterContext())['tree'];
        foreach ($bags as $namespace => $bag) {
            $node = $node['children'][0];
            self::assertSame($namespace, $node['path']);
            self::assertSame($bag, (array) $node['metrics']);
        }
    }

    #[Test]
    public function itBuildsWithNullMetrics(): void
    {
        $report = ReportBuilder::create()
            ->filesAnalyzed(5)
            ->filesSkipped(0)
            ->duration(0.1)
            ->build();

        $result = $this->builder->build($report, new FormatterContext());

        self::assertArrayHasKey('project', $result);
        self::assertArrayHasKey('tree', $result);
        self::assertArrayHasKey('summary', $result);
        self::assertArrayHasKey('computedMetricDefinitions', $result);

        $tree = $result['tree'];
        self::assertSame('<project>', $tree['name']);
        self::assertSame('project', $tree['type']);
        self::assertArrayNotHasKey('children', $tree);

        $summary = $result['summary'];
        self::assertSame(5, $summary['totalFiles']);
        self::assertSame(0, $summary['totalClasses']);
        self::assertSame(0, $summary['totalViolations']);
    }

    #[Test]
    public function itBuildsWithEmptyMetrics(): void
    {
        $metrics = self::repository();

        $report = ReportBuilder::create()
            ->filesAnalyzed(3)
            ->filesSkipped(0)
            ->duration(0.1)
            ->metrics($metrics)
            ->build();

        $result = $this->builder->build($report, new FormatterContext());

        $tree = $result['tree'];
        self::assertSame('<project>', $tree['name']);
        self::assertSame('project', $tree['type']);
        self::assertArrayNotHasKey('children', $tree);
        self::assertSame(0, $result['summary']['totalClasses']);
    }

    #[Test]
    public function itBuildsSingleNamespace(): void
    {
        $metrics = self::repository();

        // Add namespace metrics
        $metrics->add(
            SymbolPath::forNamespace('App\\Service'),
            MetricBag::fromArray(['size.loc.sum' => 200, 'classes.count' => 2]),
            null,
            null,
        );

        // Add classes
        self::addClass(
            $metrics,
            'App\\Service',
            'UserService',
            MetricBag::fromArray(['complexity.ccn.sum' => 5, 'size.class-loc' => 120]),
            RelativePath::fromString('src/Service/UserService.php'),
            10,
        );
        self::addClass(
            $metrics,
            'App\\Service',
            'OrderService',
            MetricBag::fromArray(['complexity.ccn.sum' => 3, 'size.class-loc' => 80]),
            RelativePath::fromString('src/Service/OrderService.php'),
            5,
        );

        $report = ReportBuilder::create()
            ->filesAnalyzed(2)
            ->filesSkipped(0)
            ->duration(0.1)
            ->metrics($metrics)
            ->build();

        $result = $this->builder->build($report, new FormatterContext());

        $tree = $result['tree'];
        self::assertArrayHasKey('children', $tree);
        self::assertCount(1, $tree['children']); // App

        $appNode = $tree['children'][0];
        self::assertSame('App', $appNode['name']);
        self::assertSame('App', $appNode['path']);
        self::assertSame('namespace', $appNode['type']);

        self::assertCount(1, $appNode['children']); // Service
        $serviceNode = $appNode['children'][0];
        self::assertSame('Service', $serviceNode['name']);
        self::assertSame('App\\Service', $serviceNode['path']);
        self::assertSame('namespace', $serviceNode['type']);

        // Two classes under Service
        self::assertCount(2, $serviceNode['children']);

        $classNames = array_map(
            static fn(array $child): string => $child['name'],
            $serviceNode['children'],
        );
        self::assertContains('UserService', $classNames);
        self::assertContains('OrderService', $classNames);

        self::assertSame(2, $result['summary']['totalClasses']);
    }

    #[Test]
    public function itBuildsMultipleRootNamespaces(): void
    {
        $metrics = self::repository();

        self::addClass(
            $metrics,
            'App\\Controller',
            'HomeController',
            MetricBag::fromArray(['complexity.ccn.sum' => 2]),
            RelativePath::fromString('src/Controller/HomeController.php'),
            1,
        );
        self::addClass(
            $metrics,
            'Domain\\User',
            'UserEntity',
            MetricBag::fromArray(['complexity.ccn.sum' => 1]),
            RelativePath::fromString('src/Domain/User/UserEntity.php'),
            1,
        );

        $report = ReportBuilder::create()
            ->filesAnalyzed(2)
            ->filesSkipped(0)
            ->duration(0.1)
            ->metrics($metrics)
            ->build();

        $result = $this->builder->build($report, new FormatterContext());

        $tree = $result['tree'];
        self::assertCount(2, $tree['children']); // App, Domain

        $rootNames = array_map(
            static fn(array $child): string => $child['name'],
            $tree['children'],
        );
        self::assertContains('App', $rootNames);
        self::assertContains('Domain', $rootNames);
    }

    #[Test]
    public function itBuildsNestedNamespaces(): void
    {
        $metrics = self::repository();

        $metrics->add(
            SymbolPath::forNamespace('App\\Payment\\Processing'),
            MetricBag::fromArray(['size.loc.sum' => 100]),
            null,
            null,
        );
        self::addClass(
            $metrics,
            'App\\Payment\\Processing',
            'PaymentProcessor',
            MetricBag::fromArray(['complexity.ccn.sum' => 4]),
            RelativePath::fromString('src/Payment/Processing/PaymentProcessor.php'),
            1,
        );

        $report = ReportBuilder::create()
            ->filesAnalyzed(1)
            ->filesSkipped(0)
            ->duration(0.1)
            ->metrics($metrics)
            ->build();

        $result = $this->builder->build($report, new FormatterContext());

        $tree = $result['tree'];
        // App -> Payment -> Processing -> PaymentProcessor
        $appNode = $tree['children'][0];
        self::assertSame('App', $appNode['name']);
        self::assertSame('App', $appNode['path']);

        $paymentNode = $appNode['children'][0];
        self::assertSame('Payment', $paymentNode['name']);
        self::assertSame('App\\Payment', $paymentNode['path']);

        $processingNode = $paymentNode['children'][0];
        self::assertSame('Processing', $processingNode['name']);
        self::assertSame('App\\Payment\\Processing', $processingNode['path']);

        self::assertCount(1, $processingNode['children']);
        self::assertSame('PaymentProcessor', $processingNode['children'][0]['name']);
    }

    #[Test]
    public function itBuildsProceduralFiles(): void
    {
        $metrics = self::repository();

        self::addClass(
            $metrics,
            '',
            'GlobalHelper',
            MetricBag::fromArray(['complexity.ccn.sum' => 1]),
            RelativePath::fromString('src/GlobalHelper.php'),
            1,
        );

        $report = ReportBuilder::create()
            ->filesAnalyzed(1)
            ->filesSkipped(0)
            ->duration(0.1)
            ->metrics($metrics)
            ->build();

        $result = $this->builder->build($report, new FormatterContext());

        $tree = $result['tree'];
        self::assertCount(1, $tree['children']);

        $noNsNode = $tree['children'][0];
        self::assertSame('(no namespace)', $noNsNode['name']);
        self::assertSame('namespace', $noNsNode['type']);

        self::assertCount(1, $noNsNode['children']);
        self::assertSame('GlobalHelper', $noNsNode['children'][0]['name']);
    }

    #[Test]
    public function itAttachesFindingToTreeNode(): void
    {
        $metrics = self::repository();

        self::addClass(
            $metrics,
            'App\\Service',
            'UserService',
            MetricBag::fromArray(['complexity.ccn.sum' => 15]),
            RelativePath::fromString('src/Service/UserService.php'),
            10,
        );
        self::addOwnedMethod($metrics, 'App\\Service', 'UserService', 'calculate', RelativePath::fromString('src/Service/UserService.php'));

        // Method-level finding should be attached to the class
        $finding = self::finding(
            location: new Location(RelativePath::fromString('src/Service/UserService.php'), 25),
            symbolPath: SymbolPath::forMethod('App\\Service', 'UserService', 'calculate'),
            ruleName: 'complexity.ccn',
            code: 'complexity.ccn',
            message: 'Cyclomatic complexity is 15',
            severity: Severity::Warning,
            metricValue: 15,
        );

        $report = ReportBuilder::create()
            ->filesAnalyzed(1)
            ->filesSkipped(0)
            ->duration(0.1)
            ->metrics($metrics)
            ->addFinding($finding)
            ->build();

        // Location::$file is already project-relative, so
        // FormatterContext::relativizePath no longer strips basePath. The
        // formatter prints the path verbatim.
        $context = new FormatterContext();
        $result = $this->builder->build($report, $context);

        $tree = $result['tree'];
        // App -> Service -> UserService
        $classNode = $tree['children'][0]['children'][0]['children'][0];
        self::assertSame('UserService', $classNode['name']);
        self::assertCount(1, $classNode['violations']);

        $v = $classNode['violations'][0];
        self::assertSame('complexity.ccn', $v['rule']);
        self::assertSame('complexity.ccn', $v['code']);
        self::assertSame('Cyclomatic complexity is 15', $v['message']);
        self::assertSame('warning', $v['severity']);
        self::assertSame(15, $v['metricValue']);
        self::assertSame('App\\Service\\UserService::calculate', $v['symbol']);
        self::assertSame('src/Service/UserService.php', $v['file']);
        self::assertSame(25, $v['line']);
    }

    #[Test]
    public function itCountsFindingsTotalBottomUp(): void
    {
        $metrics = self::repository();

        self::addClass(
            $metrics,
            'App\\A',
            'ClassA',
            MetricBag::fromArray(['complexity.ccn.sum' => 10]),
            RelativePath::fromString('src/A/ClassA.php'),
            1,
        );
        self::addClass(
            $metrics,
            'App\\B',
            'ClassB',
            MetricBag::fromArray(['complexity.ccn.sum' => 5]),
            RelativePath::fromString('src/B/ClassB.php'),
            1,
        );
        self::addOwnedMethod($metrics, 'App\\A', 'ClassA', 'doStuff', RelativePath::fromString('src/A/ClassA.php'));

        $v1 = self::finding(
            location: new Location(RelativePath::fromString('src/A/ClassA.php'), 10),
            symbolPath: SymbolPath::forClass('App\\A', 'ClassA'),
            ruleName: 'complexity.ccn',
            code: 'complexity.ccn',
            message: 'Too complex',
            severity: Severity::Error,
            metricValue: 10,
        );
        $v2 = self::finding(
            location: new Location(RelativePath::fromString('src/A/ClassA.php'), 20),
            symbolPath: SymbolPath::forMethod('App\\A', 'ClassA', 'doStuff'),
            ruleName: 'complexity.cognitive',
            code: 'complexity.cognitive',
            message: 'Too cognitive',
            severity: Severity::Warning,
            metricValue: 8,
        );
        $v3 = self::finding(
            location: new Location(RelativePath::fromString('src/B/ClassB.php'), 5),
            symbolPath: SymbolPath::forClass('App\\B', 'ClassB'),
            ruleName: 'complexity.ccn',
            code: 'complexity.ccn',
            message: 'Complex',
            severity: Severity::Warning,
            metricValue: 5,
        );

        $report = ReportBuilder::create()
            ->filesAnalyzed(2)
            ->filesSkipped(0)
            ->duration(0.1)
            ->metrics($metrics)
            ->addFinding($v1)
            ->addFinding($v2)
            ->addFinding($v3)
            ->build();

        $result = $this->builder->build($report, new FormatterContext());

        $tree = $result['tree'];
        // Root should have 3 total findings
        self::assertSame(3, $tree['violationCountTotal']);

        // App node should also have 3
        $appNode = $tree['children'][0];
        self::assertSame(3, $appNode['violationCountTotal']);

        // ClassA has 2 findings (1 class-level + 1 callable-level attached to class)
        $aNode = null;
        $bNode = null;
        foreach ($appNode['children'] as $child) {
            if ($child['name'] === 'A') {
                $aNode = $child;
            }
            if ($child['name'] === 'B') {
                $bNode = $child;
            }
        }
        self::assertNotNull($aNode);
        self::assertNotNull($bNode);

        self::assertSame(2, $aNode['violationCountTotal']);
        self::assertSame(1, $bNode['violationCountTotal']);
    }

    #[Test]
    public function itNullsNanAndInfMetricValues(): void
    {
        $metrics = self::repository();

        self::addClass(
            $metrics,
            'App',
            'Calculator',
            MetricBag::fromArray([
                'normal' => 42,
                'nan_val' => \NAN,
                'inf_val' => \INF,
                'negative_inf' => -\INF,
                'computed.limit' => \PHP_INT_MIN,
                'computed.zero' => -0.0,
                ':private' => \NAN,
            ]),
            RelativePath::fromString('src/Calculator.php'),
            1,
        );

        $report = ReportBuilder::create()
            ->filesAnalyzed(1)
            ->filesSkipped(0)
            ->duration(0.1)
            ->metrics($metrics)
            ->build();

        $result = $this->builder->build($report, new FormatterContext());

        $tree = $result['tree'];
        $classNode = $tree['children'][0]['children'][0];
        self::assertSame('Calculator', $classNode['name']);

        $classMetrics = (array) $classNode['metrics'];
        self::assertSame(42, $classMetrics['normal']);
        self::assertNull($classMetrics['nan_val']);
        self::assertNull($classMetrics['inf_val']);
        self::assertNull($classMetrics['negative_inf']);
        self::assertSame(\PHP_INT_MIN, $classMetrics['computed.limit']);
        self::assertSame(-\INF, fdiv(1, $classMetrics['computed.zero']));
        self::assertArrayNotHasKey(':private', $classMetrics);
    }

    #[Test]
    public function itCalculatesDebtDuringBuild(): void
    {
        $metrics = self::repository();

        self::addClass(
            $metrics,
            'App',
            'Service',
            MetricBag::fromArray(['complexity.ccn.sum' => 10]),
            RelativePath::fromString('src/Service.php'),
            1,
        );

        $finding = self::finding(
            location: new Location(RelativePath::fromString('src/Service.php'), 10),
            symbolPath: SymbolPath::forClass('App', 'Service'),
            ruleName: 'complexity.ccn',
            code: 'complexity.ccn',
            message: 'Too complex',
            severity: Severity::Warning,
            metricValue: 10,
        );

        $report = ReportBuilder::create()
            ->filesAnalyzed(1)
            ->filesSkipped(0)
            ->duration(0.1)
            ->metrics($metrics)
            ->addFinding($finding)
            ->build();

        $result = $this->builder->build($report, new FormatterContext());

        // complexity.ccn = 30 minutes per RemediationTimeRegistry
        $tree = $result['tree'];
        self::assertSame(30, $tree['debtMinutes']);
        self::assertSame(30, $result['summary']['totalDebtMinutes']);

        // Class node should have 30 minutes
        $classNode = $tree['children'][0]['children'][0];
        self::assertSame(30, $classNode['debtMinutes']);
    }

    #[Test]
    public function itIncludesHealthScoresInSummary(): void
    {
        $metrics = self::repository();

        $metrics->add(
            SymbolPath::forProject(),
            MetricBag::fromArray([
                'health.overall' => 85.0,
                'health.complexity' => 90.0,
                'size.loc.sum' => 1000,
                'classes.count' => 10,
            ]),
            null,
            null,
        );

        $report = ReportBuilder::create()
            ->filesAnalyzed(10)
            ->filesSkipped(0)
            ->duration(0.5)
            ->metrics($metrics)
            ->build();

        $result = $this->builder->build($report, new FormatterContext());

        $healthScores = (array) $result['summary']['healthScores'];
        self::assertSame(85.0, $healthScores['health.overall']);
        self::assertSame(90.0, $healthScores['health.complexity']);
        self::assertArrayNotHasKey('size.loc.sum', $healthScores);
        self::assertArrayNotHasKey('classes.count', $healthScores);
    }

    /**
     * The viewer's payload used to carry the bare `health.*` values, so a score
     * arrived with nothing saying what share of the subject it was computed
     * over — the same publication the other formats give.
     */
    #[Test]
    public function itIncludesHealthCoverageInSummary(): void
    {
        $metrics = self::repository();
        $metrics->add(SymbolPath::forProject(), MetricBag::fromArray(['health.cohesion' => 82.9]), null, null);

        $report = new Report(
            fileNamespaces: \Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex::fromRepository($metrics),
            findings: [],
            filesAnalyzed: 10,
            filesSkipped: 0,
            duration: 0.5,
            metrics: $metrics,
            health: new \Qualimetrix\Reporting\Contract\Report\ReportHealth(summary: new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Summary\HealthSummary([
                'cohesion' => new HealthScore('cohesion', 82.9, 'Excellent', 60.0, 30.0, HealthCoverage::over(3, 12, CoverageUnit::Classes, 'cohesion.tcc.count')),
                'overall' => new HealthScore('overall', 75.3, 'Acceptable', 50.0, 30.0, HealthCoverage::notApplicable('composes the other dimensions')),
            ], [], [])),
        );

        $coverage = (array) $this->builder->build($report, new FormatterContext())['summary']['healthCoverage'];

        self::assertSame(
            ['state' => 'measured', 'measured' => 3, 'eligible' => 12, 'ratio' => 0.25, 'unit' => 'classes', 'basis' => 'cohesion.tcc.count', 'reason' => null],
            $coverage['health.cohesion'],
        );
        self::assertSame('not-applicable', $coverage['health.overall']['state']);
        self::assertSame('composes the other dimensions', $coverage['health.overall']['reason']);
    }

    #[Test]
    public function itEscapesHtmlTagsInJsonEncoding(): void
    {
        $metrics = self::repository();

        self::addClass(
            $metrics,
            'App',
            'ScriptTag</script>Test',
            MetricBag::fromArray(['complexity.ccn.sum' => 1]),
            RelativePath::fromString('src/ScriptTagTest.php'),
            1,
        );

        $report = ReportBuilder::create()
            ->filesAnalyzed(1)
            ->filesSkipped(0)
            ->duration(0.1)
            ->metrics($metrics)
            ->build();

        $result = $this->builder->build($report, new FormatterContext());

        // The tree should be buildable and the class name should contain </script>
        $classNode = $result['tree']['children'][0]['children'][0];
        self::assertStringContainsString('</script>', $classNode['name']);

        // Verify it can be safely JSON-encoded with JSON_HEX_TAG
        $json = json_encode($result, \JSON_HEX_TAG | \JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('</script>', $json);
        self::assertStringContainsString('\\u003C', $json);
    }

    #[Test]
    public function itIncludesProjectMetadataWithScopedReporting(): void
    {
        $report = ReportBuilder::create()
            ->filesAnalyzed(1)
            ->filesSkipped(0)
            ->duration(0.1)
            ->build();

        $result = $this->builder->build($report, new FormatterContext(), scopedReporting: true);

        $project = $result['project'];
        self::assertArrayHasKey('name', $project);
        self::assertArrayHasKey('generatedAt', $project);
        self::assertArrayHasKey('qmxVersion', $project);
        self::assertTrue($project['scopedReporting']);
    }

    #[Test]
    public function itIncludesTheDocumentationAddressesInProjectMetadata(): void
    {
        $report = ReportBuilder::create()
            ->filesAnalyzed(1)
            ->filesSkipped(0)
            ->duration(0.1)
            ->build();

        $result = $this->builder->build($report, new FormatterContext());

        $project = $result['project'];
        self::assertSame(ProductIdentity::docsUrl(), $project['docs']);
        self::assertSame(ProductIdentity::llmsTxtUrl(), $project['llmsTxt']);
    }

    /**
     * `html-report/src/main.js`'s `renderFooter(project)` reads the
     * documentation addresses off the `project` object by literal key name
     * (`project.docs`, `project.llmsTxt`); nothing checks the two sides agree
     * on the spelling. A key renamed on either side — in this builder's
     * output or in the JS that reads it — would leave both this file's own
     * assertions and `main.js`'s tests green while the footer quietly stops
     * carrying the address, the same way {@see itIncludesTheDocumentationAddressesInProjectMetadata()}
     * cannot see a rename that updates its own literal along with the code.
     * This test reads `renderFooter`'s actual body instead of asserting a
     * literal, so a one-sided rename on either side shows up as a missing
     * key.
     */
    #[Test]
    public function itKeepsMainJsFooterKeysInAgreementWithProjectMetadata(): void
    {
        $report = ReportBuilder::create()
            ->filesAnalyzed(1)
            ->filesSkipped(0)
            ->duration(0.1)
            ->build();

        $result = $this->builder->build($report, new FormatterContext());
        $project = $result['project'];

        $mainJsPath = \dirname(__DIR__, 5) . '/html-report/src/main.js';
        $mainJs = file_get_contents($mainJsPath);
        self::assertIsString($mainJs, $mainJsPath . ' must be readable');

        $matched = preg_match('/function\s+renderFooter\(project\)\s*\{(.*?)\n\}/s', $mainJs, $functionMatch);
        self::assertSame(1, $matched, 'main.js must declare renderFooter(project)');
        self::assertArrayHasKey(1, $functionMatch);
        $body = $functionMatch[1];

        preg_match_all('/\bproject\.([A-Za-z_][A-Za-z0-9_]*)\b/', $body, $keyMatches);
        $keysReadByJs = array_unique($keyMatches[1]);

        self::assertContains('docs', $keysReadByJs, 'renderFooter(project) must still read `project.docs`');
        self::assertContains('llmsTxt', $keysReadByJs, 'renderFooter(project) must still read `project.llmsTxt`');

        foreach ($keysReadByJs as $key) {
            self::assertArrayHasKey(
                $key,
                $project,
                \sprintf(
                    'main.js\'s renderFooter(project) reads `project.%s`, which %s does not emit — the two sides'
                    . ' disagree on the key name',
                    $key,
                    HtmlTreeBuilder::class,
                ),
            );
        }
    }

    #[Test]
    public function itSetsScopedReportingFalseByDefault(): void
    {
        $report = ReportBuilder::create()
            ->filesAnalyzed(1)
            ->filesSkipped(0)
            ->duration(0.1)
            ->build();

        $result = $this->builder->build($report, new FormatterContext());

        self::assertFalse($result['project']['scopedReporting']);
    }

    #[Test]
    public function itIncludesOnlyHealthComputedMetricDefinitions(): void
    {
        $this->definitions = [
            new ComputedMetricDefinition(
                name: 'health.overall',
                formulas: ['class' => '100'],
                description: 'Overall health score',
                levels: [SymbolLevel::Class_, SymbolLevel::Namespace_, SymbolLevel::Project],
                inverted: false,
            ),
            new ComputedMetricDefinition(
                name: 'computed.custom',
                formulas: ['class' => '50'],
                description: 'Custom metric',
                levels: [SymbolLevel::Class_],
            ),
        ];

        $report = ReportBuilder::create()
            ->filesAnalyzed(1)
            ->filesSkipped(0)
            ->duration(0.1)
            ->build();

        $result = $this->builder->build($report, new FormatterContext());

        $defs = (array) $result['computedMetricDefinitions'];
        // Only health.* should be included
        self::assertArrayHasKey('health.overall', $defs);
        self::assertArrayNotHasKey('computed.custom', $defs);

        $healthDef = $defs['health.overall'];
        self::assertSame('Overall health score', $healthDef['description']);
        self::assertSame([0, 100], $healthDef['scale']);
        self::assertFalse($healthDef['inverted']);
    }

    #[Test]
    public function itFiltersInternalMetricsFromOutput(): void
    {
        $metrics = self::repository();

        self::addClass(
            $metrics,
            'App',
            'Service',
            MetricBag::fromArray([
                'complexity.ccn.sum' => 5,
                'internal:cache_key' => 42,
                'some:internal:value' => 99,
            ]),
            RelativePath::fromString('src/Service.php'),
            1,
        );

        $report = ReportBuilder::create()
            ->filesAnalyzed(1)
            ->filesSkipped(0)
            ->duration(0.1)
            ->metrics($metrics)
            ->build();

        $result = $this->builder->build($report, new FormatterContext());

        $classNode = $result['tree']['children'][0]['children'][0];
        $classMetrics = (array) $classNode['metrics'];
        self::assertArrayHasKey('complexity.ccn.sum', $classMetrics);
        self::assertArrayNotHasKey('internal:cache_key', $classMetrics);
        self::assertArrayNotHasKey('some:internal:value', $classMetrics);
    }

    #[Test]
    public function itNullsNanMetricValueInFinding(): void
    {
        $metrics = self::repository();

        self::addClass(
            $metrics,
            'App',
            'Service',
            MetricBag::fromArray(['maintainability.mi' => 50.0]),
            RelativePath::fromString('src/Service.php'),
            1,
        );

        $finding = self::finding(
            location: new Location(RelativePath::fromString('src/Service.php'), 10),
            symbolPath: SymbolPath::forClass('App', 'Service'),
            ruleName: 'maintainability.mi',
            code: 'maintainability.mi',
            message: 'Low maintainability',
            severity: Severity::Warning,
            metricValue: \NAN,
        );

        $report = ReportBuilder::create()
            ->filesAnalyzed(1)
            ->filesSkipped(0)
            ->duration(0.1)
            ->metrics($metrics)
            ->addFinding($finding)
            ->build();

        $result = $this->builder->build($report, new FormatterContext());

        $classNode = $result['tree']['children'][0]['children'][0];
        self::assertNull($classNode['violations'][0]['metricValue']);
    }

    #[Test]
    public function itLeavesMissingNamespaceAndProjectBagsEmpty(): void
    {
        $metrics = self::repository();

        self::addClass(
            $metrics,
            'App\\Service',
            'UserService',
            MetricBag::fromArray(['size.class-loc' => 100]),
            RelativePath::fromString('src/Service/UserService.php'),
            1,
        );
        self::addClass(
            $metrics,
            'App\\Service',
            'OrderService',
            MetricBag::fromArray(['size.class-loc' => 150]),
            RelativePath::fromString('src/Service/OrderService.php'),
            1,
        );

        $report = ReportBuilder::create()
            ->filesAnalyzed(2)
            ->filesSkipped(0)
            ->duration(0.1)
            ->metrics($metrics)
            ->build();

        $result = $this->builder->build($report, new FormatterContext());

        $tree = $result['tree'];
        // App -> Service -> [UserService, OrderService]
        $serviceNode = $tree['children'][0]['children'][0];
        self::assertSame('Service', $serviceNode['name']);

        $serviceMetrics = (array) $serviceNode['metrics'];
        self::assertSame([], $serviceMetrics);

        $rootMetrics = (array) $tree['metrics'];
        self::assertSame([], $rootMetrics);
    }

    #[Test]
    public function itForcesEmptyMetricsToJsonObject(): void
    {
        $metrics = self::repository();

        self::addClass(
            $metrics,
            'App',
            'EmptyClass',
            new MetricBag(),
            RelativePath::fromString('src/EmptyClass.php'),
            1,
        );

        $report = ReportBuilder::create()
            ->filesAnalyzed(1)
            ->filesSkipped(0)
            ->duration(0.1)
            ->metrics($metrics)
            ->build();

        $result = $this->builder->build($report, new FormatterContext());

        $classNode = $result['tree']['children'][0]['children'][0];
        // Encoding to JSON should produce {} not []
        $json = json_encode($classNode['metrics'], \JSON_THROW_ON_ERROR);
        self::assertSame('{}', $json);
    }

    #[Test]
    public function itOmitsChildrenFromArrayWhenEmpty(): void
    {
        $node = new HtmlTreeNode('test', 'test', 'class');
        $array = $node->toArray();

        self::assertArrayNotHasKey('children', $array);
    }

    #[Test]
    public function itIncludesChildrenInArrayWhenPresent(): void
    {
        $parent = new HtmlTreeNode('parent', 'parent', 'namespace');
        $child = new HtmlTreeNode('child', 'child', 'class');
        $parent->children[] = $child;

        $array = $parent->toArray();

        self::assertArrayHasKey('children', $array);
        self::assertCount(1, $array['children']);
        self::assertSame('child', $array['children'][0]['name']);
    }

    /**
     * The summary counts every finding of the report, so the tree has to hold
     * every one of them: a finding with no class node of its own lands on the
     * namespace its file opens, and one with no namespace either on the
     * project root.
     */
    #[Test]
    public function itAttachesEveryFindingSoTheTreeCountsWhatTheSummaryCounts(): void
    {
        $metrics = self::repository();
        $metrics->add(SymbolPath::forNamespace('App'), MetricBag::fromArray([]), null, null);
        $helpers = RelativePath::fromString('src/helpers.php');
        $metrics->add(SymbolPath::forFile($helpers), (new MetricBag())->withEntry(FileNamespaceIndex::LEXICAL_NAMESPACE_ENTRY, ['namespace' => 'App']), $helpers, 1);
        self::addClass(
            $metrics,
            'App',
            'Foo',
            MetricBag::fromArray(['complexity.ccn.sum' => 5]),
            RelativePath::fromString('src/Foo.php'),
            1,
        );

        $at = static fn(string $file, SymbolPath $symbol, string $code, string $message): Finding => self::finding(
            location: new Location($file === '' ? null : RelativePath::fromString($file), 1),
            symbolPath: $symbol,
            ruleName: $code,
            code: $code,
            message: $message,
            severity: Severity::Warning,
        );
        $report = ReportBuilder::create()
            ->filesAnalyzed(2)
            ->filesSkipped(0)
            ->duration(0.1)
            ->metrics($metrics)
            ->addFinding($at('src/Foo.php', SymbolPath::forClass('App', 'Foo'), 'complexity.ccn', 'on the class'))
            ->addFinding($at('src/Foo.php', SymbolPath::forFile(RelativePath::fromString('src/Foo.php')), 'code-smell.eval', 'in the class file'))
            ->addFinding($at('src/helpers.php', SymbolPath::forFile(RelativePath::fromString('src/helpers.php')), 'code-smell.debug-code', 'in a classless file'))
            ->addFinding($at('src/helpers.php', SymbolPath::forGlobalFunction('App', 'helper'), 'complexity.ccn', 'on a function'))
            ->addFinding($at('', SymbolPath::forProject(), 'complexity.ccn', 'on the project'))
            ->build();

        $result = $this->builder->build($report, new FormatterContext());
        $tree = $result['tree'];
        $namespace = $tree['children'][0];
        $class = $namespace['children'][0];

        self::assertSame(5, $result['summary']['totalViolations']);
        self::assertSame(5, $tree['violationCountTotal']);
        self::assertSame(['on the project'], array_column($tree['violations'], 'message'));
        self::assertSame(['in a classless file', 'on a function'], array_column($namespace['violations'], 'message'));
        self::assertSame(['on the class', 'in the class file'], array_column($class['violations'], 'message'));
    }

    /**
     * With every finding attached, the root's bottom-up debt is the report's
     * debt; nothing needs overriding from outside the tree.
     */
    #[Test]
    public function itAggregatesTheRootDebtFromEveryAttachedFinding(): void
    {
        $metrics = self::repository();
        $metrics->add(SymbolPath::forNamespace('App'), MetricBag::fromArray([]), null, null);
        self::addClass(
            $metrics,
            'App',
            'Foo',
            MetricBag::fromArray(['complexity.ccn.sum' => 5]),
            RelativePath::fromString('src/Foo.php'),
            1,
        );

        $findings = [
            self::finding(
                location: new Location(RelativePath::fromString('src/Foo.php'), 10),
                symbolPath: SymbolPath::forClass('App', 'Foo'),
                ruleName: 'complexity.ccn',
                code: 'complexity.ccn',
                message: 'Complex',
                severity: Severity::Error,
            ),
            self::finding(
                location: new Location(RelativePath::fromString('src/other.php'), null),
                symbolPath: SymbolPath::forFile(RelativePath::fromString('src/other.php')),
                ruleName: 'size.loc',
                code: 'size.loc',
                message: 'File too long',
                severity: Severity::Warning,
            ),
        ];
        $debt = new DebtCalculator(new RemediationTimeRegistry(StubChannelDeclarationRegistry::alwaysHigherMagnitude(), StubRemediationMinutes::withRealValues()));

        $report = ReportBuilder::create()->filesAnalyzed(2)->filesSkipped(0)->duration(0.1)->metrics($metrics)->addFindings($findings)->build();
        $result = $this->builder->build($report, new FormatterContext());

        self::assertSame($debt->calculate($findings)->totalMinutes, $result['tree']['debtMinutes']);
        self::assertSame($result['tree']['debtMinutes'], $result['summary']['totalDebtMinutes']);
    }

    private function catalog(): ComputedMetricDefinitionCatalogInterface
    {
        $catalog = self::createStub(ComputedMetricDefinitionCatalogInterface::class);
        $catalog->method('all')->willReturnCallback(fn(): array => $this->definitions);

        return $catalog;
    }

    private static function repository(): InMemoryMetricRepository
    {
        $keys = [
            'complexity.ccn.sum', 'size.class-loc', 'health.complexity',
            'normal', 'nan_val', 'inf_val', 'maintainability.mi',
            'negative_inf', 'computed.limit', 'computed.zero', ':private',
            'internal:cache_key', 'some:internal:value',
        ];

        return new InMemoryMetricRepository(array_map(
            static fn(string $key): MetricDefinition => new MetricDefinition($key, SymbolLevel::Class_),
            $keys,
        ));
    }

    private static function addClass(
        InMemoryMetricRepository $repository,
        string $namespace,
        string $name,
        MetricBag $metrics,
        RelativePath $file,
        int $line,
        int $ordinal = 0,
    ): void {
        $symbol = SymbolPath::forClass($namespace, $name);
        $repository->addSubject(
            MetricSubject::declaration(DeclarationPath::of($symbol, $file, DeclarationOrdinal::fromRank($ordinal))),
            $metrics,
            $file,
            $line,
        );
    }

    private static function addOwnedMethod(InMemoryMetricRepository $repository, string $namespace, string $class, string $method, RelativePath $file): void
    {
        $owner = DeclarationPath::of(SymbolPath::forClass($namespace, $class), $file, DeclarationOrdinal::fromRank(0));
        $repository->addCallable(new CallableWithMetrics(
            DeclarationPath::of(SymbolPath::forMethod($namespace, $class, $method), $file, DeclarationOrdinal::fromRank(0)),
            0,
            CallableKind::Method,
            null,
            $owner,
            $owner,
            new MetricBag(),
        ));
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
    public function itCarriesPreparedNullableDecompositionToTheViewer(): void
    {
        $coverage = \Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Score\HealthCoverage::over(
            0,
            2,
            \Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Score\CoverageUnit::Classes,
            'cohesion.tcc.count',
        );
        $score = new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Score\HealthScore(
            'cohesion',
            null,
            'Not measured',
            50.0,
            25.0,
            $coverage,
            [
                new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Score\DecompositionItem('cohesion.tcc.avg', 'TCC', null, '> 0.5', 'higher', '', coverage: $coverage),
            ],
        );
        $payload = $this->builder->build(new \Qualimetrix\Reporting\Contract\Report\Report(
            fileNamespaces: \Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex::fromRepository(null),
            findings: [],
            filesAnalyzed: 1,
            filesSkipped: 0,
            duration: 0.0,
            health: new \Qualimetrix\Reporting\Contract\Report\ReportHealth(summary: new \Qualimetrix\Analysis\Evidence\ComputedMetrics\Health\Contract\Summary\HealthSummary(['cohesion' => $score], [], [])),
        ), new FormatterContext());
        $data = json_decode(json_encode($payload, \JSON_THROW_ON_ERROR), true, 512, \JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('health.cohesion', $data['summary']['healthScores']);
        self::assertNull($data['summary']['healthScores']['health.cohesion']);
        self::assertNull($data['summary']['healthDecomposition']['health.cohesion'][0]['value']);
        self::assertSame('not-measured', $data['summary']['healthDecomposition']['health.cohesion'][0]['coverage']['state']);
    }

}
