<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Projection;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Core\Symbol\SymbolPath;

/** Ordered policy and export evidence, with a separate non-builtin adjacency for cycles. */
final readonly class OrdinaryGraph
{
    /**
     * @param array<Dependency> $dependencies
     * @param array<SymbolPath> $classes
     * @param array<SymbolPath> $namespaces
     * @param array<string, array<Dependency>> $cycleEdges
     */
    public function __construct(
        public array $dependencies,
        public array $classes,
        public array $namespaces,
        private array $cycleEdges,
    ) {}

    /**
     * Reuse native rows unless documented sites must be interleaved.
     *
     * @param list<Dependency> $eligible
     * @param array<string, list<Dependency>> $native
     *
     * @return array<string, list<Dependency>>
     */
    public static function cycleIndex(array $eligible, array $native): array
    {
        $changed = [];
        foreach ($eligible as $edge) {
            if ($edge->type === DependencyType::Docblock) {
                $changed[$edge->sourceLogical()->toCanonical()] = [];
            }
        }
        if ($changed === []) {
            return $native;
        }

        foreach ($eligible as $edge) {
            $key = $edge->sourceLogical()->toCanonical();
            if (isset($changed[$key])) {
                $changed[$key][] = $edge;
            }
        }

        return $changed + $native;
    }

    /** @return array<Dependency> */
    public function cycleDependencies(SymbolPath $class): array
    {
        return $this->cycleEdges[$class->toCanonical()] ?? [];
    }
}
