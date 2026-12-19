<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Measurement\Aggregation;

use LogicException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\DerivedCollectorInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\FileMeasurementCollectorInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\GlobalContextCollectorInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MeasurementAggregationInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricCollectorInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricDefinition;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricDefinitionCatalogInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricName;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricReach;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricReachCatalogInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricRepositoryInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\NamespaceTree;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\TraitComposition\TraitCompositionCheckInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\TraitComposition\TraitCompositionOwner;
use Qualimetrix\Core\Profiler\Contract\ProfilerInterface;
use Qualimetrix\Core\Symbol\SymbolLevel;

/** Owns initial aggregation, global collection, and global re-aggregation. */
final class MeasurementAggregationService implements MeasurementAggregationInterface, MetricReachCatalogInterface, MetricDefinitionCatalogInterface
{
    /** @var list<GlobalContextCollectorInterface> */
    private readonly array $sortedCollectors;

    /** @var list<MetricDefinition> */
    private readonly array $allDefinitions;

    /** @var list<MetricDefinition> */
    private readonly array $globalDefinitions;

    /** @var array<string, MetricReach> */
    private readonly array $reachByMetric;

    /** @param iterable<GlobalContextCollectorInterface> $collectors */
    public function __construct(
        iterable $collectors,
        FileMeasurementCollectorInterface $fileCollector,
        private readonly ProfilerInterface $profiler,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
        $regularCollectors = $fileCollector->getCollectors();
        $derivedCollectors = $fileCollector->getDerivedCollectors();
        $this->sortedCollectors = (new GlobalCollectorSorter())->sort(
            $collectors,
            self::providedMetrics($regularCollectors, $derivedCollectors),
        );
        $regularDefinitions = AggregationHelper::collectDefinitions($regularCollectors);
        $derivedDefinitions = self::definitions($derivedCollectors);
        $this->globalDefinitions = self::definitions($this->sortedCollectors);
        $this->allDefinitions = [
            ...$regularDefinitions,
            ...$derivedDefinitions,
            ...$this->globalDefinitions,
            new MetricDefinition(name: MetricName::SIZE_SYMBOL_METHOD_COUNT, collectedAt: SymbolLevel::Class_, directPublicationLevels: [SymbolLevel::Namespace_, SymbolLevel::Project]),
            new MetricDefinition(name: MetricName::SIZE_SYMBOL_CLASS_COUNT, collectedAt: SymbolLevel::Namespace_, directPublicationLevels: [SymbolLevel::Project]),
            new MetricDefinition(name: MetricName::SIZE_SYMBOL_DECLARING_NAMESPACE_COUNT, collectedAt: SymbolLevel::Project),
        ];
        $reachByMetric = array_fill_keys(self::providedMetrics($regularCollectors, $derivedCollectors), MetricReach::Members);
        // Aggregation writes these metrics directly rather than through a collector.
        foreach ([MetricName::SIZE_SYMBOL_METHOD_COUNT, MetricName::SIZE_SYMBOL_CLASS_COUNT, MetricName::SIZE_SYMBOL_DECLARING_NAMESPACE_COUNT, MetricName::COMPLEXITY_WMC] as $key) {
            $reachByMetric[$key] = MetricReach::Members;
        }
        foreach ($this->sortedCollectors as $collector) {
            foreach ($collector->provides() as $key) {
                $reachByMetric[$key] = $collector->getMetricReach();
            }
        }
        $this->reachByMetric = $reachByMetric;
    }

    public function metricReach(string $metricKey): MetricReach
    {
        return $this->reachByMetric[MetricName::base($metricKey)]
            ?? throw new LogicException(\sprintf('Unknown measured metric "%s".', $metricKey));
    }

    public function all(): array
    {
        return $this->allDefinitions;
    }

    public function completeDeclarations(MetricRepositoryInterface $repository, DependencyGraphInterface $dependencies): NamespaceTree
    {
        $checks = [];
        foreach ($this->sortedCollectors as $collector) {
            if (!$collector instanceof TraitCompositionCheckInterface) {
                continue;
            }
            $key = $collector->owner()->value;
            if (isset($checks[$key])) {
                throw new LogicException("Duplicate trait composition check: $key");
            }
            $checks[$key] = $collector->prepareCompositionCheck($dependencies, $repository);
        }

        $ordered = [];
        foreach (TraitCompositionOwner::cases() as $owner) {
            $ordered[] = $checks[$owner->value] ?? throw new LogicException("Missing trait composition check: $owner->value");
        }
        foreach ($ordered as $check) {
            $check();
        }

        return new NamespaceTree($repository->getNamespaces());
    }

    public function aggregate(MetricRepositoryInterface $repository, DependencyGraphInterface $dependencies): NamespaceTree
    {
        $profiler = $this->profiler;
        $phaseStartTime = hrtime(true);
        $this->logger->debug('Starting aggregation phase');
        self::start($profiler, 'aggregation');
        $namespaceTree = (new MetricAggregator($this->allDefinitions, $profiler))->aggregate($repository);
        self::stop($profiler, 'aggregation');
        $this->logger->info('Aggregation completed', [
            'duration' => \sprintf('%.2fs', (hrtime(true) - $phaseStartTime) / 1e9),
        ]);

        if ($this->sortedCollectors !== []) {
            $this->logger->debug('Running global collectors', ['count' => \count($this->sortedCollectors)]);
        }
        self::start($profiler, 'global');
        try {
            foreach ($this->sortedCollectors as $collector) {
                $collector->calculate($dependencies, $repository);
            }
        } finally {
            self::stop($profiler, 'global');
        }

        if ($this->globalDefinitions !== []) {
            self::start($profiler, 'aggregation.global');
            (new MetricAggregator($this->globalDefinitions, $profiler))->aggregate($repository, $namespaceTree);
            self::stop($profiler, 'aggregation.global');
        }

        return $namespaceTree;
    }

    /**
     * Metric names the earlier phases put into the repository, against which the
     * global collectors' requires() is checked.
     *
     * @param iterable<DerivedCollectorInterface|MetricCollectorInterface> ...$collectorSets
     *
     * @return list<string>
     */
    private static function providedMetrics(iterable ...$collectorSets): array
    {
        $metrics = [];
        foreach ($collectorSets as $collectors) {
            foreach ($collectors as $collector) {
                array_push($metrics, ...$collector->provides());
            }
        }

        return $metrics;
    }

    /**
     * @param iterable<DerivedCollectorInterface|GlobalContextCollectorInterface> $collectors
     *
     * @return list<MetricDefinition>
     */
    private static function definitions(iterable $collectors): array
    {
        $definitions = [];
        foreach ($collectors as $collector) {
            array_push($definitions, ...$collector->getMetricDefinitions());
        }

        return $definitions;
    }

    private static function start(ProfilerInterface $profiler, string $name): void
    {
        $profiler->start($name, 'pipeline');
    }

    private static function stop(ProfilerInterface $profiler, string $name): void
    {
        $profiler->stop($name);
    }
}
