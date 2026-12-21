<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Ast\Docblock;

use PHPStan\PhpDocParser\Ast\PhpDoc;
use PHPStan\PhpDocParser\Ast\Type;

final class SignatureTypes
{
    /**
     * @param array<string, true> $local
     *
     * @return array<string, true>
     */
    public static function bindings(PhpDoc\MethodTagValueNode|Type\CallableTypeNode $signature, array $local): array
    {
        foreach ($signature->templateTypes as $template) {
            $local[$template->name] = true;
        }

        return $local;
    }

    /** @return list<Type\TypeNode> */
    public static function ordered(PhpDoc\MethodTagValueNode|Type\CallableTypeNode $signature): array
    {
        $types = [];
        if ($signature instanceof Type\CallableTypeNode) {
            $types[] = $signature->identifier;
        } elseif ($signature->returnType !== null) {
            $types[] = $signature->returnType;
        }
        foreach ($signature->templateTypes as $template) {
            array_push($types, ...self::bounds($template));
        }
        foreach ($signature->parameters as $parameter) {
            if ($parameter->type !== null) {
                $types[] = $parameter->type;
            }
        }
        if ($signature instanceof Type\CallableTypeNode) {
            $types[] = $signature->returnType;
        }

        return $types;
    }

    /** @return list<Type\TypeNode> */
    public static function bounds(PhpDoc\TemplateTagValueNode $template): array
    {
        $types = [];
        foreach ([$template->bound, $template->lowerBound] as $bound) {
            if ($bound !== null) {
                $types[] = $bound;
            }
        }

        return $types;
    }
}
