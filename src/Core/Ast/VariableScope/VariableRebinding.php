<?php

declare(strict_types=1);

namespace Qualimetrix\Core\Ast\VariableScope;

use PhpParser\Node;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignOp;
use PhpParser\Node\Expr\AssignRef;
use PhpParser\Node\Expr\ClosureUse;
use PhpParser\Node\Expr\List_;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\StaticVar;
use PhpParser\Node\Stmt\Catch_;
use PhpParser\Node\Stmt\Foreach_;
use PhpParser\Node\Stmt\Global_;
use PhpParser\Node\Stmt\Unset_;
use PhpParser\NodeFinder;

/**
 * Whether code gives a local variable a new value or binds it: an assignment, a reference, a
 * loop or catch target, `global`, `static`, `unset` or a by-reference closure use.
 *
 * Only the code of the variable's own scope is read ({@see LocalScope}): a write in a nested
 * closure reaches it only through a by-reference closure use.
 *
 * A write through `extract()`, `$$name` or a by-reference argument is not seen.
 */
final class VariableRebinding
{
    /** @param array<Node> $nodes */
    public static function occursIn(array $nodes, string $name): bool
    {
        return self::count($nodes, $name) > 0;
    }

    /**
     * How many nodes of the code's own scope bind the variable.
     *
     * @param array<Node> $nodes
     */
    public static function count(array $nodes, string $name): int
    {
        return \count(array_filter(LocalScope::nodes($nodes), static fn(Node $node): bool => self::rebinds($node, $name)));
    }

    private static function rebinds(Node $node, string $name): bool
    {
        return match (true) {
            $node instanceof Assign, $node instanceof AssignOp => self::targets($node->var, $name),
            $node instanceof AssignRef => self::targets($node->var, $name) || self::targets($node->expr, $name),
            $node instanceof Foreach_ => ($node->keyVar !== null && self::targets($node->keyVar, $name)) || self::targets($node->valueVar, $name),
            default => self::declares($node, $name),
        };
    }

    private static function declares(Node $node, string $name): bool
    {
        return match (true) {
            $node instanceof Global_, $node instanceof Unset_ => array_filter($node->vars, static fn(Node $target): bool => self::targets($target, $name)) !== [],
            $node instanceof Catch_ => $node->var !== null && $node->var->name === $name,
            $node instanceof ClosureUse => $node->byRef && $node->var->name === $name,
            $node instanceof StaticVar => $node->var->name === $name,
            default => false,
        };
    }

    private static function targets(Node $target, string $name): bool
    {
        if ($target instanceof Variable) {
            return $target->name === $name;
        }

        return ($target instanceof List_ || $target instanceof Array_)
            && (new NodeFinder())->findFirst($target, static fn(Node $node): bool => $node instanceof Variable && $node->name === $name) !== null;
    }
}
