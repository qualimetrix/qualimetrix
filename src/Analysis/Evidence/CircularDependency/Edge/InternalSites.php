<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\CircularDependency\Edge;

use Qualimetrix\Analysis\Evidence\CircularDependency\CycleEdgeFilter;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphInterface;
use Qualimetrix\Core\Symbol\SymbolPath;

final class InternalSites
{
    /**
     * @param list<SymbolPath> $classes
     *
     * @return list<Dependency>
     */
    public static function collect(array $classes, DependencyGraphInterface $graph, CycleEdgeFilter $filter): array
    {
        $members = [];
        foreach ($classes as $class) {
            $members[$class->toCanonical()] = $class;
        }
        $sites = [];
        foreach ($members as $source => $class) {
            foreach ($graph->getClassDependencies($class) as $edge) {
                $target = $edge->targetLogical()->toCanonical();
                if ($source !== $target && isset($members[$target]) && $filter->admits($edge)) {
                    $sites[] = $edge;
                }
            }
        }

        return $sites;
    }
}
