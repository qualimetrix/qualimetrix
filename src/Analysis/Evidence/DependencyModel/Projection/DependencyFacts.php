<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Projection;

use Qualimetrix\Analysis\Evidence\DependencyModel\CanonicalGraphInput;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyFactsInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\DeclarationEvidence;
use Qualimetrix\Analysis\Evidence\DependencyModel\GraphGrowth;
use Qualimetrix\Core\Symbol\SymbolPath;

/** Ordered assignment inputs without coupling, namespace or cycle indexes. */
final readonly class DependencyFacts implements DependencyFactsInterface
{
    private DeclarationEvidence $declarations;

    /**
     * @param list<Dependency> $dependencies
     * @param list<SymbolPath> $classes
     */
    public function __construct(
        CanonicalGraphInput $input,
        private array $dependencies,
        private array $classes,
        ?GraphGrowth $growth,
    ) {
        $this->declarations = new DeclarationEvidence(DeclarationEvidence::declarationsAmong($input->dependencies, $growth), $input->declarations);
    }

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
