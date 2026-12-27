<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Extraction\Handler;

use PhpParser\Node;
use PhpParser\Node\Name;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\AttributeSite;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\TypeShape;
use Qualimetrix\Analysis\Evidence\DependencyModel\Extraction\DependencyContext;

final class TypeDependencyHelper
{
    /**
     * @var list<string>
     */
    private const array BUILTIN_TYPES = [
        'int', 'integer', 'float', 'double', 'string', 'bool', 'boolean',
        'array', 'object', 'callable', 'iterable', 'void', 'null', 'never',
        'mixed', 'true', 'false', 'self', 'static', 'parent',
    ];

    public static function processType(Node $type, DependencyType $dependencyType, DependencyContext $context, bool $isSignature): void
    {
        self::processTypeWithShape($type, $dependencyType, self::shapeOf($type), $context, $isSignature);
    }

    public static function registerHooks(Node\Stmt\Property|Node\Param $property, DependencyContext $context): void
    {
        if ($property->isPrivate() || $property->isPrivateSet()) {
            return;
        }
        foreach ($property->hooks as $hook) {
            if ($hook->name->toLowerString() === 'set') {
                $context->registerVisibleSetter($hook);
            }
        }
    }

    private static function processTypeWithShape(
        Node $type,
        DependencyType $dependencyType,
        TypeShape $shape,
        DependencyContext $context,
        bool $isSignature,
    ): void {
        if ($type instanceof Name) {
            if ($type->isSpecialClassName()) {
                return;
            }

            $resolved = $context->getResolver()->resolve($type);
            $context->addTypeDependency($resolved, $dependencyType, $shape, $type->getStartLine(), $isSignature);

            return;
        }

        if ($type instanceof Node\NullableType) {
            self::processTypeWithShape($type->type, $dependencyType, $shape, $context, $isSignature);

            return;
        }

        if ($type instanceof Node\UnionType || $type instanceof Node\IntersectionType) {
            foreach ($type->types as $subType) {
                self::processTypeWithShape($subType, $dependencyType, $shape, $context, $isSignature);
            }
        }
    }

    /**
     * @param array<Node\AttributeGroup> $attrGroups
     */
    public static function processAttributes(
        array $attrGroups,
        int $fallbackLine,
        AttributeSite $site,
        DependencyContext $context,
    ): void {
        foreach ($attrGroups as $attrGroup) {
            foreach ($attrGroup->attrs as $attr) {
                $context->addAttributeDependency(
                    $context->getResolver()->resolve($attr->name),
                    $site,
                    $attr->getStartLine() !== 0 ? $attr->getStartLine() : $fallbackLine,
                );
            }
        }
    }

    public static function isBuiltinType(string $name): bool
    {
        return \in_array(strtolower($name), self::BUILTIN_TYPES, true);
    }

    private static function shapeOf(Node $type): TypeShape
    {
        if ($type instanceof Node\NullableType) {
            return TypeShape::Nullable;
        }

        if ($type instanceof Node\UnionType) {
            return self::unionShape($type);
        }

        if ($type instanceof Node\IntersectionType) {
            return TypeShape::Intersection;
        }

        return TypeShape::Single;
    }

    private static function unionShape(Node\UnionType $type): TypeShape
    {
        foreach ($type->types as $member) {
            if ($member instanceof Node\IntersectionType) {
                return TypeShape::Dnf;
            }
        }

        return self::isNullableUnion($type) ? TypeShape::Nullable : TypeShape::Union;
    }

    private static function isNullableUnion(Node\UnionType $type): bool
    {
        if (\count($type->types) !== 2) {
            return false;
        }

        foreach ($type->types as $member) {
            if ($member instanceof Node\Identifier && strtolower($member->toString()) === 'null') {
                return true;
            }
        }

        return false;
    }
}
