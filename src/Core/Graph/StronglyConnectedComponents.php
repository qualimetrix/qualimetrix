<?php

declare(strict_types=1);

namespace Qualimetrix\Core\Graph;

/** Iterative Tarjan traversal. Each search owns its stacks even if a callback starts another search. */
final class StronglyConnectedComponents
{
    /** @var array<string, int> */
    private array $indices = [];
    /** @var array<string, int> */
    private array $low = [];
    /** @var list<string> */
    private array $stack = [];
    /** @var array<string, true> */
    private array $active = [];
    /** @var list<array{string, list<string>, int}> Suspended visits, separate from the stack of unassigned vertices. */
    private array $frames = [];
    /** @var array<string, non-empty-list<string>> */
    private array $components = [];

    private function __construct() {}

    /**
     * Includes singleton components and all vertices reachable from the seeds.
     * Members and then components (by first member) are in bytewise order.
     *
     * @param iterable<string> $nodes
     * @param callable(string): iterable<string> $successors
     *
     * @return list<non-empty-list<string>>
     */
    public static function of(iterable $nodes, callable $successors): array
    {
        $search = new self();
        foreach ($nodes as $node) {
            if (!isset($search->indices[$node])) {
                $search->visit($node, $successors);
            }
        }

        ksort($search->components, \SORT_STRING);

        return array_values($search->components);
    }

    /** @param callable(string): iterable<string> $successors */
    private function visit(string $root, callable $successors): void
    {
        $this->discover($root, $successors);
        while ($this->frames !== []) {
            $top = \count($this->frames) - 1;
            [$node, $neighbours, $next] = $this->frames[$top];
            if (isset($neighbours[$next])) {
                ++$this->frames[$top][2];
                $this->follow($node, $neighbours[$next], $successors);
            } else {
                array_pop($this->frames);
                $this->finish($node);
            }
        }
    }

    /** @param callable(string): iterable<string> $successors */
    private function follow(string $node, string $target, callable $successors): void
    {
        if (!isset($this->indices[$target])) {
            $this->discover($target, $successors);
        } elseif (isset($this->active[$target])) {
            $this->low[$node] = min($this->low[$node], $this->indices[$target]);
        }
    }

    /** @param callable(string): iterable<string> $successors */
    private function discover(string $node, callable $successors): void
    {
        $index = \count($this->indices);
        $this->indices[$node] = $index;
        $this->low[$node] = $index;
        $this->stack[] = $node;
        $this->active[$node] = true;
        $targets = $successors($node);

        $this->frames[] = [$node, \is_array($targets) ? array_values($targets) : iterator_to_array($targets, false), 0];
    }

    private function finish(string $node): void
    {
        if ($this->frames !== []) {
            $parent = $this->frames[array_key_last($this->frames)][0];
            $this->low[$parent] = min($this->low[$parent], $this->low[$node]);
        }
        if ($this->low[$node] === $this->indices[$node]) {
            $this->collect($node);
        }
    }

    private function collect(string $node): void
    {
        $members = [];
        do {
            $member = array_pop($this->stack);
            \assert($member !== null);
            unset($this->active[$member]);
            $members[] = $member;
        } while ($member !== $node);

        if (\count($members) > 1) {
            sort($members, \SORT_STRING);
        }
        $this->components[$members[0]] = $members;
    }
}
