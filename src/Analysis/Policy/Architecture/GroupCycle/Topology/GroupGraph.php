<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\GroupCycle\Topology;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Core\Graph\StronglyConnectedComponents;

/** Feed one population of physical edges with their concrete group assignments. */
final class GroupGraph
{
    /** @var array<string, array<string, PairTally>> */
    private array $arcs = [];

    public function add(string $from, string $to, Dependency $dependency): void
    {
        if ($from !== $to) {
            ($this->arcs[$from][$to] ??= new PairTally())->record($dependency);
        }
    }

    public function components(): CycleIndex
    {
        $groups = StronglyConnectedComponents::of(
            array_map(strval(...), array_keys($this->arcs)),
            fn(string $id): array => array_map(strval(...), array_keys($this->arcs[$id] ?? [])),
        );
        $index = [];
        foreach ($groups as $members) {
            if (\count($members) < 2) {
                continue;
            }
            $component = new CycleComponent($members, $this->directions($members));
            foreach ($members as $id) {
                $index[$id] = $component;
            }
        }

        return new CycleIndex($index);
    }

    /**
     * @param list<string> $members
     *
     * @return array<string, array<string, Direction>>
     */
    private function directions(array $members): array
    {
        $inside = array_fill_keys($members, true);
        $directions = [];
        foreach ($members as $from) {
            $row = [];
            foreach ($this->arcs[$from] as $to => $tally) {
                if (isset($inside[$to])) {
                    $row[$to] = $tally->direction($from, (string) $to);
                }
            }
            ksort($row, \SORT_STRING);
            $directions[$from] = $row;
        }
        return $directions;
    }
}
