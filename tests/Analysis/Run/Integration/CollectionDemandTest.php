<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Run\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Definition\ComputedMetricDefinitionCatalogInterface;
use Qualimetrix\Analysis\Finding\Contract\RuleConfigurationInterface;
use Qualimetrix\Analysis\Run\Contract\Pipeline\AnalysisPipelineInterface;
use Qualimetrix\Analysis\Run\Contract\Pipeline\MetricRequirement;
use Qualimetrix\Analysis\Run\Measurement\CollectionDemand;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Tests\Infrastructure\Console\Support\PreparedAnalysis;

#[CoversClass(CollectionDemand::class)]
final class CollectionDemandTest extends TestCase
{
    /** @return iterable<string, array{array<string, mixed>, ?string}> */
    public static function optionalMetrics(): iterable
    {
        $architecture = ['only_rules' => ['architecture.*']];
        yield 'architecture' => [$architecture, CollectionDemand::ArchitectureOnly->reason()];
        yield 'mixed' => [['only_rules' => ['architecture.*', 'complexity.ccn']], null];
        yield 'custom formula' => [$architecture + [
            'computed_metrics' => ['computed.constant' => ['formula' => '42', 'levels' => ['project']]],
        ], null];
    }

    /** @param array<string, mixed> $config */
    #[Test]
    #[DataProvider('optionalMetrics')]
    public function itPublishesTheActualMeasurementOnEachInvocation(array $config, ?string $reason): void
    {
        $root = AbsolutePath::fromString(\dirname(__DIR__, 2) . '/Policy/Architecture/Fixtures/RelationsSample/Domain');
        $config['architecture'] = ['layers' => [['name' => 'all', 'patterns' => ['**']]]];
        $fixture = PreparedAnalysis::start($root, [$root], $config);
        try {
            $pipeline = $fixture->container()->get(AnalysisPipelineInterface::class);
            self::assertInstanceOf(AnalysisPipelineInterface::class, $pipeline);
            $configuration = $fixture->prepared()->runConfiguration;
            $before = $pipeline->analyze($configuration)->measured;
            $optional = $pipeline->analyze($configuration, requirement: MetricRequirement::Optional)->measured;
            $after = $pipeline->analyze($configuration)->measured;

            self::assertTrue($before->coverage->isComplete());
            self::assertEquals($before->coverage, $optional->coverage);
            self::assertNull($before->metricsNotCollectedReason);
            self::assertSame($reason, $optional->metricsNotCollectedReason);
            self::assertNull($after->metricsNotCollectedReason);
            self::assertNotEmpty(iterator_to_array($before->repository->allCallables()));
            self::assertSame($reason !== null, iterator_to_array($optional->repository->allCallables()) === []);
            self::assertNotEmpty(iterator_to_array($after->repository->allCallables()));
        } finally {
            $fixture->close();
        }
    }

    #[Test]
    public function itRequiresMeasurementBeforePreflight(): void
    {
        $catalog = self::createStub(ComputedMetricDefinitionCatalogInterface::class);
        $rules = self::createStub(RuleConfigurationInterface::class);
        $rules->method('enablement')->willReturn(null);
        self::assertTrue(CollectionDemand::forOptionalMetrics($rules, $catalog)->collectsMetrics());
    }

    /** @return iterable<string, array{array<string, mixed>, CollectionDemand}> */
    public static function selections(): iterable
    {
        $architecture = ['only_rules' => ['architecture.*']];
        yield 'default' => [[], CollectionDemand::Full];
        yield 'architecture' => [$architecture, CollectionDemand::ArchitectureOnly];
        yield 'renormalized built-ins' => [$architecture + ['exclude_health' => ['typing']], CollectionDemand::ArchitectureOnly];
        yield 'all dimensions excluded' => [$architecture + [
            'exclude_health' => ['typing', 'complexity', 'cohesion', 'coupling', 'maintainability'],
        ], CollectionDemand::ArchitectureOnly];
        foreach (['layer-violation', 'layer-declaration', 'circular-dependency'] as $name) {
            yield $name => [['only_rules' => ['architecture.' . $name]], CollectionDemand::ArchitectureOnly];
        }
        yield 'unassigned' => [[
            'only_rules' => ['architecture.unassigned-class'],
            'rules' => ['architecture.unassigned-class' => ['mode' => 'warn']],
        ], CollectionDemand::ArchitectureOnly];
        foreach (['code-smell.*', 'security.*', 'complexity.ccn', 'annotation.directive'] as $selector) {
            yield $selector => [['only_rules' => [$selector]], CollectionDemand::Full];
            yield 'mixed ' . $selector => [['only_rules' => ['architecture.*', $selector]], CollectionDemand::Full];
        }
        yield 'custom formula' => [$architecture + [
            'computed_metrics' => ['computed.bad' => ['formula' => '1 / 0', 'levels' => ['project']]],
        ], CollectionDemand::Full];
        yield 'replaced built-in' => [$architecture + [
            'computed_metrics' => ['health.overall' => ['formula' => '55']],
        ], CollectionDemand::Full];
        yield 'threshold only' => [$architecture + [
            'computed_metrics' => ['health.overall' => ['warning' => 60]],
        ], CollectionDemand::ArchitectureOnly];
    }

    /**
     * @param array<string, mixed> $config
     */
    #[Test]
    #[DataProvider('selections')]
    public function itJudgesTheEffectiveSelectionAndFormulaCatalog(array $config, CollectionDemand $expected): void
    {
        $root = AbsolutePath::fromString(\dirname(__DIR__, 2) . '/Policy/Architecture/Fixtures');
        $config['architecture'] = ['layers' => [['name' => 'all', 'patterns' => ['**']]]];
        $fixture = PreparedAnalysis::start($root, [$root], $config);
        try {
            $rules = $fixture->container()->get(RuleConfigurationInterface::class);
            $catalog = $fixture->container()->get(ComputedMetricDefinitionCatalogInterface::class);
            self::assertInstanceOf(RuleConfigurationInterface::class, $rules);
            self::assertInstanceOf(ComputedMetricDefinitionCatalogInterface::class, $catalog);
            $demand = CollectionDemand::forOptionalMetrics($rules, $catalog);
            self::assertSame($expected, $demand);
            self::assertSame($expected === CollectionDemand::Full, $demand->collectsMetrics());
            if (!$demand->collectsMetrics()) {
                self::assertSame('only architecture rules were selected', $demand->reason());
            }
        } finally {
            $fixture->close();
        }
    }
}
