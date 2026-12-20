<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Ast\Docblock;

use PHPStan\PhpDocParser\Ast\ConstExpr\ConstFetchNode;
use PHPStan\PhpDocParser\Ast\PhpDoc;
use PHPStan\PhpDocParser\Ast\Type;

/** Visit type positions in source order. Only signature and generic bindings live inside a type. */
final class TypeReferences
{
    /** @return iterable<string> */
    public static function inTag(PhpDoc\PhpDocTagValueNode $tag): iterable
    {
        if ($tag instanceof PhpDoc\MethodTagValueNode) {
            yield from self::signature($tag, []);
        } elseif ($tag instanceof PhpDoc\TemplateTagValueNode) {
            yield from self::sequence(SignatureTypes::bounds($tag), []);
        } elseif (property_exists($tag, 'type')) {
            // Every remaining admitted tag has one explicit type, except a typeless parameter.
            $type = $tag->type;
            if ($type instanceof Type\TypeNode) {
                yield from self::names($type, []);
            }
        }
    }

    /**
     * @param array<string, true> $local
     *
     * @return iterable<string>
     */
    private static function names(Type\TypeNode $type, array $local): iterable
    {
        if ($type instanceof Type\IdentifierTypeNode || $type instanceof Type\ConstTypeNode) {
            $name = self::leaf($type);
            if ($name !== null && !isset($local[$name])) {
                yield $name;
            }

            return;
        }

        if ($type instanceof Type\GenericTypeNode) {
            yield from self::generic($type, $local);
        } elseif ($type instanceof Type\CallableTypeNode) {
            yield from self::signature($type, $local);
        } elseif ($type instanceof Type\ArrayShapeNode || $type instanceof Type\ObjectShapeNode) {
            yield from self::shape($type, $local);
        } else {
            yield from self::sequence(TypeChildren::of($type), $local);
        }
    }

    /**
     * @param array<string, true> $local
     *
     * @return iterable<string>
     */
    private static function generic(Type\GenericTypeNode $type, array $local): iterable
    {
        $base = strtolower((string) $type->type);
        if ($base !== 'new') {
            yield from self::names($type->type, $local);
        }
        yield from self::arguments($type->genericTypes, $local, $base);
    }

    private static function leaf(Type\IdentifierTypeNode|Type\ConstTypeNode $type): ?string
    {
        if ($type instanceof Type\IdentifierTypeNode) {
            return $type->name;
        }
        $constant = $type->constExpr;

        return $constant instanceof ConstFetchNode && $constant->className !== '' ? $constant->className : null;
    }

    /**
     * @param array<Type\TypeNode> $types
     * @param array<string, true> $local
     *
     * @return iterable<string>
     */
    private static function sequence(array $types, array $local): iterable
    {
        foreach ($types as $type) {
            yield from self::names($type, $local);
        }
    }

    /**
     * @param array<string, true> $local
     *
     * @return iterable<string>
     */
    private static function shape(Type\ArrayShapeNode|Type\ObjectShapeNode $shape, array $local): iterable
    {
        foreach ($shape->items as $item) {
            yield from self::names($item->valueType, $local);
        }
        if ($shape instanceof Type\ArrayShapeNode && $shape->unsealedType !== null) {
            $tail = $shape->unsealedType;
            $arguments = $tail->keyType === null ? [$tail->valueType] : [$tail->keyType, $tail->valueType];
            yield from self::arguments($arguments, $local);
        }
    }

    /**
     * @param array<Type\TypeNode> $arguments
     * @param array<string, true> $local
     *
     * @return iterable<string>
     */
    private static function arguments(array $arguments, array $local, string $base = ''): iterable
    {
        $local = GenericArguments::bindings($arguments, $local, $base);
        yield from self::sequence(GenericArguments::types($arguments, $base), $local);
    }

    /**
     * @param array<string, true> $local
     *
     * @return iterable<string>
     */
    private static function signature(PhpDoc\MethodTagValueNode|Type\CallableTypeNode $signature, array $local): iterable
    {
        $local = SignatureTypes::bindings($signature, $local);
        yield from self::sequence(SignatureTypes::ordered($signature), $local);
    }
}
