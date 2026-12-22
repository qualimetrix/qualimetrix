<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Composer;

use PhpParser\Node;
use PhpParser\NodeFinder;
use Qualimetrix\Infrastructure\Composer\Observation\InstallInputs;

/**
 * The path a generated classmap entry names, without running the file.
 *
 * Composer writes entries as `$vendorDir . '/acme/src/Thing.php'`, so the value
 * is an expression rather than a string and the two variables the file defines
 * have to be substituted. Anything else -- a call, a constant, a shape a future
 * composer might emit -- yields null rather than a guess, so an entry this
 * cannot read is skipped instead of pointing somewhere wrong.
 */
final readonly class ClassmapPath
{
    /**
     * Resolve literal keys in traversal order, retaining the first readable path.
     *
     * @param array<Node\Stmt> $statements
     * @param array<string, string> $variables
     *
     * @return array<string, string>
     */
    public function entries(array $statements, array $variables, ?InstallInputs $inputs): array
    {
        $entries = [];
        foreach ((new NodeFinder())->findInstanceOf($statements, Node\Expr\ArrayItem::class) as $item) {
            if (!$item->key instanceof Node\Scalar\String_) {
                continue;
            }
            $inputs?->reserve(\strlen($item->key->value));
            $path = $this->resolve($item->value, $variables, $inputs);
            if ($path !== null && !isset($entries[$item->key->value])) {
                $inputs?->reserve(\strlen($path));
                $entries[$item->key->value] = $path;
            }
        }

        return $entries;
    }

    /**
     * @param array<string, string> $variables
     */
    public function resolve(Node $node, array $variables, ?InstallInputs $inputs = null): ?string
    {
        if ($node instanceof Node\Scalar\String_) {
            return $node->value;
        }

        if ($node instanceof Node\Expr\Variable && \is_string($node->name)) {
            return $variables[$node->name] ?? null;
        }

        return $node instanceof Node\Expr\BinaryOp\Concat ? $this->concat($node, $variables, $inputs) : null;
    }

    /** @param array<string, string> $variables */
    private function concat(Node\Expr\BinaryOp\Concat $node, array $variables, ?InstallInputs $inputs): ?string
    {
        $left = $this->resolve($node->left, $variables, $inputs);
        $right = $this->resolve($node->right, $variables, $inputs);
        if ($left === null || $right === null) {
            return null;
        }
        $inputs?->reserve(\strlen($left) + \strlen($right));

        return $left . $right;
    }
}
