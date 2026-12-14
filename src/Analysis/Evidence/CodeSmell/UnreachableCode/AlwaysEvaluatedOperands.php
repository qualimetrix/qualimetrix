<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\CodeSmell\UnreachableCode;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\ArrayItem;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\FunctionLike;

/**
 * The direct operands PHP evaluates every time it evaluates an expression, before the expression
 * completes: every sub-expression, argument value and array item, except where PHP chooses at run
 * time whether to evaluate it —
 *
 * - the right side of `&&`, `||`, `and`, `or` and `??`, and of `??=`;
 * - the branches of a ternary, `?:` and `match` (their condition or subject is evaluated);
 * - anything after `?->`, skipped when the receiver is null;
 * - the arguments of a capture (`f(exit(), ?)`), which are not a call written here;
 * - the body of a closure or arrow function, which runs later or never.
 *
 * An anonymous class body is a statement, not an operand.
 */
final class AlwaysEvaluatedOperands
{
    private const array SHORT_CIRCUIT = ['&&', '||', 'and', 'or', '??'];

    /** @return list<Expr> */
    public static function of(Expr $expr): array
    {
        if ($expr instanceof FunctionLike) {
            return [];
        }
        $first = self::shortCircuitLeft($expr) ?? self::chosenFrom($expr);

        return $first !== null ? [$first] : self::subExpressions($expr);
    }

    /** The left side of an operator that may skip its right side. */
    private static function shortCircuitLeft(Expr $expr): ?Expr
    {
        return match (true) {
            $expr instanceof BinaryOp && \in_array($expr->getOperatorSigil(), self::SHORT_CIRCUIT, true) => $expr->left,
            $expr instanceof Expr\AssignOp && $expr->getType() === 'Expr_AssignOp_Coalesce' => $expr->var,
            default => null,
        };
    }

    /** The receiver of `?->`, or the condition or subject a ternary or `match` chooses a branch by. */
    private static function chosenFrom(Expr $expr): ?Expr
    {
        return match (true) {
            $expr instanceof Expr\NullsafeMethodCall, $expr instanceof Expr\NullsafePropertyFetch => $expr->var,
            $expr instanceof Expr\Ternary, $expr instanceof Expr\Match_ => $expr->cond,
            default => null,
        };
    }

    /** @return list<Expr> */
    private static function subExpressions(Expr $expr): array
    {
        $operands = [];
        $properties = get_object_vars($expr);
        foreach ($expr->getSubNodeNames() as $name) {
            if ($name === 'args' && $expr instanceof Expr\CallLike && $expr->isPartialFunctionApplication()) {
                continue;
            }
            $value = $properties[$name] ?? null;
            foreach (\is_array($value) ? $value : [$value] as $child) {
                array_push($operands, ...self::operands($child));
            }
        }

        return $operands;
    }

    /** @return list<Expr> */
    private static function operands(mixed $child): array
    {
        return match (true) {
            $child instanceof Expr => [$child],
            $child instanceof Arg => [$child->value],
            $child instanceof ArrayItem => array_values(array_filter([$child->key, $child->value], static fn(?Node $part): bool => $part instanceof Expr)),
            default => [],
        };
    }
}
