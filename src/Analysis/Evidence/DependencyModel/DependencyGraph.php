<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Projection\NativeGraph;
use Qualimetrix\Analysis\Evidence\DependencyModel\Projection\OrdinaryGraph;
use Qualimetrix\Core\Symbol\SymbolPath;

/**
 * In-memory implementation of DependencyGraphInterface.
 *
 * Provides efficient lookups via pre-built indexes using canonical string keys.
 * The public API accepts/returns SymbolPath, but internally uses toCanonical()
 * as hash map keys for performance.
 */
final class DependencyGraph implements DependencyGraphInterface
{
    private readonly NativeGraph $native;

    private readonly DeclarationEvidence $declarations;

    /**
     * @param array<string, array<Dependency>> $bySource Dependencies indexed by source canonical key
     * @param array<string, array<Dependency>> $byTarget Dependencies indexed by target canonical key
     * @param array<SymbolPath> $classes All unique class SymbolPaths
     * @param array<SymbolPath> $namespaces All unique namespace SymbolPaths
     * @param array<string, int> $classCe Precomputed efferent coupling per class (canonical key -> count)
     * @param array<string, int> $classCa Precomputed afferent coupling per class (canonical key -> count)
     * @param list<Dependency> $declarationDependencies The declaration edges, including those to PHP's own
     *                                                  classes. Not derived from ordinary occurrences: those have
     *                                                  already lost every such edge but `extends`
     * @param list<ClassLikeDeclaration> $classLikeDeclarations Named declaration facts in encounter order
     *
      * @qmx-threshold code-smell.constructor-overinjection 11 -- The complete immutable graph facts travel together through one graph lifecycle; the finite boundary keeps further growth visible.
     */
    public function __construct(
        private readonly OrdinaryGraph $ordinary,
        array $bySource,
        array $byTarget,
        array $classes,
        array $namespaces,
        NamespaceCouplings $namespaceCouplings,
        array $classCe,
        array $classCa,
        array $declarationDependencies,
        array $classLikeDeclarations,
    ) {
        $this->native = new NativeGraph(
            ClassCouplings::fromClassViews($bySource, $byTarget, $classCe, $classCa),
            $namespaceCouplings,
            new LogicalGraphInventory($classes, $namespaces),
        );
        $this->declarations = new DeclarationEvidence($declarationDependencies, $classLikeDeclarations);
    }

    /**
     * @param array<Dependency> $dependencies
     *
     * @return list<Dependency>
     */
    public static function declarationsAmong(array $dependencies): array
    {
        return DeclarationEvidence::declarationsAmong($dependencies);
    }

    public function getClassDependencies(SymbolPath $class): array
    {
        return $this->native->classCouplings->dependencies($class);
    }

    public function getClassDependents(SymbolPath $class): array
    {
        return $this->native->classCouplings->dependents($class);
    }

    public function getClassCe(SymbolPath $class): int
    {
        return $this->native->classCouplings->ce($class);
    }

    public function getClassCa(SymbolPath $class): int
    {
        return $this->native->classCouplings->ca($class);
    }

    public function getNamespaceCe(SymbolPath $namespace): int
    {
        return $this->native->namespaceCouplings->subtreeCe($namespace);
    }

    public function getNamespaceCa(SymbolPath $namespace): int
    {
        return $this->native->namespaceCouplings->subtreeCa($namespace);
    }

    public function getNamespaceOwnCe(SymbolPath $namespace): int
    {
        return $this->native->namespaceCouplings->ownCe($namespace);
    }

    public function getNamespaceOwnCa(SymbolPath $namespace): int
    {
        return $this->native->namespaceCouplings->ownCa($namespace);
    }

    public function getAllClasses(): array
    {
        return $this->native->inventory->classes();
    }

    public function getAllNamespaces(): array
    {
        return $this->native->inventory->namespaces();
    }

    public function getOrdinaryClasses(): array
    {
        return $this->ordinary->classes;
    }

    public function getOrdinaryNamespaces(): array
    {
        return $this->ordinary->namespaces;
    }

    public function getCycleDependencies(SymbolPath $class): array
    {
        return $this->ordinary->cycleDependencies($class);
    }

    public function getAllDependencies(): array
    {
        return $this->ordinary->dependencies;
    }

    public function getDeclarationDependencies(): array
    {
        return $this->declarations->dependencies();
    }

    public function getClassLikeDeclarations(): array
    {
        return $this->declarations->classLikeDeclarations();
    }
}
