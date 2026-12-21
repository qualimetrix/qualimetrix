<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Ast\Docblock;

use PHPStan\PhpDocParser\Ast\Type;

final class TypeChildren
{
    /** @return array<Type\TypeNode> */
    public static function of(Type\TypeNode $type): array
    {
        return match (true) {
            $type instanceof Type\NullableTypeNode, $type instanceof Type\ArrayTypeNode => [$type->type],
            $type instanceof Type\IntersectionTypeNode, $type instanceof Type\UnionTypeNode => $type->types,
            $type instanceof Type\TemplateDeclarationTypeNode => [$type->bound],
            $type instanceof Type\OffsetAccessTypeNode => [$type->type, $type->offset],
            $type instanceof Type\ConditionalTypeNode => [$type->subjectType, $type->targetType, $type->if, $type->else],
            $type instanceof Type\ConditionalTypeForParameterNode => [$type->targetType, $type->if, $type->else],
            default => [],
        };
    }
}
