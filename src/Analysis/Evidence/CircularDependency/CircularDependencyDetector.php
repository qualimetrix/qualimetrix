<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\CircularDependency;

use LogicException;
use Qualimetrix\Analysis\Evidence\CircularDependency\Edge\CycleEdgeFilter;
use Qualimetrix\Analysis\Evidence\CircularDependency\Edge\InternalSites;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphInterface;
use Qualimetrix\Core\Graph\ShortestCycle;
use Qualimetrix\Core\Graph\StronglyConnectedComponents;
use Qualimetrix\Core\Symbol\SymbolPath;

/**
 * Reports one cycle per multi-class component. Its sorted canonical keys
 * determine identity; the displayed path can visit a subset of the members.
 */
class CircularDependencyDetector
{
    private ?CycleEdgeFilter $edgeFilter = null;

    /**
     * A copy of this detector that counts only the records `$filter` admits.
     *
     * A copy rather than a `detect()` parameter: the shared detector keeps no
     * per-run filter, and `detect()` keeps the one-argument signature its
     * subclasses override.
     */
    public function admitting(CycleEdgeFilter $filter): static
    {
        $copy = clone $this;
        $copy->edgeFilter = $filter;

        return $copy;
    }

    /**
     * @return list<Cycle> Cycles in canonical representative order
     */
    public function detect(DependencyGraphInterface $graph): array
    {
        $classes = [];
        foreach ($graph->getOrdinaryClasses() as $classPath) {
            $classes[$classPath->toCanonical()] = $classPath;
        }

        $resolve = static fn(string $key): SymbolPath => $classes[$key];
        $filter = $this->edgeFilter ?? CycleEdgeFilter::none();
        $successors = static function (string $key) use ($graph, $resolve, $filter): iterable {
            foreach ($graph->getCycleDependencies($resolve($key)) as $dependency) {
                if ($filter->admits($dependency)) {
                    yield $dependency->targetLogical()->toCanonical();
                }
            }
        };

        $cycles = [];
        foreach (StronglyConnectedComponents::of(array_keys($classes), $successors) as $scc) {
            if (\count($scc) === 1) {
                continue;
            }

            $members = array_map($resolve, $scc);
            $cycles[] = new Cycle(
                $members,
                array_map($resolve, $this->findPath($scc, $successors)),
                InternalSites::collect($members, $graph, $filter),
            );
        }

        return $cycles;
    }

    /**
     * @param non-empty-list<string> $scc Canonical keys, representative first
     * @param callable(string): iterable<string> $successors
     *
     * @return list<string>
     */
    private function findPath(array $scc, callable $successors): array
    {
        $members = array_flip($scc);
        $path = ShortestCycle::through($scc[0], static function (string $key) use ($successors, $members): iterable {
            foreach ($successors($key) as $target) {
                if (isset($members[$target])) {
                    yield $target;
                }
            }
        });

        if ($path !== []) {
            return $path;
        }

        throw new LogicException(\sprintf(
            'CircularDependencyDetector invariant violated: no cycle path found within the SCC [%s]',
            implode(', ', $scc),
        ));
    }
}
