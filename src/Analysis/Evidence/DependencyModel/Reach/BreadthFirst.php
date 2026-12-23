<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Reach;

use Closure;
use LogicException;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachTree;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachWork;

/** Mutable state for one search; no filters or adjacency survive on the tree. */
final class BreadthFirst
{
    /** @var array<string, int> */
    private array $distance = [];

    /** @var array<string, Dependency> */
    private array $links = [];

    /** @var list<string> */
    private array $queue = [];

    /** @var Closure(string): bool */
    private readonly Closure $admitNode;

    /** @var Closure(Dependency): bool */
    private readonly Closure $admitEdge;

    /**
     * @param 'forward'|'reverse' $direction
     * @param (callable(string): bool)|null $admitNode
     * @param (callable(Dependency): bool)|null $admitEdge
     */
    public function __construct(
        private readonly ReachWork $budget,
        private readonly string $direction,
        ?callable $admitNode,
        ?callable $admitEdge,
    ) {
        $this->admitNode = $admitNode === null ? static fn(): bool => true : $admitNode(...);
        $this->admitEdge = $admitEdge === null ? static fn(): bool => true : $admitEdge(...);
    }

    public function seed(string $name): void
    {
        if (!isset($this->distance[$name]) && ($this->admitNode)($name)) {
            $this->budget->charge();
            $this->distance[$name] = 0;
        }
    }

    /**
     * @param array<string, list<Dependency>> $outgoing
     * @param array<string, list<Dependency>> $incoming
     */
    public function walk(array $outgoing, array $incoming, ?int $depth): ReachTree
    {
        ksort($this->distance, \SORT_STRING);
        $this->queue = array_keys($this->distance);
        $adjacent = $this->direction === 'forward' ? $outgoing : $incoming;
        for ($i = 0; isset($this->queue[$i]); ++$i) {
            $name = $this->queue[$i];
            $distance = $this->distance[$name];
            if ($distance === $depth) {
                break;
            }
            foreach ($adjacent[$name] ?? [] as $edge) {
                $this->visit($edge, $distance + 1);
            }
        }
        if ($this->direction === 'reverse') {
            // The least reversed suffix need not lead to the least forward path.
            foreach ($this->distance as $name => $distance) {
                if ($distance > 0) {
                    $this->links[$name] = $this->successor($outgoing[$name], $distance - 1);
                }
            }
        }

        return new ShortestPaths($this->distance, $this->links, $this->direction, $this->budget);
    }

    private function visit(Dependency $edge, int $distance): void
    {
        $this->budget->charge();
        $forward = $this->direction === 'forward';
        $name = ($forward ? $edge->targetLogical() : $edge->sourceLogical())->toString();
        if (isset($this->distance[$name]) || !($this->admitNode)($name) || !($this->admitEdge)($edge)) {
            return;
        }
        $this->budget->charge();
        $this->distance[$name] = $distance;
        $this->queue[] = $name;
        if ($forward) {
            $this->links[$name] = $edge;
        }
    }

    /** @param list<Dependency> $edges */
    private function successor(array $edges, int $distance): Dependency
    {
        foreach ($edges as $edge) {
            $this->budget->charge();
            if (($this->distance[$edge->targetLogical()->toString()] ?? null) === $distance && ($this->admitEdge)($edge)) {
                return $edge;
            }
        }

        throw new LogicException('Reach edge admission changed during traversal.');
    }
}
