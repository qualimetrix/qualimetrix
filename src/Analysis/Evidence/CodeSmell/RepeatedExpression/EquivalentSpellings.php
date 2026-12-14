<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\CodeSmell\RepeatedExpression;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar;

/**
 * Spellings the language reads as one operand: the pairs to compare in place of a node's written children.
 *
 * Constants are judged on their resolved name when both sides have one; an unqualified constant in a
 * namespace has none (it may be `NS\X` at run time), so it equals only its written twin. Class names
 * are compared as {@see ClassSpelling} reads them. An array key keeps its written type: an `ArrayAccess`
 * object receives `0` and `'0'` as different keys.
 */
final class EquivalentSpellings
{
    /** The one pair that never matches. */
    private const UNEQUAL = [[0, 1]];

    private const CASE_FREE_CONSTANTS = ['true', 'false', 'null'];

    /**
     * @return list<array{mixed, mixed}>|null null when the nodes carry no equivalent spellings
     */
    public static function pairs(Node $left, Node $right): ?array
    {
        if ($left instanceof Node\Name && $right instanceof Node\Name) {
            return ClassSpelling::sameClass($left, $right) ? [] : self::UNEQUAL;
        }
        if ($left instanceof Expr\ConstFetch && $right instanceof Expr\ConstFetch) {
            return self::sameConstant($left->name, $right->name) ? [] : self::UNEQUAL;
        }

        return self::memberPairs($left, $right);
    }

    /** @return list<array{mixed, mixed}>|null */
    private static function memberPairs(Node $left, Node $right): ?array
    {
        return match (true) {
            $left instanceof Expr\PropertyFetch && $right instanceof Expr\PropertyFetch,
            $left instanceof Expr\NullsafePropertyFetch && $right instanceof Expr\NullsafePropertyFetch => [
                [$left->var, $right->var],
                [self::propertyName($left->name), self::propertyName($right->name)],
            ],
            $left instanceof Expr\ClassConstFetch && $right instanceof Expr\ClassConstFetch => ClassSpelling::fetchPairs($left, $right),
            default => null,
        };
    }

    private static function sameConstant(Node\Name $left, Node\Name $right): bool
    {
        $leftBuiltin = self::caseFreeConstant($left);
        $rightBuiltin = self::caseFreeConstant($right);
        if ($leftBuiltin !== null || $rightBuiltin !== null) {
            return $leftBuiltin === $rightBuiltin;
        }

        $leftResolved = $left->getAttribute('resolvedName');
        $rightResolved = $right->getAttribute('resolvedName');
        if ($leftResolved instanceof Node\Name && $rightResolved instanceof Node\Name) {
            return $leftResolved->toString() === $rightResolved->toString();
        }

        return $leftResolved === $rightResolved && $left::class === $right::class && $left->toString() === $right->toString();
    }

    /** `true`, `false` and `null` are global and case-insensitive in every namespace, qualified or not. */
    private static function caseFreeConstant(Node\Name $name): ?string
    {
        $lower = strtolower($name->toString());

        return \in_array($lower, self::CASE_FREE_CONSTANTS, true) && ($name->isUnqualified() || $name->isFullyQualified()) ? $lower : null;
    }

    private static function propertyName(Node $name): mixed
    {
        return match (true) {
            $name instanceof Node\Identifier => $name->name,
            $name instanceof Scalar\String_ => $name->value,
            default => $name,
        };
    }
}
