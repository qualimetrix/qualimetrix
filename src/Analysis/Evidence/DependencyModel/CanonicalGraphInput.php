<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Core\Symbol\ClassNameSpelling;
use Qualimetrix\Core\Symbol\LogicalClassPath;
use Qualimetrix\Core\Symbol\MixedSpelling;
use Qualimetrix\Core\Symbol\SymbolPath;

/** Canonical logical identities and the spelling conflicts observed while folding them. */
final readonly class CanonicalGraphInput
{
    /**
     * @param list<Dependency> $dependencies
     * @param list<ClassLikeDeclaration> $declarations
     * @param list<MixedSpelling> $mixedSpellings
     * @param array<string, string> $canonicalByFold
     */
    public function __construct(
        public array $dependencies,
        public array $declarations,
        public array $mixedSpellings,
        public array $canonicalByFold,
    ) {}

    /**
     * @param list<Dependency> $dependencies
     * @param list<ClassLikeDeclaration> $declarations
     * @param list<MixedSpelling> $mixed
     * @param array<string, string> $canonicalByFold
     */
    public static function project(array $dependencies, array $declarations, array $mixed, array $canonicalByFold): self
    {
        $canonicalDeclarations = array_map(
            static function (ClassLikeDeclaration $declaration) use ($canonicalByFold): ClassLikeDeclaration {
                $spelling = $declaration->logical->symbolPath->toString();
                $canonical = $canonicalByFold[ClassNameSpelling::fold($spelling)];

                return $spelling === $canonical
                    ? $declaration
                    : $declaration->withLogicalClass(new LogicalClassPath(SymbolPath::fromClassFqn($canonical)));
            },
            $declarations,
        );

        $namedClasses = DeclarationEvidence::namedClassIndex($declarations);
        $canonicalDependencies = [];
        // A spelling change at either end must not duplicate both names at every site.
        $endpoints = [];
        foreach ($dependencies as $dependency) {
            $sourceSpelling = $dependency->sourceLogical()->toString();
            $targetSpelling = $dependency->targetLogical()->toString();
            $source = $canonicalByFold[ClassNameSpelling::fold($sourceSpelling)];
            $target = $canonicalByFold[ClassNameSpelling::fold($targetSpelling)];
            if ($source === $target && !DeclarationEvidence::isNamedClassSelfExtends($dependency, $namedClasses)) {
                continue;
            }
            $canonicalDependencies[] = $sourceSpelling === $source && $targetSpelling === $target
                ? $dependency
                : $dependency->withLogicalEndpoints(
                    $endpoints[$source] ??= new LogicalClassPath(SymbolPath::fromClassFqn($source)),
                    $endpoints[$target] ??= new LogicalClassPath(SymbolPath::fromClassFqn($target)),
                );
        }

        return new self($canonicalDependencies, $canonicalDeclarations, $mixed, $canonicalByFold);
    }
}
