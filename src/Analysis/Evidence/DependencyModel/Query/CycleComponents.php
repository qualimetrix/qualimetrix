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

    /**
     * Group the internal links in one pass, leaving links between components out.
     *
     * @param array<string,array{string,string,int,int}> $links
     *
     * @return list<array{list<string>,non-empty-array<string,array{string,string,int,int}>}>
     */
    public static function internalLinks(array $links): array
    {
        $pairs = array_map(static fn(array $edge): array => [$edge[0], $edge[1]], $links);
        $components = iterator_to_array((new self($pairs))->components(), false);
        $owners = self::owners($components);
        $inside = [];
        foreach ($links as $key => [$from, $to]) {
            if (isset($owners[$from]) && $owners[$from] === ($owners[$to] ?? null)) {
                $inside[$owners[$from]][$key] = $links[$key];
            }
        }
        $parts = [];
        foreach ($inside as $index => $internal) {
            $parts[] = [$components[$index], $internal];
        }

        return $parts;
    }

    /**
     * @param list<list<string>> $components
     *
     * @return array<string, int>
     */
    public static function owners(array $components): array
    {
        $owners = [];
        foreach ($components as $index => $names) {
            foreach ($names as $name) {
                $owners[$name] = $index;
            }
        }

        return $owners;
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
