<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Core\Symbol\ClassType;

/**
 * Exact named declaration facts and the dependencies declarations state about themselves.
 *
 * @qmx-threshold health.cohesion 40.0 -- Independent immutable observations or stateless declaration operations intentionally have no shared instance-field graph; this finite class boundary keeps a further cohesion loss visible.
 */
final readonly class DeclarationEvidence
{
    /**
     * @param list<Dependency> $dependencies
     * @param list<ClassLikeDeclaration> $classLikeDeclarations
     */
    public function __construct(private array $dependencies, private array $classLikeDeclarations) {}

    /**
     * @param list<ClassLikeDeclaration> $declarations
     *
     * @return array<string, true>
     */
    private static function namedClassIndex(array $declarations, ?GraphGrowth $growth): array
    {
        $namedClasses = [];
        foreach ($declarations as $declaration) {
            if ($declaration->type === ClassType::Class_) {
                $growth?->index(\count($namedClasses));
                $namedClasses[$declaration->declaration->toCanonical()] = true;
            }
        }

        return $namedClasses;
    }

    /**
     * @param list<ClassLikeDeclaration> $declarations
     * @param array<string, true>|null $namedClasses
     */
    public static function isNamedClassSelfExtends(
        Dependency $dependency,
        array $declarations,
        ?array &$namedClasses,
        ?GraphGrowth $growth,
    ): bool {
        if ($dependency->type !== DependencyType::Extends || $dependency->interfaceExtends || $dependency->describesNestedAnonymousClass) {
            return false;
        }
        $namedClasses ??= self::namedClassIndex($declarations, $growth);

        return isset($namedClasses[$dependency->source->toCanonical()]);
    }

    /**
     * @param array<Dependency> $dependencies
     *
     * @return list<Dependency>
     */
    public static function declarationsAmong(array $dependencies, ?GraphGrowth $growth = null): array
    {
        $result = [];
        foreach ($dependencies as $dependency) {
            if (\in_array($dependency->type, [DependencyType::Extends, DependencyType::Implements, DependencyType::TraitUse, DependencyType::Attribute], true)) {
                $growth?->append(\count($result));
                $result[] = $dependency;
            }
        }

        return $result;
    }

    /** @return list<Dependency> */
    public function dependencies(): array
    {
        return $this->dependencies;
    }

    /** @return list<ClassLikeDeclaration> */
    public function classLikeDeclarations(): array
    {
        return $this->classLikeDeclarations;
    }
}
