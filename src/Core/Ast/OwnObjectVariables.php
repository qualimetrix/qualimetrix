<?php

declare(strict_types=1);

namespace Qualimetrix\Core\Ast;

use PhpParser\Node;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\NullableType;
use PhpParser\Node\UnionType;

/**
 * The variables of a function that hold an object of the class it is written in, given that
 * class's fully qualified name: parameters typed `self`, the own name, `?self` or `self|null`,
 * never written to in the body. PHP lets a method read the private members of any object of
 * its own class, so `$other->p` in `equals(self $other)` uses `p`.
 */
final class OwnObjectVariables
{
    /** @return array<string, true> */
    public static function of(Node\FunctionLike $function, string $ownClass): array
    {
        $names = [];
        foreach ($function->getParams() as $parameter) {
            if (!$parameter->var instanceof Variable || !\is_string($parameter->var->name)
                || $parameter->variadic || $parameter->byRef
                || !self::isOwnType($parameter->type, $ownClass)
                || VariableRebinding::occursIn($function->getStmts() ?? [], $parameter->var->name)
            ) {
                continue;
            }
            $names[$parameter->var->name] = true;
        }

        return $names;
    }

    private static function isOwnType(?Node $type, string $ownClass): bool
    {
        if ($type instanceof NullableType) {
            return self::isOwnType($type->type, $ownClass);
        }

        if ($type instanceof UnionType) {
            $others = array_values(array_filter(
                $type->types,
                static fn(Node $member): bool => !($member instanceof Identifier && $member->toLowerString() === 'null'),
            ));

            return \count($others) === 1 && \count($type->types) === 2 && self::isOwnType($others[0], $ownClass);
        }

        return $type instanceof Node\Name && OwnClass::denotes($type, $ownClass);
    }
}
