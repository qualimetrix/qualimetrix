<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\CodeSmell\UnusedPrivate;

use PhpParser\Node;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\NodeFinder;

/**
 * The nodes that run in the variable scope of the code they are given. A closure, an arrow
 * function, a nested function and a class body are scopes of their own: of a closure only its
 * `use` list belongs to the outer scope, and of the others nothing.
 */
final class LocalScope
{
    /**
     * @param array<Node> $nodes
     *
     * @return list<Node>
     */
    public static function nodes(array $nodes): array
    {
        $finder = new NodeFinder();
        $all = $finder->find($nodes, static fn(Node $node): bool => true);
        $inner = self::insideNestedScopes($all, $finder);
        $own = [];
        foreach ($all as $node) {
            match (true) {
                isset($inner[spl_object_id($node)]) => null,
                $node instanceof Closure => array_push($own, ...$node->uses),
                self::opensScope($node) => null,
                default => $own[] = $node,
            };
        }

        return $own;
    }

    /**
     * Object ids of the nodes inside a nested scope, the scope node itself excluded.
     *
     * @param array<Node> $all
     *
     * @return array<int, true>
     */
    private static function insideNestedScopes(array $all, NodeFinder $finder): array
    {
        $inner = [];
        foreach (array_filter($all, self::opensScope(...)) as $scope) {
            foreach ($finder->find([$scope], static fn(Node $descendant): bool => $descendant !== $scope) as $descendant) {
                $inner[spl_object_id($descendant)] = true;
            }
        }

        return $inner;
    }

    private static function opensScope(Node $node): bool
    {
        return $node instanceof FunctionLike || $node instanceof ClassLike;
    }
}
