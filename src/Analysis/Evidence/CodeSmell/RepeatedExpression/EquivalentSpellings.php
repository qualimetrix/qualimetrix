<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\CodeSmell\RepeatedExpression;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar;

/**
 * Spellings the language reads as one operand: the pairs to compare in place of a node's written children.
 *
 * Constants and class names are judged on their resolved name when both sides have one; an unqualified
 * constant in a namespace has none (it may be `NS\X` at run time), so it equals only its written twin.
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
            return self::sameClassName($left, $right) ? [] : self::UNEQUAL;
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
            $left instanceof Expr\ArrayDimFetch && $right instanceof Expr\ArrayDimFetch => [
                [$left->var, $right->var],
                [self::key($left->dim), self::key($right->dim)],
            ],
            $left instanceof Expr\PropertyFetch && $right instanceof Expr\PropertyFetch,
            $left instanceof Expr\NullsafePropertyFetch && $right instanceof Expr\NullsafePropertyFetch => [
                [$left->var, $right->var],
                [self::propertyName($left->name), self::propertyName($right->name)],
            ],
            $left instanceof Expr\ClassConstFetch && $right instanceof Expr\ClassConstFetch => [
                [$left->class, $right->class],
                [self::classConstantName($left->name), self::classConstantName($right->name)],
            ],
            default => null,
        };
    }

    private static function sameClassName(Node\Name $left, Node\Name $right): bool
    {
        $leftResolved = $left->getAttribute('resolvedName');
        $rightResolved = $right->getAttribute('resolvedName');
        if ($leftResolved instanceof Node\Name && $rightResolved instanceof Node\Name) {
            return strtolower($leftResolved->toString()) === strtolower($rightResolved->toString());
        }

        return $leftResolved === $rightResolved && $left::class === $right::class
            && strtolower($left->toString()) === strtolower($right->toString());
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

    /** PHP casts a canonical decimal-integer string key to that integer. */
    private static function key(?Expr $dim): mixed
    {
        if ($dim instanceof Scalar\Int_) {
            return $dim->value;
        }
        if ($dim instanceof Expr\UnaryMinus && $dim->expr instanceof Scalar\Int_) {
            return -$dim->expr->value;
        }
        if ($dim instanceof Scalar\String_) {
            return preg_match('/^(0|-?[1-9][0-9]*)$/', $dim->value) === 1 && (string) (int) $dim->value === $dim->value
                ? (int) $dim->value
                : $dim->value;
        }

        return $dim;
    }

    private static function propertyName(Node $name): mixed
    {
        return match (true) {
            $name instanceof Node\Identifier => $name->name,
            $name instanceof Scalar\String_ => $name->value,
            default => $name,
        };
    }

    private static function classConstantName(Node $name): mixed
    {
        if ($name instanceof Node\Identifier) {
            return strtolower($name->name) === 'class' ? 'class' : $name->name;
        }

        return $name;
    }
}
