<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Reach;

use Closure;
use LogicException;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachTree;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachWork;

/** Mutable state for one search; neither the filter nor adjacency survives on the tree. */
final class BreadthFirst
{
    /** @var array<string, int> */
    private array $distance = [];

    /** @var array<string, Hop> */
    private array $links = [];

    /** @var list<string> */
    private array $queue = [];

    /** @var Closure(string): bool */
    private readonly Closure $admitNode;

    /**
     * @param 'forward'|'reverse' $direction
     * @param (callable(string): bool)|null $admitNode
     */
    public function __construct(
        private readonly ReachWork $budget,
        private readonly string $direction,
        ?callable $admitNode,
    ) {
        $this->admitNode = $admitNode === null ? static fn(): bool => true : $admitNode(...);
    }

    public function seed(string $name): void
    {
        if (!isset($this->distance[$name]) && ($this->admitNode)($name)) {
            $this->budget->charge();
            $this->distance[$name] = 0;
        }
    }

    public function walk(Adjacency $graph, ?int $depth): ReachTree
    {
        ksort($this->distance, \SORT_STRING);
        $this->queue = array_keys($this->distance);
        $adjacent = $this->direction === 'forward' ? $graph->outgoing : $graph->incoming;
        for ($i = 0; isset($this->queue[$i]); ++$i) {
            $name = $this->queue[$i];
            $distance = $this->distance[$name];
            if ($distance === $depth) {
                break;
            }
            foreach ($adjacent[$name] ?? [] as $hop) {
                $this->visit($hop, $distance + 1);
            }
        }
        if ($this->direction === 'reverse') {
            // The least reversed suffix need not lead to the least forward path.
            foreach ($this->distance as $name => $distance) {
                if ($distance > 0) {
                    $this->links[$name] = $this->successor($graph->outgoing[$name], $distance - 1);
                }
            }
        }

        return new ShortestPaths($this->distance, $this->links, $this->direction, $this->budget);
    }

    private function visit(Hop $hop, int $distance): void
    {
        $this->budget->charge();
        $forward = $this->direction === 'forward';
        $name = $forward ? $hop->to : $hop->from;
        if (isset($this->distance[$name]) || !($this->admitNode)($name)) {
            return;
        }
        $this->budget->charge();
        $this->distance[$name] = $distance;
        $this->queue[] = $name;
        if ($forward) {
            $this->links[$name] = $hop;
        }
    }

    /** @param list<Hop> $hops */
    private function successor(array $hops, int $distance): Hop
    {
        foreach ($hops as $hop) {
            $this->budget->charge();
            if (($this->distance[$hop->to] ?? null) === $distance) {
                return $hop;
            }
        }

        throw new LogicException('Missing reach successor.');
    }
}
