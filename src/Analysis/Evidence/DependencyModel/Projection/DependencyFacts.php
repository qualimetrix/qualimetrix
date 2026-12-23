<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Projection;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyFactsInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\DeclarationEvidence;
use Qualimetrix\Core\Symbol\SymbolPath;

/** Ordered assignment inputs without coupling, namespace or cycle indexes. */
final readonly class DependencyFacts implements DependencyFactsInterface
{
    /**
     * @param list<Dependency> $dependencies
     * @param list<SymbolPath> $classes
     */
    public function __construct(
        private DeclarationEvidence $declarations,
        private array $dependencies,
        private array $classes,
    ) {}

    public function getClassLikeDeclarations(): array
    {
        return $this->declarations->classLikeDeclarations();
    }

    public function getDeclarationDependencies(): array
    {
        return $this->declarations->dependencies();
    }

    public function getOrdinaryClasses(): array
    {
        return $this->classes;
    }

    public function getAllDependencies(): array
    {
        return $this->dependencies;
    }
}
