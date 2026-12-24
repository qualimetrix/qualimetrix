<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;

/**
 * Read a completed search without exposing its predecessor or successor tables.
 *
 * `from` and `to` follow the path. An implementation step runs against its
 * `edge`, which stays the subtype's `extends` or `implements` occurrence.
 *
 * @phpstan-type Step array{from: string, to: string, kind: string, edge: Dependency}
 */
interface ReachTree
{
    /** Step kind from a demanded type to a declared subtype; no dependency has it. */
    public const string IMPLEMENTATION = 'implementation';

    public function reaches(string $name): bool;

    public function distance(string $name): ?int;

    /** @return iterable<string> Includes roots and terminal targets. */
    public function names(): iterable;

    /** @return list<Step>|null Forward steps, empty for a root, null if unreachable. Charges each hop. */
    public function shortestPath(string $name, ReachOutput $output): ?array;
}
