<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Observation;

use Qualimetrix\Analysis\Evidence\DependencyModel\DependencyGraphBuilder;
use Qualimetrix\Analysis\Evidence\DependencyModel\Query\Crossings;
use Qualimetrix\Analysis\Evidence\DependencyModel\Query\CycleComponents;
use Qualimetrix\Analysis\Evidence\DependencyModel\Query\CycleCut;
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
 * @phpstan-import-type Preview from Crossings as Directions
 *
 * @phpstan-type Component array{members: list<string>, omitted: int, crossings?: Directions}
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
     * Class cycles use eligible class edges. Group cycles also describe the links that hold them together.
     *
     * @param (callable(string): Assignment)|null $groups
     *
     * @return array{items: list<Component>, omitted: int, uncertain: bool, provisional: bool}
     */
    public function cycles(int $limit, ?callable $groups = null): array
    {
        $membership = new Membership($groups);
        $ordinary = $this->observation->facts()->getAllDependencies();
        // Without groups every class is its own.
        $crossings = new Crossings($membership, $groups === null ? DependencyGraphBuilder::cycleEdges($ordinary) : $ordinary);
        $components = [];
        $total = 0;
        foreach ((new CycleComponents($crossings->directions()))->components() as $members) {
            if (++$total <= $limit) {
                $components[] = $members;
            }
        }

        $previews = $groups === null ? [] : $crossings->rarestByComponent($components, $limit);
        $items = [];
        foreach ($components as $index => $members) {
            $shown = \array_slice($members, 0, $limit);
            $items[] = ['members' => $shown, 'omitted' => \count($members) - \count($shown)]
                + ($groups === null ? [] : ['crossings' => $previews[$index]]);
        }

        return ['items' => $items, 'omitted' => $total - \count($items)] + $membership->coverage();
    }

    /**
     * @param callable(string): Assignment $groups
     * @param callable(string,string,string):bool $markedOccurrence
     *
     * @return array<string,mixed>
     */
    public function proposeCut(string $member, callable $groups, callable $markedOccurrence, int $limit): array
    {
        $membership = new Membership($groups);
        $ordinary = $this->observation->facts()->getAllDependencies();
        $components = new CycleComponents((new Crossings($membership, $ordinary))->directions());
        $answer = ['cutScope' => 'unmarked_observed', 'member' => $member] + $membership->coverage();
        foreach ($components->components() as $members) {
            if (!\in_array($member, $members, true)) {
                continue;
            }
            [$remaining, $excluded] = Crossings::partition($membership, $ordinary, $members, $markedOccurrence);
            $answer['component'] = ['members' => \array_slice($members, 0, $limit), 'omitted' => max(0, \count($members) - $limit)];
            $answer['excluded'] = $excluded->evidence($limit);
            $answer['excludedReferences'] = array_sum(array_column($excluded->weights(), 3));
            $proposal = (new CycleCut())->solve($remaining->weights(), \count($members));
            if ($proposal === null) {
                return $answer + ['outcome' => 'nothing_to_propose'];
            }
            $proposal['cut'] = $remaining->evidence($limit, $proposal['cut']);

            return $answer + ['outcome' => 'proposed'] + $proposal;
        }

        return $answer + ['component' => null, 'outcome' => 'no_cycle', 'excluded' => ['items' => [], 'omitted' => 0], 'excludedReferences' => 0];
    }

    /**
     * Every direction between two established groups. An external reference points at a class that is
     * neither declared nor in a group; an undeclared class with a group takes part as usual.
     *
     * @param callable(string): Assignment $groups
     *
     * @return array{crossings: Directions, externalReferences: int, uncertain: bool, provisional: bool}
     */
    public function matrix(int $limit, callable $groups): array
    {
        $membership = new Membership($groups);
        $facts = $this->observation->facts();
        $ordinary = $facts->getAllDependencies();
        $crossings = new Crossings($membership, $ordinary);
        $declared = [];
        foreach ($facts->getClassLikeDeclarations() as $class) {
            $declared[$class->logical->symbolPath->toString()] = true;
        }
        $external = 0;
        foreach ($ordinary as $edge) {
            $target = $edge->targetLogical()->toString();
            if ($membership->forClass($target)['groups'] === [] && !isset($declared[$target])) {
                ++$external;
            }
        }

        return ['crossings' => $crossings->byEndpoints($limit), 'externalReferences' => $external] + $membership->coverage();
    }
}
