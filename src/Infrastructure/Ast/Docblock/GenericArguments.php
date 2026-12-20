<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Ast\Docblock;

use PHPStan\PhpDocParser\Ast\Type;

final class GenericArguments
{
    /**
     * @param array<Type\TypeNode> $arguments
     * @param array<string, true> $local
     *
     * @return array<string, true>
     */
    public static function bindings(array $arguments, array $local, string $base): array
    {
        foreach ($arguments as $argument) {
            if ($argument instanceof Type\TemplateDeclarationTypeNode) {
                $local[$argument->name] = true;
            }
        }
        if ($base === 'class-string-map' && ($arguments[0] ?? null) instanceof Type\IdentifierTypeNode
            && !str_contains($arguments[0]->name, '\\')
        ) {
            $local[$arguments[0]->name] = true;
        }

        return $local;
    }

    /**
     * @param array<Type\TypeNode> $arguments
     *
     * @return array<Type\TypeNode>
     */
    public static function types(array $arguments, string $base): array
    {
        if ($base !== 'int') {
            return $arguments;
        }
        foreach ($arguments as $index => $argument) {
            if ($argument instanceof Type\IdentifierTypeNode && \in_array($argument->name, ['min', 'max'], true)) {
                unset($arguments[$index]);
            }
        }

        return $arguments;
    }
}
