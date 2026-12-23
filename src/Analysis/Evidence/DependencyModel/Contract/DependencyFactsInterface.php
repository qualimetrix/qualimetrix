<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Contract;

use Qualimetrix\Core\Symbol\SymbolPath;

/** Ordered declaration and ordinary graph facts used to establish class contexts. */
interface DependencyFactsInterface
{
    /** @return array<SymbolPath> Declarations and ordinary endpoints, including PHPDoc-only classes */
    public function getOrdinaryClasses(): array;

    /**
     * Ordinary occurrences in encounter order, including PHPDoc references.
     *
     * Besides every coupling edge, this list keeps the `extends` edges to a
     * class PHP itself declares, which inheritance readers (DIT, NOC) need and
     * no coupling number counts.
     *
     * @return array<Dependency>
     */
    public function getAllDependencies(): array;

    /**
     * Returns every edge that states what a declaration is: its
     * {@see DependencyType::Extends}, {@see DependencyType::Implements},
     * {@see DependencyType::TraitUse} and {@see DependencyType::Attribute}
     * edges, in encounter order.
     *
     * It keeps the `implements`, `trait_use` and attribute edges whose target
     * is a class PHP itself declares, which every other query here leaves out
     * ({@see getAllDependencies()} keeps only `extends` of those, and no
     * coupling query keeps even that). Those edges count toward no coupling
     * view — not the dependency lists, the class set, Ce/Ca, nor either
     * namespace scope — but a reader asking what a class declares needs them:
     * without them a class declaring `implements \JsonSerializable` reads as
     * one that does not.
     *
     * Named class self-extends survives here; ordinary graph and coupling queries omit self edges.
     *
     * @return list<Dependency>
     */
    public function getDeclarationDependencies(): array;

    /** @return list<ClassLikeDeclaration> */
    public function getClassLikeDeclarations(): array;
}
