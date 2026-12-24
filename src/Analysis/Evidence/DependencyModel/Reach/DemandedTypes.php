<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Reach;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachWork;

/**
 * Gives every type with declared subtypes a second, demanded vertex that also
 * leads to those subtypes. Without the split, a class would lead through its
 * own parent to every sibling.
 *
 * A vertex has at most one vertex per neighbouring name: a demanded neighbour
 * replaces the plain one because it leads everywhere the plain one does. The
 * shared search relies on that to choose the least class sequence.
 */
final readonly class DemandedTypes
{
    /** @param array<string, list<Hop>> $subtypes Implementation hops by declared supertype. */
    private function __construct(private array $subtypes, private ReachWork $budget) {}

    public static function expand(Adjacency $dependencies, ReachWork $budget): Adjacency
    {
        $subtypes = [];
        foreach ($dependencies->outgoing as $name => $hops) {
            foreach ($hops as $hop) {
                if (isset($dependencies->outgoing[$hop->to]) && $hop->inherits()) {
                    $subtypes[$hop->to][] = new Hop($hop->to, $name, $hop->edge);
                }
            }
        }

        return $subtypes === [] ? $dependencies : (new self($subtypes, $budget))->split($dependencies->outgoing);
    }

    /** @param array<string, list<Hop>> $outgoing */
    private function split(array $outgoing): Adjacency
    {
        $vertices = [];
        foreach ($outgoing as $name => $hops) {
            $neighbours = self::byTarget($hops);
            $vertices[$name] = $this->connect($name, $neighbours, []);
            if (isset($this->subtypes[$name])) {
                $implementations = self::byTarget($this->subtypes[$name]);
                $neighbours += array_fill_keys(array_keys($implementations), []);
                ksort($neighbours, \SORT_STRING);
                $demanded = Hop::demanded($name);
                $vertices[$demanded] = $this->connect($demanded, $neighbours, $implementations);
            }
        }

        return new Adjacency($vertices);
    }

    /**
     * @param list<Hop> $hops
     *
     * @return array<string, list<Hop>>
     */
    private static function byTarget(array $hops): array
    {
        $groups = [];
        foreach ($hops as $hop) {
            $groups[$hop->to][] = $hop;
        }

        return $groups;
    }

    /**
     * @param array<string, list<Hop>> $neighbours
     * @param array<string, list<Hop>> $implementations
     *
     * @return list<Hop>
     */
    private function connect(string $from, array $neighbours, array $implementations): array
    {
        $connected = [];
        foreach ($neighbours as $name => $occurrences) {
            $down = $implementations[$name] ?? [];
            [$to, $hops] = isset($this->subtypes[$name])
                ? self::resolve($name, $occurrences, $down)
                : [$name, [...$occurrences, ...$down]];
            $this->budget->charge(\count($hops));
            foreach ($hops as $hop) {
                $connected[] = new Hop($from, $to, $hop->edge);
            }
        }

        return $connected;
    }

    /**
     * The first hop must justify whatever follows it, including a further descent.
     *
     * @param list<Hop> $occurrences
     * @param list<Hop> $down
     *
     * @return array{string, list<Hop>}
     */
    private static function resolve(string $name, array $occurrences, array $down): array
    {
        $parent = array_any($occurrences, static fn(Hop $hop): bool => $hop->inherits());
        $demanding = $named = [];
        foreach ($occurrences as $hop) {
            // PHPDoc of a subtype usually parameterises its parent: `@extends Base<Item>`.
            if ($hop->namesOneClass() || ($parent && $hop->documents())) {
                $named[] = $hop;
            } else {
                $demanding[] = $hop;
            }
        }

        return $demanding === [] && $down === []
            ? [$name, $named]
            : [Hop::demanded($name), [...$demanding, ...$down, ...$named]];
    }
}
