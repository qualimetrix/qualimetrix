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
    public static function project(
        array $dependencies,
        array $declarations,
        array $mixed,
        array $canonicalByFold,
        ?GraphGrowth $growth = null,
    ): self {
        $endpoints = [];
        $canonicalDeclarations = self::declarations($declarations, $canonicalByFold, $endpoints, $growth);
        $namedClasses = null;
        $canonicalDependencies = [];
        foreach ($dependencies as $dependency) {
            $growth?->check();
            $sourceSpelling = $dependency->sourceLogical()->toString();
            $targetSpelling = $dependency->targetLogical()->toString();
            $source = $canonicalByFold[ClassNameSpelling::fold($sourceSpelling)];
            $target = $canonicalByFold[ClassNameSpelling::fold($targetSpelling)];
            if ($source === $target && !DeclarationEvidence::isNamedClassSelfExtends($dependency, $declarations, $namedClasses, $growth)) {
                continue;
            }
            $growth?->append(\count($canonicalDependencies));
            $canonicalDependencies[] = $sourceSpelling === $source && $targetSpelling === $target
                ? $dependency
                : $dependency->withLogicalEndpoints(
                    self::endpoint($source, $endpoints, $growth),
                    self::endpoint($target, $endpoints, $growth),
                );
        }
        $growth?->check();

        return new self($canonicalDependencies, $canonicalDeclarations, $mixed, $canonicalByFold);
    }

    /**
     * @param list<ClassLikeDeclaration> $declarations
     * @param array<string, string> $canonicalByFold
     * @param array<string, LogicalClassPath> $endpoints
     *
     * @return list<ClassLikeDeclaration>
     */
    private static function declarations(array $declarations, array $canonicalByFold, array &$endpoints, ?GraphGrowth $growth): array
    {
        $result = [];
        foreach ($declarations as $declaration) {
            $growth?->append(\count($result));
            $spelling = $declaration->logical->symbolPath->toString();
            $canonical = $canonicalByFold[ClassNameSpelling::fold($spelling)];
            $result[] = $spelling === $canonical
                ? $declaration
                : $declaration->withLogicalClass(self::endpoint($canonical, $endpoints, $growth));
        }

        return $result;
    }

    /** @param array<string, LogicalClassPath> $endpoints */
    private static function endpoint(string $name, array &$endpoints, ?GraphGrowth $growth): LogicalClassPath
    {
        if (!isset($endpoints[$name])) {
            $growth?->index(\count($endpoints));
            $endpoints[$name] = new LogicalClassPath(SymbolPath::fromClassFqn($name));
        }

        return $endpoints[$name];
    }
}
