<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\CodeSmell\UnusedPrivate;

use PhpParser\Node;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\NullableType;
use PhpParser\Node\UnionType;
use Qualimetrix\Core\Ast\OwnClass;

/**
 * Parameters that hold an object of this class: typed `self`, the own name, `?self` or `self|null`,
 * and never written to in the body. PHP lets a method read the private members of any object
 * of its own class, so `$other->p` in `equals(self $other)` uses `p`.
 */
final class SameClassParameters
{
    /** @return array<string, true> */
    public static function of(Node\FunctionLike $function, UnusedPrivateClassData $data): array
    {
        $names = [];
        foreach ($function->getParams() as $parameter) {
            if (!$parameter->var instanceof Variable || !\is_string($parameter->var->name)
                || $parameter->variadic || $parameter->byRef
                || !self::isOwnType($parameter->type, $data)
                || VariableRebinding::occursIn($function->getStmts() ?? [], $parameter->var->name)
            ) {
                continue;
            }
            $names[$parameter->var->name] = true;
        }

        return $names;
    }

    private static function isOwnType(?Node $type, UnusedPrivateClassData $data): bool
    {
        if ($type instanceof NullableType) {
            return self::isOwnType($type->type, $data);
        }

        if ($type instanceof UnionType) {
            $others = array_values(array_filter(
                $type->types,
                static fn(Node $member): bool => !($member instanceof Identifier && $member->toLowerString() === 'null'),
            ));

            return \count($others) === 1 && \count($type->types) === 2 && self::isOwnType($others[0], $data);
        }

        return $type instanceof Node\Name && OwnClass::denotes($type, $data->qualifiedName());
    }
}
