<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Coupling\ClassRank;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\AggregationStrategy;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\ClassKeyScope;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\GlobalContextCollectorInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricDefinition;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricName;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricReach;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricRepositoryInterface;
use Qualimetrix\Core\Symbol\LogicalClassPath;
use Qualimetrix\Core\Symbol\MetricSubject;
use Qualimetrix\Core\Symbol\SymbolLevel;
use Qualimetrix\Core\Symbol\SymbolPath;

/**
 * Computes ClassRank using the PageRank algorithm on the dependency graph.
 *
 * Direction: A depends on B => A "votes" for B (link from A to B).
 * This means classes with many dependents (high afferent coupling) get higher ranks.
 *
 * Dangling nodes (classes with no outgoing dependencies) distribute their
 * weight evenly across all nodes.
 *
 * Parameters:
 * - Damping factor: 0.85
 * - Convergence epsilon: 1e-6
 * - Maximum iterations: 100
 *
 * Namespace aggregates sample each physical class declaration: the logical-name
 * ClassRank value repeats in every declaration's view. Their sum/count/average
 * are declaration-weighted; the underlying graph algorithm still uses logical names.
 */
final class ClassRankCollector implements GlobalContextCollectorInterface
{
    private const float DAMPING_FACTOR = 0.85;
    private const float EPSILON = 1e-6;
    private const int MAX_ITERATIONS = 100;

    public function getName(): string
    {
        return 'classRank';
    }

    public function requires(): array
    {
        return [MetricName::COUPLING_CA, MetricName::COUPLING_CE];
    }

    public function getMetricReach(): MetricReach
    {
        return MetricReach::Run;
    }

    public function provides(): array
    {
        return [MetricName::COUPLING_CLASS_RANK, MetricName::COUPLING_CLASS_RANK_SHARE];
    }

    public function getMetricDefinitions(): array
    {
        return [
            new MetricDefinition(
                name: MetricName::COUPLING_CLASS_RANK,
                collectedAt: SymbolLevel::Class_,
                classKeyScope: ClassKeyScope::LogicalName,
                aggregations: [
                    SymbolLevel::Namespace_->value => [
                        AggregationStrategy::Max,
                        AggregationStrategy::Average,
                        AggregationStrategy::Percentile95,
                    ],
                    SymbolLevel::Project->value => [
                        AggregationStrategy::Max,
                        AggregationStrategy::Average,
                        AggregationStrategy::Percentile95,
                    ],
                ],
            ),
            new MetricDefinition(
                name: MetricName::COUPLING_CLASS_RANK_SHARE,
                collectedAt: SymbolLevel::Class_,
                classKeyScope: ClassKeyScope::LogicalName,
                aggregations: [
                    SymbolLevel::Namespace_->value => [
                        AggregationStrategy::Max,
                        AggregationStrategy::Average,
                        AggregationStrategy::Percentile95,
                    ],
                    SymbolLevel::Project->value => [
                        AggregationStrategy::Max,
                        AggregationStrategy::Average,
                        AggregationStrategy::Percentile95,
                    ],
                ],
            ),
        ];
    }

    public function calculate(
        DependencyGraphInterface $graph,
        MetricRepositoryInterface $repository,
    ): void {
        $projectClasses = [];
        foreach ($graph->getAllClasses() as $symbolPath) {
            if ($repository->hasSubject(MetricSubject::logicalClass(new LogicalClassPath($symbolPath)))) {
                $projectClasses[$symbolPath->toCanonical()] = $symbolPath;
            }
        }

        $n = \count($projectClasses);

        // Empty graph: skip, no metrics written
        if ($n === 0) {
            return;
        }

        $ranks = $n === 1 ? [1.0] : $this->computePageRank($n, $this->outgoingLinks($graph, $projectClasses));
        foreach (array_values($projectClasses) as $i => $symbolPath) {
            $subject = MetricSubject::logicalClass(new LogicalClassPath($symbolPath));
            $repository->addSubjectScalar($subject, MetricName::COUPLING_CLASS_RANK, $ranks[$i]);
            $repository->addSubjectScalar($subject, MetricName::COUPLING_CLASS_RANK_SHARE, $ranks[$i] * $n);
        }
    }

    /**
     * @param array<string, SymbolPath> $projectClasses Indexed by canonical name in rank order
     *
     * @return list<list<int>>
     */
    private function outgoingLinks(DependencyGraphInterface $graph, array $projectClasses): array
    {
        $classIndex = array_flip(array_keys($projectClasses));
        $outLinks = [];
        foreach ($projectClasses as $source => $symbolPath) {
            $targets = [];
            foreach ($graph->getClassDependencies($symbolPath) as $dep) {
                $targetKey = $dep->targetLogical()->toCanonical();
                if ($targetKey !== $source && isset($classIndex[$targetKey])) {
                    $targets[$targetKey] = $classIndex[$targetKey];
                }
            }
            $outLinks[] = array_values($targets);
        }

        return $outLinks;
    }

    /**
     * Computes PageRank scores for the given graph.
     *
     * @param int $n Number of nodes
     * @param array<int, list<int>> $outLinks Adjacency list (node -> list of targets)
     *
     * @return array<int, float> PageRank scores indexed by node
     */
    private function computePageRank(int $n, array $outLinks): array
    {
        $d = self::DAMPING_FACTOR;
        $baseRank = (1.0 - $d) / $n;

        // Initialize all ranks to 1/N
        $ranks = array_fill(0, $n, 1.0 / $n);

        // Pre-compute out-degree for each node
        $outDegree = array_map(\count(...), $outLinks);
        $dangling = array_keys($outDegree, 0, true);
        $linked = array_filter($outDegree, static fn(int $degree): bool => $degree > 0);

        for ($iter = 0; $iter < self::MAX_ITERATIONS; $iter++) {
            // Compute dangling node contribution (nodes with no outgoing links)
            $danglingSum = 0.0;
            foreach ($dangling as $i) {
                $danglingSum += $ranks[$i];
            }
            $danglingContribution = $d * $danglingSum / $n;

            // Compute new ranks
            /** @var list<float> $newRanks */
            $newRanks = array_fill(0, $n, $baseRank + $danglingContribution);

            // Add contributions from incoming links
            foreach ($linked as $i => $degree) {
                $contribution = $d * $ranks[$i] / $degree;
                foreach ($outLinks[$i] as $target) {
                    $newRanks[$target] += $contribution;
                }
            }

            // Check convergence
            $diff = 0.0;
            for ($i = 0; $i < $n; $i++) {
                $diff += abs($newRanks[$i] - $ranks[$i]);
            }

            $ranks = $newRanks;

            if ($diff < self::EPSILON) {
                break;
            }
        }

        return $ranks;
    }
}
