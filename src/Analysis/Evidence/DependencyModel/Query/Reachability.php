<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Query;

/**
 * @phpstan-import-type Site from OccurrenceSite
 *
 * @phpstan-type Member array{class: string, depth: int, sites: list<Site>, omitted: int}
 * @phpstan-type Group array{name: ?string, members: list<Member>, omitted: int}
 */
final readonly class Reachability
{
    public function __construct(private Traversal $walk) {}

    /**
     * @param (callable(string): list<string>)|null $groups
     *
     * @return array{items: list<Group>, omitted: int}
     */
    public function preview(int $limit, ?callable $groups): array
    {
        $buckets = [];
        foreach (array_keys($this->walk->last) as $class) {
            $labels = $groups === null ? [$class] : $groups($class);
            if ($labels === []) {
                $buckets['U'][$class] = $class;
            }
            foreach ($labels as $name) {
                $buckets['G' . $name][$class] = $class;
            }
        }
        ksort($buckets, \SORT_STRING);
        $items = [];
        $members = [];
        foreach (\array_slice($buckets, 0, $limit, true) as $name => $classes) {
            sort($classes, \SORT_STRING);
            $rows = [];
            foreach (\array_slice($classes, 0, $limit) as $class) {
                $rows[] = $members[$class] ??= $this->member($class, $limit);
            }
            $items[] = ['name' => $name === 'U' ? null : substr($name, 1), 'members' => $rows, 'omitted' => \count($classes) - \count($rows)];
        }

        return ['items' => $items, 'omitted' => \count($buckets) - \count($items)];
    }

    /** @return Member */
    private function member(string $class, int $limit): array
    {
        $edges = $this->walk->last[$class];
        usort($edges, OccurrenceSite::compare(...));
        $sites = array_map(OccurrenceSite::project(...), \array_slice($edges, 0, $limit));

        return [
            'class' => $class,
            'depth' => $this->walk->distance[$class],
            'sites' => $sites,
            'omitted' => \count($edges) - \count($sites),
        ];
    }
}
