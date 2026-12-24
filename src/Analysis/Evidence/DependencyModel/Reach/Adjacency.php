<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Reach;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;

/** Hops leaving and entering each vertex, ordered by the class name at the other end. */
final readonly class Adjacency
{
    /** @var array<string, list<Hop>> */
    public array $incoming;

    /** @param array<string, list<Hop>> $outgoing Sources and their hops in name order. */
    public function __construct(public array $outgoing)
    {
        $incoming = [];
        foreach ($outgoing as $hops) {
            foreach ($hops as $hop) {
                $incoming[$hop->to][] = $hop;
            }
        }
        $this->incoming = $incoming;
    }

    /** @param array<string, list<Dependency>> $edges Declared sources and their occurrences in name and site order. */
    public static function ofDependencies(array $edges): self
    {
        $outgoing = [];
        foreach ($edges as $from => $occurrences) {
            $outgoing[$from] = [];
            foreach ($occurrences as $edge) {
                $outgoing[$from][] = new Hop($from, $edge->targetLogical()->toString(), $edge);
            }
        }

        return new self($outgoing);
    }
}
