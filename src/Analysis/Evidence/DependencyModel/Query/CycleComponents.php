<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Query;

use Qualimetrix\Core\Graph\StronglyConnectedComponents;

/** Sets of names that can all reach one another. */
final class CycleComponents
{
    /** @var array<string, array<string, string>> */
    private array $successors = [];

    /** @param iterable<array{string, string}> $links */
    public function __construct(iterable $links)
    {
        foreach ($links as [$from, $to]) {
            // The prefix keeps numeric names as string keys.
            $this->successors['G' . $from]['G' . $to] = 'G' . $to;
        }
    }

    /** @return iterable<list<string>> */
    public function components(): iterable
    {
        $components = StronglyConnectedComponents::of(
            array_keys($this->successors),
            fn(string $node): array => $this->successors[$node] ?? [],
        );
        foreach ($components as $component) {
            if (\count($component) > 1) {
                yield array_map(static fn(string $node): string => substr($node, 1), $component);
            }
        }
    }
}
