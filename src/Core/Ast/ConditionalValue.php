<?php

declare(strict_types=1);

namespace Qualimetrix\Core\Ast;

use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignOp;
use PhpParser\Node\Expr\BinaryOp\Coalesce;
use PhpParser\Node\Expr\Clone_;
use PhpParser\Node\Expr\Match_;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\Ternary;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\MatchArm;

/**
 * The expressions whose value an expression may take: each branch of a
 * ternary, `?:`, `??`, `??=` or `match`, the assigned value of `=` and the
 * cloned value of `clone`, recursively.
 *
 * A capture and a closure are truthy and never null, and a `new` object is
 * never null: when every alternative on the left of `?:` is truthy, or on the
 * left of `??` never null, the right side never runs. A `new` object may be
 * falsy (`new SimpleXMLElement('<a/>')`). A `match` no arm matches throws, so
 * it has only its arms.
 */
final class ConditionalValue
{
    /** @return list<Expr> */
    public static function alternatives(Expr $expr): array
    {
        return match (true) {
            $expr instanceof Ternary && $expr->if !== null => [...self::alternatives($expr->if), ...self::alternatives($expr->else)],
            $expr instanceof Ternary => self::unless($expr->cond, $expr->else, self::isTruthy(...)),
            $expr instanceof Coalesce => self::unless($expr->left, $expr->right, self::isNeverNull(...)),
            $expr instanceof Match_ => array_merge(...array_map(static fn(MatchArm $arm): array => self::alternatives($arm->body), $expr->arms)),
            $expr instanceof Assign, $expr instanceof Clone_ => self::alternatives($expr->expr),
            $expr instanceof AssignOp\Coalesce => [$expr->var, ...self::alternatives($expr->expr)],
            default => [$expr],
        };
    }

    /**
     * The alternatives of `$left ?: $right` or `$left ?? $right`: the right side's
     * only when some left alternative may fail $keepsLeft.
     *
     * @param callable(Expr): bool $keepsLeft
     *
     * @return list<Expr>
     */
    private static function unless(Expr $left, Expr $right, callable $keepsLeft): array
    {
        $alternatives = self::alternatives($left);

        return array_all($alternatives, $keepsLeft) ? $alternatives : [...$alternatives, ...self::alternatives($right)];
    }

    private static function isTruthy(Expr $expr): bool
    {
        return $expr instanceof FunctionLike || CaptureInvocation::isCapture($expr);
    }

    private static function isNeverNull(Expr $expr): bool
    {
        return $expr instanceof New_ || self::isTruthy($expr);
    }
}
