<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Contract;

use Qualimetrix\Core\Symbol\SymbolPath;

/**
 * Interface for querying dependency relationships between classes and namespaces.
 *
 * This interface works with class-level and namespace-level SymbolPath only.
 *
 * The graph provides efficient lookups for coupling metrics:
 * - Ca (Afferent Coupling): incoming dependencies
 * - Ce (Efferent Coupling): outgoing dependencies
 * - I (Instability): Ce / (Ca + Ce)
 */
interface DependencyGraphInterface extends DependencyFactsInterface
{
    /** @return list<ClassLikeDeclaration> Declaration facts available alongside full metric indexes. */
    public function getClassLikeDeclarations(): array;

    /**
     * Returns all dependencies FROM the given class (efferent dependencies).
     *
     * Native coupling excludes PHPDoc and built-in targets: an `extends` of a class
     * PHP itself declares is not among them, though {@see getAllDependencies()}
     * keeps it.
     *
     * @param SymbolPath $class Class-level SymbolPath
     *
     * @return array<Dependency> Dependencies where this class is the source
     */
    public function getClassDependencies(SymbolPath $class): array;

    /**
     * Returns all dependencies TO the given class (afferent dependencies).
     *
     * Coupling edges only, as for {@see getClassDependencies()}.
     *
     * @param SymbolPath $class Class-level SymbolPath
     *
     * @return array<Dependency> Dependencies where this class is the target
     */
    public function getClassDependents(SymbolPath $class): array;

    /**
     * Returns Efferent Coupling for a class.
     *
     * Ce = count of unique external classes this class depends on.
     */
    public function getClassCe(SymbolPath $class): int;

    /**
     * Returns Afferent Coupling for a class.
     *
     * Ca = count of unique external classes that depend on this class.
     */
    public function getClassCa(SymbolPath $class): int;

    /**
     * Returns Efferent Coupling for a namespace.
     *
     * Ce = count of unique external classes that classes in this namespace depend on.
     * Only counts dependencies to classes outside this namespace.
     */
    public function getNamespaceCe(SymbolPath $namespace): int;

    /**
     * Returns Afferent Coupling for a namespace.
     *
     * Ca = count of unique external classes that depend on classes in this namespace.
     * Only counts dependencies from classes outside this namespace.
     */
    public function getNamespaceCa(SymbolPath $namespace): int;

    /**
     * Returns Efferent Coupling (Ce) for the declarations of exactly this
     * namespace, ignoring the ones its sub-namespaces hold.
     *
     * For a namespace with no sub-namespaces this equals {@see getNamespaceCe()}.
     * For one that also contains sub-namespaces the two differ: the subtree
     * rollup treats a dependency on a sub-namespace as internal, the own scope
     * counts it as a crossing.
     */
    public function getNamespaceOwnCe(SymbolPath $namespace): int;

    /**
     * Returns Afferent Coupling (Ca) for the declarations of exactly this
     * namespace, ignoring the ones its sub-namespaces hold.
     *
     * The own-scope counterpart of {@see getNamespaceCa()}; see
     * {@see getNamespaceOwnCe()} for how the two scopes differ.
     */
    public function getNamespaceOwnCa(SymbolPath $namespace): int;

    /**
     * Native class inventory, including isolated declarations. PHPDoc adds no vertices here.
     *
     * @return array<SymbolPath> Class-level SymbolPaths
     */
    public function getAllClasses(): array;

    /**
     * Native namespace inventory, including ancestors of native leaves only.
     *
     * @return array<SymbolPath> Namespace-level SymbolPaths
     */
    public function getAllNamespaces(): array;

    /** @return array<SymbolPath> Ordinary namespaces and their ancestors */
    public function getOrdinaryNamespaces(): array;

    /**
     * Outgoing ordinary occurrences excluding built-in targets, before cycle rule filters.
     *
     * @return array<Dependency> Empty for an unknown class
     */
    public function getCycleDependencies(SymbolPath $class): array;
}
