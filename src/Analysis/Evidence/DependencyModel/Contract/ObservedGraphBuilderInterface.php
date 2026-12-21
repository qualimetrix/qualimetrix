<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Contract;

/** Optional capability: return the input evidence of this exact build. */
interface ObservedGraphBuilderInterface extends DependencyGraphBuilderInterface
{
    /**
     * @param list<Dependency> $dependencies
     * @param iterable<ClassLikeDeclaration> $classLikeDeclarations
     */
    public function buildObserved(array $dependencies, iterable $classLikeDeclarations): DependencyGraphBuild;
}
