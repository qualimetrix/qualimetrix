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
 * - everything in a chain after `?->` — later `->`, `?->`, `[]` and `::` links and their
 *   arguments — which the null receiver skips as a whole (`$a?->b->c(exit())`); a `::K` or
 *   `::class` link throws on null instead, which this reads as skipped: a missed finding only;
 * - every `isset()` variable after the first, which a null one skips;
 * - the body of a closure or arrow function, which runs later or never.
 *
 * The bound arguments of a partial application are evaluated when it is created.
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

    /** The receiver of a nullsafe chain, the first `isset()` variable, or what a ternary or `match` chooses a branch by. */
    private static function chosenFrom(Expr $expr): ?Expr
    {
        return match (true) {
            $expr instanceof Expr\Ternary, $expr instanceof Expr\Match_ => $expr->cond,
            $expr instanceof Expr\Isset_ => $expr->vars[0] ?? null,
            default => self::nullsafeReceiver($expr),
        };
    }

    /** The receiver of the innermost `?->` in a chain of `->`, `?->`, `[]` and `::` links ending at the expression. */
    private static function nullsafeReceiver(Expr $expr): ?Expr
    {
        $receiver = null;
        for ($link = $expr; $link !== null; $link = self::chainedFrom($link)) {
            if ($link instanceof Expr\NullsafeMethodCall || $link instanceof Expr\NullsafePropertyFetch) {
                $receiver = $link->var;
            }
        }

        return $receiver;
    }

    private static function chainedFrom(Expr $link): ?Expr
    {
        $previous = self::receiverOf($link) ?? self::classOf($link);

        return $previous instanceof Expr ? $previous : null;
    }

    private static function receiverOf(Expr $link): ?Expr
    {
        return match (true) {
            $link instanceof Expr\MethodCall, $link instanceof Expr\NullsafeMethodCall, $link instanceof Expr\PropertyFetch,
            $link instanceof Expr\NullsafePropertyFetch, $link instanceof Expr\ArrayDimFetch => $link->var,
            default => null,
        };
    }

    private static function classOf(Expr $link): ?Node
    {
        return match (true) {
            $link instanceof Expr\StaticCall, $link instanceof Expr\StaticPropertyFetch, $link instanceof Expr\ClassConstFetch => $link->class,
            default => null,
        };
    }

    /** @return list<Expr> */
    private static function subExpressions(Expr $expr): array
    {
        $operands = [];
        $properties = get_object_vars($expr);
        foreach ($expr->getSubNodeNames() as $name) {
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
