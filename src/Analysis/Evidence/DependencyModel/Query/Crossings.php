<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Query;

use Closure;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;

/**
 * Directed links between established groups. A class without one owner contributes to no direction.
 *
 * @phpstan-import-type Site from OccurrenceSite
 *
 * @phpstan-type Crossing array{from: string, to: string, classPairs: int, references: int, example: Site}
 * @phpstan-type Preview array{items: list<Crossing>, omitted: int}
 * @phpstan-type Row array{from: string, to: string, pairs: array<string, true>, references: int, first: Dependency}
 */
final class Crossings
{
    /** @var array<string, Row> */
    private array $rows = [];

    /** @var array<string, array<string, true>> */
    private array $kinds = [];

    /** @param array<Dependency> $ordinary */
    public function __construct(Membership $membership, array $ordinary)
    {
        $this->countLinks($membership, $ordinary);
    }

    /**
     * @param array<Dependency> $ordinary
     * @param (callable(string,string,string):?self)|null $partition
     */
    private function countLinks(Membership $membership, array $ordinary, ?callable $partition = null): void
    {
        foreach ($ordinary as $edge) {
            $source = $edge->sourceLogical()->toString();
            $target = $edge->targetLogical()->toString();
            $from = $membership->owner($source);
            $to = $membership->owner($target);
            if ($from === null || $to === null || $from === $to) {
                continue;
            }
            $part = $this;
            $key = $from . "\0" . $to;
            if ($partition !== null) {
                $kind = $edge->type->value;
                $part = $partition($from, $to, $kind);
                if ($part === null) {
                    continue;
                }
                $part->kinds[$key][$kind] = true;
            }
            $part->rows[$key] ??= ['from' => $from, 'to' => $to, 'pairs' => [], 'references' => 0, 'first' => $edge];
            $part->rows[$key]['pairs'][$source . "\0" . $target] = true;
            ++$part->rows[$key]['references'];
            if (OccurrenceSite::compare($edge, $part->rows[$key]['first']) < 0) {
                $part->rows[$key]['first'] = $edge;
            }
        }
    }

    /**
     * Partition before counting: the same class pair can have both marked and unmarked sites.
     *
     * @param array<Dependency> $ordinary
     * @param list<string> $members
     * @param callable(string,string,string):bool $marked
     *
     * @return array{self,self}
     */
    public static function partition(Membership $membership, array $ordinary, array $members, callable $marked): array
    {
        $inside = array_fill_keys($members, true);
        $remaining = new self($membership, []);
        $excluded = new self($membership, []);
        $remaining->countLinks($membership, $ordinary, static function (string $from, string $to, string $kind) use ($inside, $marked, $excluded, $remaining): ?self {
            if (!isset($inside[$from], $inside[$to])) {
                return null;
            }

            return $marked($from, $to, $kind) ? $excluded : $remaining;
        });

        return [$remaining, $excluded];
    }

    /** @return array<string,array{string,string,int,int}> */
    public function weights(): array
    {
        return array_map(static fn(array $row): array => [$row['from'], $row['to'], \count($row['pairs']), $row['references']], $this->rows);
    }

    /**
     * @param array<string,true>|null $selected
     *
     * @return array<string,mixed>
     */
    public function evidence(int $limit, ?array $selected = null): array
    {
        $rows = $selected === null ? $this->rows : array_intersect_key($this->rows, $selected);
        $preview = self::preview($rows, $limit, self::compareRarity(...));
        $items = [];
        foreach ($preview['items'] as $item) {
            $kinds = array_keys($this->kinds[$item['from'] . "\0" . $item['to']]);
            sort($kinds, \SORT_STRING);
            $items[] = $item + ['kinds' => \array_slice($kinds, 0, $limit), 'kindsOmitted' => max(0, \count($kinds) - $limit)];
        }

        return ['items' => $items, 'omitted' => $preview['omitted']];
    }

    /** @return iterable<array{string, string}> */
    public function directions(): iterable
    {
        foreach ($this->rows as $row) {
            yield [$row['from'], $row['to']];
        }
    }

    /** @return Preview */
    public function byEndpoints(int $limit): array
    {
        return self::preview($this->rows, $limit, self::compareEndpoints(...));
    }

    /**
     * The rarest direction comes first: in a cycle it is the likely exception.
     *
     * @param list<list<string>> $components Full membership of the displayed components, before truncation.
     *
     * @return list<Preview>
     */
    public function rarestByComponent(array $components, int $limit): array
    {
        if ($components === []) {
            return [];
        }
        $owners = CycleComponents::owners($components);
        $inside = array_fill(0, \count($components), []);
        foreach ($this->rows as $row) {
            $index = $owners[$row['from']] ?? null;
            if ($index !== null && $index === ($owners[$row['to']] ?? null)) {
                $inside[$index][] = $row;
            }
        }

        return array_map(static fn(array $rows): array => self::preview($rows, $limit, self::compareRarity(...)), $inside);
    }

    /**
     * @param Row $a
     * @param Row $b
     */
    private static function compareRarity(array $a, array $b): int
    {
        $order = [\count($a['pairs']), $a['references']] <=> [\count($b['pairs']), $b['references']];

        return $order !== 0 ? $order : self::compareEndpoints($a, $b);
    }

    /**
     * @param Row $a
     * @param Row $b
     */
    private static function compareEndpoints(array $a, array $b): int
    {
        $order = strcmp($a['from'], $b['from']);

        return $order !== 0 ? $order : strcmp($a['to'], $b['to']);
    }

    /**
     * @param array<Row> $rows
     * @param Closure(Row, Row): int $order
     *
     * @return Preview
     */
    private static function preview(array $rows, int $limit, Closure $order): array
    {
        usort($rows, $order);
        $items = array_map(static fn(array $row): array => [
            'from' => $row['from'],
            'to' => $row['to'],
            'classPairs' => \count($row['pairs']),
            'references' => $row['references'],
            'example' => OccurrenceSite::project($row['first']),
        ], \array_slice($rows, 0, $limit));

        return ['items' => $items, 'omitted' => \count($rows) - \count($items)];
    }
}
