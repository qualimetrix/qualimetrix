<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Contract;

/** Optional capability: return the input evidence of this exact build. */
interface ObservedGraphBuilderInterface extends DependencyGraphBuilderInterface
{
    /**
     * Exhausting the spelling journal drops the input evidence only.
     *
     * @param list<Dependency> $dependencies
     * @param iterable<ClassLikeDeclaration> $classLikeDeclarations
     */
    public function buildObserved(
        array $dependencies,
        iterable $classLikeDeclarations,
        int $maxEntries = \PHP_INT_MAX,
        int $maxBytes = \PHP_INT_MAX,
    ): DependencyGraphBuild;
}
