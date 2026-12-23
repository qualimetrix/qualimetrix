<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;

/** Read a completed search without exposing its predecessor or successor tables. */
interface ReachTree
{
    public function reaches(string $name): bool;

    public function distance(string $name): ?int;

    /** @return iterable<string> Includes roots and terminal targets. */
    public function names(): iterable;

    /** @return list<Dependency>|null Forward sites, empty for a root, null if unreachable. Charges each hop. */
    public function shortestPath(string $name, ReachOutput $output): ?array;
}
