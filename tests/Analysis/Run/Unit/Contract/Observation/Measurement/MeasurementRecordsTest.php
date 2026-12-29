<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Run\Unit\Contract\Observation\Measurement;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Definition\ComputedMetricDefinition;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Definition\ResolvedComputedMetricDefinitions;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Evaluation\ComputedMetricEvaluationSummary;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Evaluation\ComputedMetricValueAbsence;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\AggregationStrategy;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\ClassKeyScope;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricDefinition;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricDefinitionCatalogInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Repository\InMemoryMetricRepository;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ProjectScopeJudgement;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\SubjectCoverageFacts;
use Qualimetrix\Analysis\Policy\Inline\Contract\DirectiveObservations;
use Qualimetrix\Analysis\ProjectManifest\Contract\ComposerAutoloadSection;
use Qualimetrix\Analysis\ProjectManifest\Contract\ComposerManifestFacts;
use Qualimetrix\Analysis\ProjectManifest\Contract\ManifestReadState;
use Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeMeasurement;
use Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeReason;
use Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeState;
use Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeUniverse;
use Qualimetrix\Analysis\Run\Contract\Coverage\AnalysisCoverage;
use Qualimetrix\Analysis\Run\Contract\Observation\Measurement\MeasurementRecords;
use Qualimetrix\Analysis\Run\Contract\Pipeline\AnalysisResult;
use Qualimetrix\Analysis\Run\Contract\Pipeline\MeasuredRunResult;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\MetricSubject;
use Qualimetrix\Core\Symbol\SymbolLevel;
use Qualimetrix\Core\Symbol\SymbolPath;
use WeakReference;

#[CoversClass(MeasurementRecords::class)]
final class MeasurementRecordsTest extends TestCase
{
    #[Test]
    public function itKeepsZeroAndBothDuplicateDeclarationRanksSeparate(): void
    {
        $definitions = [new MetricDefinition('complexity.wmc', SymbolLevel::Class_)];
        $repository = new InMemoryMetricRepository($definitions);
        $expected = [];
        foreach (['A.php', 'A.php', 'B.php'] as $value => $path) {
            $file = RelativePath::fromString($path);
            $symbol = SymbolPath::forClass('App', $value === 2 ? 'widget' : 'Widget');
            $subject = MetricSubject::declaration(DeclarationPath::of($symbol, $file, DeclarationOrdinal::fromRank($value % 2)));
            $expected[] = $subject->toCanonical();
            $repository->addSubject($subject, MetricBag::fromArray(['complexity.wmc' => $value]), $file, $value + 1);
        }
        $result = self::runResult($repository);
        $weak = WeakReference::create($result->measured);
        $records = MeasurementRecords::fromResult($result, self::catalog($definitions), new ResolvedComputedMetricDefinitions([]));
        self::assertNotNull($result->measured->projectScope);
        self::assertTrue($records->measures($result->measured->projectScope));
        self::assertFalse($records->measures(clone $result->measured->projectScope));
        $subjects = iterator_to_array($records->subjects());
        self::assertSame($expected, array_column(\array_slice($subjects, 1), 1));
        self::assertSame([null, 1, 1, 1], array_column($subjects, 3));
        self::assertSame([[2, 1, 0, 0], [3, 1, 1, 0], [4, 1, 2, 0]], iterator_to_array($records->values()));
        unset($result);
        self::assertNull($weak->get());
    }

    #[Test]
    public function itStoresAnOverlayOnceAndRetainsAnEmptyClassAndRawIdentity(): void
    {
        $definitions = [new MetricDefinition('graph', SymbolLevel::Class_, classKeyScope: ClassKeyScope::LogicalName)];
        $repository = new InMemoryMetricRepository($definitions);
        $file = RelativePath::fromString("raw\xFF.php");
        foreach (['Widget', 'widget', 'EmptyClass'] as $name) {
            $path = SymbolPath::forClass('App', $name);
            $subject = MetricSubject::declaration(DeclarationPath::of($path, $file, DeclarationOrdinal::fromRank(0)));
            $repository->addSubject($subject, new MetricBag(), $file, 7);
        }
        $repository->add(SymbolPath::forClass('App', 'Widget'), MetricBag::fromArray(['graph' => 5]), null, null);
        $result = self::runResult($repository);
        $records = MeasurementRecords::fromResult($result, self::catalog($definitions), new ResolvedComputedMetricDefinitions([]));
        $subjects = iterator_to_array($records->subjects());
        self::assertSame([null, null, 1, 1, 2], array_column($subjects, 3));
        self::assertSame(['App', 'widget', null, "raw\xFF.php", 7, 0, null, null, false], $subjects[3][4]);
        self::assertSame([[1, 1, 5, 0]], iterator_to_array($records->values()));
    }

    #[Test]
    public function itPreservesNumericTypesAndBitsAndOmitsPrivateKeys(): void
    {
        $repository = new InMemoryMetricRepository();
        $numbers = [\PHP_INT_MIN, \PHP_INT_MAX, -0.0, 1.0, \INF, -\INF, \NAN];
        $definitions = [];
        $bag = new MetricBag();
        foreach ($numbers as $i => $number) {
            $definitions[] = new MetricDefinition('value' . $i, SymbolLevel::Project);
            $bag = $bag->with('value' . $i, $number);
        }
        $repository->add(SymbolPath::forProject(), $bag->with('internal:key', 5), null, null);
        $result = self::runResult($repository);
        $records = MeasurementRecords::fromResult($result, self::catalog($definitions), new ResolvedComputedMetricDefinitions([]));
        $values = array_column(iterator_to_array($records->values()), 2);
        self::assertCount(\count($numbers), $values);
        foreach ($numbers as $i => $number) {
            if (\is_float($number)) {
                self::assertIsFloat($values[$i]);
                self::assertSame(pack('E', $number), pack('E', $values[$i]));
            } else {
                self::assertSame($number, $values[$i]);
            }
        }
    }

    #[Test]
    public function itKeepsEffectiveKeysAndMergedAbsenceSamplesWithoutPrivateScopePaths(): void
    {
        $definitions = [new MetricDefinition('cost', SymbolLevel::File, ['project' => [AggregationStrategy::Average]])];
        $formula = new ComputedMetricDefinition('computed.cost', ['namespace' => '42'], '', [SymbolLevel::Project]);
        $subject = MetricSubject::aggregate(SymbolPath::forProject());
        $summary = new ComputedMetricEvaluationSummary([
            new ComputedMetricValueAbsence('computed.cost', SymbolLevel::Project, 2, 0, ['b', 'a'], [$subject]),
            new ComputedMetricValueAbsence('computed.cost', SymbolLevel::Project, 1, 4, ['a'], [$subject]),
        ]);
        $result = self::runResult(new InMemoryMetricRepository(), $summary);
        $records = MeasurementRecords::fromResult($result, self::catalog($definitions), new ResolvedComputedMetricDefinitions([$formula]));
        $rows = iterator_to_array($records->definitions());
        self::assertSame(['cost', 'cost.avg', 'cost.count', 'computed.cost'], array_column($rows, 2));
        self::assertSame(['aggregate', 'configured', 'namespace', '42'], $rows[3][3]);
        self::assertSame([], iterator_to_array($records->subjects()));
        self::assertSame([
            ['scope', 'narrowed'], ['reason', 'installed-configuration'],
            ['absence', 'project', 'computed.cost', 3, 4],
            ['missing', 'a'], ['missing', 'b'], ['sample', $subject->toCanonical()],
        ], iterator_to_array($records->summary()));
    }

    /** @param list<MetricDefinition> $definitions */
    private static function catalog(array $definitions): MetricDefinitionCatalogInterface
    {
        $catalog = self::createStub(MetricDefinitionCatalogInterface::class);
        $catalog->method('all')->willReturn($definitions);

        return $catalog;
    }

    private static function runResult(InMemoryMetricRepository $repository, ComputedMetricEvaluationSummary $summary = new ComputedMetricEvaluationSummary()): AnalysisResult
    {
        $judgement = new ProjectScopeJudgement();
        $facts = SubjectCoverageFacts::fromMeasured($judgement, [], []);
        $root = AbsolutePath::fromString('/project');
        $autoload = new ComposerAutoloadSection([], true);
        $manifest = new ComposerManifestFacts($root, ManifestReadState::Absent, null, 'vendor', $autoload, $autoload, []);
        $universe = new ProjectScopeUniverse($root, true, [], [], [ProjectScopeReason::installedConfiguration('/private/config')], false, [], $manifest);
        $scope = new ProjectScopeMeasurement($universe, [], ProjectScopeState::Narrowed, [], $judgement);

        return AnalysisResult::fromRun(
            new MeasuredRunResult($repository, new AnalysisCoverage([], [], []), null, $scope, 0.0, $facts),
            new DirectiveObservations([], []),
            null,
            [],
            $summary,
        );
    }
}
