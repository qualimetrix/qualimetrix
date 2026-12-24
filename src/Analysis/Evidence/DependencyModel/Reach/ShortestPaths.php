<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Reach;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachOutput;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachTree;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachWork;

/** @phpstan-import-type Step from ReachTree */
final readonly class ShortestPaths implements ReachTree
{
    /** @var array<string, string> Names a forward search met first, or only, as a demanded type. */
    private array $demanded;

    /**
     * @param array<string, int> $distances
     * @param array<string, Hop> $links
     * @param 'forward'|'reverse' $direction
     */
    public function __construct(
        private array $distances,
        private array $links,
        private string $direction,
        private ReachWork $budget,
    ) {
        $demanded = $met = [];
        foreach ($distances as $vertex => $_) {
            $name = Hop::nameOf($vertex);
            // A demanded type alone names nothing, so a reverse search omits it.
            if ($name !== $vertex && $direction === 'forward' && !isset($met[$name])) {
                $demanded[$name] = $vertex;
            }
            $met[$name] = true;
        }
        $this->demanded = $demanded;
    }

    public function reaches(string $name): bool
    {
        return isset($this->distances[$this->vertex($name)]);
    }

    public function distance(string $name): ?int
    {
        return $this->distances[$this->vertex($name)] ?? null;
    }

    private function vertex(string $name): string
    {
        return $this->demanded[$name] ?? $name;
    }

    /** @return iterable<string> Includes roots and terminal targets. */
    public function names(): iterable
    {
        foreach ($this->distances as $vertex => $_) {
            $name = Hop::nameOf($vertex);
            if ($this->vertex($name) === $vertex) {
                yield $name;
            }
        }
    }

    /**
     * Reserve the enclosing result separately. Every hop here consumes work and output.
     *
     * @return list<Step>|null Forward steps, empty for a root, null if unreachable.
     */
    public function shortestPath(string $name, ReachOutput $output): ?array
    {
        if (!$this->reaches($name)) {
            return null;
        }
        $path = [];
        $vertex = $this->vertex($name);
        while (isset($this->links[$vertex])) {
            $this->budget->charge();
            $hop = $this->links[$vertex];
            $step = $hop->step();
            $output->reserveHop($hop->edge, $step['kind']);
            $path[] = $step;
            $vertex = $this->direction === 'forward' ? $hop->from : $hop->to;
        }

        return $this->direction === 'forward' ? array_reverse($path) : $path;
    }
}
