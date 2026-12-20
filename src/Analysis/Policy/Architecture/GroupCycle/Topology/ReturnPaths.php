<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\GroupCycle\Topology;

/** Two spanning trees answer a return query in time proportional to its displayed hops. */
final readonly class ReturnPaths
{
    /** @var array<string, string> */
    private array $towardRoot;
    /** @var array<string, string> */
    private array $parent;
    /** @var array<string, int> */
    private array $enter;
    /** @var array<string, int> */
    private array $leave;

    /** @param array<string, array<string, Direction>> $directions */
    public function __construct(string $root, array $directions)
    {
        $out = $in = [];
        foreach ($directions as $row) {
            foreach ($row as $arc) {
                $out[$arc->from][] = $arc->to;
                $in[$arc->to][] = $arc->from;
            }
        }
        $this->towardRoot = self::tree($root, $in);
        $this->parent = self::tree($root, $out);
        [$this->enter, $this->leave] = self::intervals($root, $this->parent);
    }

    /**
     * @param array<string, list<string>> $neighbors
     *
     * @return array<string, string>
     */
    private static function tree(string $root, array $neighbors): array
    {
        $parent = [$root => $root];
        $queue = [$root];
        for ($i = 0; isset($queue[$i]); ++$i) {
            $node = $queue[$i];
            foreach ($neighbors[$node] as $other) {
                if (!isset($parent[$other])) {
                    $parent[$other] = $node;
                    $queue[] = $other;
                }
            }
        }
        return $parent;
    }

    /**
     * @param array<string, string> $parent
     *
     * @return array{array<string, int>, array<string, int>}
     */
    private static function intervals(string $root, array $parent): array
    {
        $children = $enter = $leave = [];
        foreach ($parent as $id => $ancestor) {
            if ((string) $id !== $root) {
                $children[$ancestor][] = (string) $id;
            }
        }
        $stack = [$root];
        while ($stack !== []) {
            $id = array_pop($stack);
            if (isset($enter[$id])) {
                $leave[$id] = \count($enter);
                continue;
            }
            $enter[$id] = \count($enter);
            $stack[] = $id;
            foreach ($children[$id] ?? [] as $child) {
                $stack[] = $child;
            }
        }
        return [$enter, $leave];
    }

    /** @return iterable<array{string, string}> */
    public function route(string $start, string $end): iterable
    {
        // The first ancestor of the destination is the only intersection of prefix and suffix.
        while ($this->enter[$start] > $this->enter[$end] || $this->leave[$start] <= $this->enter[$end]) {
            yield [$start, $this->towardRoot[$start]];
            $start = $this->towardRoot[$start];
        }
        $suffix = [];
        while ($end !== $start) {
            $suffix[] = [$this->parent[$end], $end];
            $end = $this->parent[$end];
        }
        while ($suffix !== []) {
            yield array_pop($suffix);
        }
    }
}
