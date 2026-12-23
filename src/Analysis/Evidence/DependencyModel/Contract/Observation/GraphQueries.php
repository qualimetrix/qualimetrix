<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Observation;

use Qualimetrix\Analysis\Evidence\DependencyModel\Query\CycleComponents;
use Qualimetrix\Analysis\Evidence\DependencyModel\Query\EdgeSelection;
use Qualimetrix\Analysis\Evidence\DependencyModel\Query\Membership;
use Qualimetrix\Analysis\Evidence\DependencyModel\Query\Reachability;
use Qualimetrix\Analysis\Evidence\DependencyModel\Query\ShortestPaths;
use Qualimetrix\Analysis\Evidence\DependencyModel\Query\Traversal;

/**
 * Inputs are validated canonical class names and positive preview bounds.
 *
 * @phpstan-import-type Group from Reachability
 * @phpstan-import-type Path from ShortestPaths
 * @phpstan-import-type Assignment from Membership
 * @phpstan-import-type Edge from EdgeSelection
 * @phpstan-import-type Component from CycleComponents
 */
final readonly class GraphQueries
{
    public function __construct(private GraphObservation $observation) {}

    /**
     * @param 'deps'|'dependents' $direction
     * @param (callable(string): list<string>)|null $groups
     *
     * @return array{items: list<Group>, omitted: int}
     */
    public function neighbors(
        string $class,
        string $direction,
        int $depth,
        ?string $kind,
        int $limit,
        ?callable $groups = null,
    ): array {
        $walk = Traversal::from($this->observation, $class, $direction, $depth, $kind);

        return (new Reachability($walk))->preview($limit, $groups);
    }

    /** @return array{items: list<Path>, omitted: int, lowerBound: bool} */
    public function paths(string $from, string $to, int $maxPaths, int $limit): array
    {
        $walk = Traversal::from($this->observation, $to, 'dependents', \PHP_INT_MAX, null, $from);

        return (new ShortestPaths($walk, $to))->preview($from, $maxPaths, $limit);
    }

    /**
     * @param (callable(string): Assignment)|null $groups
     *
     * @return array{items: list<Edge>, omitted: int, uncertain: bool, provisional: bool}
     */
    public function edges(string $from, string $to, int $limit, ?callable $groups = null): array
    {
        $selection = new EdgeSelection(new Membership($groups));

        return $selection->preview($this->observation->facts()->getAllDependencies(), $from, $to, $limit);
    }

    /**
     * @param (callable(string): Assignment)|null $groups
     *
     * @return array{items: list<Component>, omitted: int, uncertain: bool, provisional: bool}
     */
    public function cycles(int $limit, ?callable $groups = null): array
    {
        $cycles = new CycleComponents(new Membership($groups));
        if ($groups === null) {
            $graph = $this->observation->graph();
            foreach ($graph->getOrdinaryClasses() as $class) {
                $cycles->classes($graph->getCycleDependencies($class));
            }
        } else {
            $cycles->crossings($this->observation->facts()->getAllDependencies());
        }

        return $cycles->preview($limit);
    }
}
