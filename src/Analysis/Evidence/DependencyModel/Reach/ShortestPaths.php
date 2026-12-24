<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Reach;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachOutput;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachTree;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachWork;

final readonly class ShortestPaths implements ReachTree
{
    /**
     * @param array<string, int> $distances
     * @param array<string, Dependency> $links
     * @param 'forward'|'reverse' $direction
     */
    public function __construct(
        private array $distances,
        private array $links,
        private string $direction,
        private ReachWork $budget,
    ) {}

    public function reaches(string $name): bool
    {
        return isset($this->distances[$name]);
    }

    public function distance(string $name): ?int
    {
        return $this->distances[$name] ?? null;
    }

    /** @return iterable<string> Includes roots and terminal targets. */
    public function names(): iterable
    {
        foreach ($this->distances as $name => $_) {
            yield $name;
        }
    }

    /**
     * Reserve the enclosing result separately. Every hop here consumes work and output.
     *
     * @return list<Dependency>|null Forward sites, empty for a root, null if unreachable.
     */
    public function shortestPath(string $name, ReachOutput $output): ?array
    {
        if (!$this->reaches($name)) {
            return null;
        }
        $path = [];
        while (isset($this->links[$name])) {
            $this->budget->charge();
            $edge = $this->links[$name];
            $output->reserveHop($edge);
            $path[] = $edge;
            $name = ($this->direction === 'forward' ? $edge->sourceLogical() : $edge->targetLogical())->toString();
        }

        return $this->direction === 'forward' ? array_reverse($path) : $path;
    }
}
