<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Query;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyRelationTokens;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Observation\GraphObservation;
use Qualimetrix\Analysis\Evidence\DependencyModel\GraphGrowth;

/** Minimum distances in discovery order and every occurrence crossing the final level. */
final readonly class Traversal
{
    /**
     * @param array<string, int> $distance
     * @param array<string, list<Dependency>> $last
     */
    private function __construct(public array $distance, public array $last) {}

    /** @param array<Dependency> $ordinary Canonical outgoing edges after ordinary projection. */
    public static function direct(array $ordinary, GraphGrowth $growth): self
    {
        $distance = $last = [];
        foreach ($ordinary as $edge) {
            $name = self::neighbor($edge, 'deps');
            if (!isset($distance[$name])) {
                $growth->index(\count($distance));
                $distance[$name] = 1;
                $growth->index(\count($last));
            }
            $growth->append(\count($last[$name] ?? []));
            $last[$name][] = $edge;
        }

        return new self($distance, $last);
    }

    /** @param 'deps'|'dependents' $direction */
    public static function from(
        GraphObservation $observation,
        string $root,
        string $direction,
        int $depth,
        ?string $kind,
        ?string $stop = null,
    ): self {
        $distance = [$root => 0];
        $last = [];
        $index = self::index($observation, $direction, $kind);
        $queue = [$root];
        for ($i = 0; isset($queue[$i]); ++$i) {
            $name = $queue[$i];
            $hop = $distance[$name] + 1;
            // Finish the level that first reached the requested endpoint, including ties.
            $bound = $stop === null ? $depth : ($distance[$stop] ?? $depth);
            if ($hop > $bound) {
                break;
            }
            foreach ($index[$name] ?? [] as $edge) {
                $other = self::neighbor($edge, $direction);
                if (!isset($distance[$other])) {
                    $distance[$other] = $hop;
                    $queue[] = $other;
                }
                if ($distance[$other] === $hop) {
                    $last[$other][] = $edge;
                }
            }
        }

        return new self($distance, $last);
    }

    private static function neighbor(Dependency $edge, string $direction): string
    {
        return ($direction === 'deps' ? $edge->targetLogical() : $edge->sourceLogical())->toString();
    }

    /** @return array<string, list<Dependency>> */
    private static function index(GraphObservation $observation, string $direction, ?string $kind): array
    {
        $index = [];
        $types = $kind === null ? null : DependencyRelationTokens::expand($kind) ?? [];
        foreach ($observation->facts()->getAllDependencies() as $edge) {
            if ($types === null || \in_array($edge->type, $types, true)) {
                $key = $direction === 'deps' ? $edge->sourceLogical() : $edge->targetLogical();
                $index[$key->toString()][] = $edge;
            }
        }

        return $index;
    }
}
