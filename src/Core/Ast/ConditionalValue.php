<?php

declare(strict_types=1);

namespace Qualimetrix\Core\Ast;

use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignOp;
use PhpParser\Node\Expr\BinaryOp\Coalesce;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\Clone_;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\Match_;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\Ternary;
use PhpParser\Node\MatchArm;

/**
 * The expressions whose value an expression may take: each branch of a
 * ternary, `?:`, `??`, `??=` or `match`, the assigned value of `=` and the
 * cloned value of `clone`, recursively.
 *
 * A capture, a closure and a `new` object are truthy and never null: when
 * every alternative on the left of `?:` or `??` is one, the right side never
 * runs. A `match` no arm matches throws, so it has only its arms.
 */
final class ConditionalValue
{
    /** @return list<Expr> */
    public static function alternatives(Expr $expr): array
    {
        return match (true) {
            $expr instanceof Ternary && $expr->if !== null => [...self::alternatives($expr->if), ...self::alternatives($expr->else)],
            $expr instanceof Ternary => self::unlessObjects($expr->cond, $expr->else),
            $expr instanceof Coalesce => self::unlessObjects($expr->left, $expr->right),
            $expr instanceof Match_ => array_merge(...array_map(static fn(MatchArm $arm): array => self::alternatives($arm->body), $expr->arms)),
            $expr instanceof Assign, $expr instanceof Clone_ => self::alternatives($expr->expr),
            $expr instanceof AssignOp\Coalesce => [$expr->var, ...self::alternatives($expr->expr)],
            default => [$expr],
        };
    }

    /**
     * The alternatives of `$left ?: $right` or `$left ?? $right`.
     *
     * @return list<Expr>
     */
    private static function unlessObjects(Expr $left, Expr $right): array
    {
        $alternatives = self::alternatives($left);

        return array_all($alternatives, self::isObject(...)) ? $alternatives : [...$alternatives, ...self::alternatives($right)];
    }

    private static function isObject(Expr $expr): bool
    {
        return $expr instanceof Closure || $expr instanceof ArrowFunction || $expr instanceof New_
            || $expr instanceof CallLike && CaptureInvocation::isCapture($expr);
    }
}
