<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Run\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Definition\ComputedMetricDefinitionCatalogInterface;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Definition\ResolvedComputedMetricDefinitions;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricDefinitionCatalogInterface;
use Qualimetrix\Analysis\Run\Contract\Observation\Measurement\MeasurementMode;
use Qualimetrix\Analysis\Run\Contract\Observation\Measurement\MeasurementRecords;
use Qualimetrix\Analysis\Run\Contract\Pipeline\AnalysisPipelineInterface;
use Qualimetrix\Analysis\Run\Contract\Pipeline\AnalysisResult;
use Qualimetrix\Analysis\Run\Contract\Pipeline\MetricRequirement;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Tests\Infrastructure\Console\Support\PreparedAnalysis;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(MeasurementRecords::class)]
final class MeasurementRecordsTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/qmx-measurements-' . bin2hex(random_bytes(8));
        mkdir($this->root);
        file_put_contents($this->root . '/A.php', '<?php namespace App;
            class Zero {}
            class One extends Missing { public function f() {} }
            class Two { public function g(bool $a) { if ($a) { return; } } }
            class Cycle extends Loop {}
            class Loop extends Cycle {}
            function capped(bool $a) {' . str_repeat('if ($a) { echo 1; }', 70) . '}');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    #[Test]
    public function itProjectsEveryLevelAndOwnerQualityWithOnlyArchitectureRules(): void
    {
        [$result, $records] = $this->capture(MetricRequirement::Required, [
            'computed_metrics' => ['computed.constant' => ['formula' => '42', 'levels' => ['project']]],
        ]);
        self::assertSame(MeasurementMode::Full, $records->mode());
        self::assertNull($records->reason());
        $definitions = array_column(iterator_to_array($records->definitions()), null, 0);
        $subjects = array_column(iterator_to_array($records->subjects()), null, 0);
        self::assertSame(range(1, \count($definitions)), array_keys($definitions));
        self::assertSame(range(1, \count($subjects)), array_keys($subjects));
        $previous = [0, 0];
        $values = [];
        $levels = [];
        foreach ($records->values() as [$subject, $definition, $value, $quality]) {
            self::assertGreaterThan($previous, [$subject, $definition]);
            $previous = [$subject, $definition];
            [, $level, $key] = $definitions[$definition];
            $levels[$level] = true;
            [, , $kind, , $metadata] = $subjects[$subject];
            $values[$metadata[1] ?? $metadata[2] ?? $kind][$key] = [$value, $quality];
        }
        self::assertEqualsCanonicalizing(['class', 'callable', 'file', 'namespace', 'project'], array_keys($levels));
        self::assertSame([0, 0], $values['Zero']['complexity.wmc']);
        self::assertSame([1, 0], $values['One']['complexity.wmc']);
        self::assertSame([2, 0], $values['Two']['complexity.wmc']);
        self::assertSame(1, $values['Zero']['design.dit'][1]);
        self::assertSame(2, $values['One']['design.dit'][1]);
        self::assertArrayNotHasKey('design.dit', $values['Cycle']);
        self::assertSame(3, $values['capped']['complexity.npath'][1]);
        self::assertEquals([42, 0], $values['project']['computed.constant']);
    }

    #[Test]
    public function itRetainsTheOptionalRunReasonAndDefinitionsWithoutForcingMeasurement(): void
    {
        [$result, $records] = $this->capture(MetricRequirement::Optional, []);
        self::assertSame(MeasurementMode::None, $records->mode());
        self::assertNotNull($records->reason());
        $keys = array_column(iterator_to_array($records->definitions()), 2);
        self::assertContains('complexity.wmc', $keys);
        self::assertContains('code-smell.unused-private.total', $keys);
        self::assertNotContains('code-smell.unused-private.method', $keys);
        self::assertNotContains('code-smell.unused-private.property', $keys);
        self::assertNotContains('code-smell.unused-private.constant', $keys);
        self::assertNotEmpty(iterator_to_array($records->subjects()));
        self::assertSame([], iterator_to_array($records->values()));
        self::assertSame(['scope', $result->measured->projectScope?->state()->value], iterator_to_array($records->summary())[0]);
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return array{AnalysisResult,MeasurementRecords}
     */
    private function capture(MetricRequirement $requirement, array $config): array
    {
        $root = AbsolutePath::fromString($this->root);
        $fixture = PreparedAnalysis::start($root, [$root], $config + [
            'only_rules' => ['architecture.layer-violation'],
            'architecture' => ['layers' => [['name' => 'all', 'patterns' => ['**']]]],
        ], static function (ContainerBuilder $container): void {
            $container->getAlias(MetricDefinitionCatalogInterface::class)->setPublic(true);
            $container->getAlias(ComputedMetricDefinitionCatalogInterface::class)->setPublic(true);
        });
        try {
            $pipeline = $fixture->container()->get(AnalysisPipelineInterface::class);
            $catalog = $fixture->container()->get(MetricDefinitionCatalogInterface::class);
            $formulas = $fixture->container()->get(ComputedMetricDefinitionCatalogInterface::class);
            self::assertInstanceOf(AnalysisPipelineInterface::class, $pipeline);
            self::assertInstanceOf(MetricDefinitionCatalogInterface::class, $catalog);
            self::assertInstanceOf(ComputedMetricDefinitionCatalogInterface::class, $formulas);
            $resolved = new ResolvedComputedMetricDefinitions($formulas->all());
            $result = $pipeline->analyze($fixture->prepared()->runConfiguration, $requirement);

            return [$result, MeasurementRecords::fromResult($result, $catalog, $resolved)];
        } finally {
            $fixture->close();
        }
    }
}
