<?php

declare(strict_types=1);

namespace Qualimetrix\Core\Ast;

use PhpParser\ErrorHandler;
use PhpParser\ErrorHandler\Collecting;
use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\Node\Stmt\Block;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;

/**
 * Resolves every name of an AST as PHP does, recording it in the `resolvedName`
 * attribute, or in `namespacedName` where the target is chosen at run time.
 *
 * An unqualified function call in a namespace is such a name, unless the file
 * declares that namespaced function at its top level: PHP declares those before
 * the file runs, so the call names it wherever it is written, and it is
 * recorded as resolved, as an import would make it.
 */
final class NameResolution
{
    /** @param array<Node> $ast */
    public static function resolve(array $ast, ?ErrorHandler $errorHandler = null): void
    {
        $traverser = new NodeTraverser(new NameResolver($errorHandler ?? new Collecting(), ['replaceNodes' => false]));
        $traverser->traverse($ast);
        self::resolveCallsOfDeclaredFunctions($ast);
    }

    /** @param array<Node> $ast */
    private static function resolveCallsOfDeclaredFunctions(array $ast): void
    {
        $declared = self::unconditionalFunctions($ast);
        if ($declared === []) {
            return;
        }
        foreach ((new NodeFinder())->findInstanceOf($ast, FuncCall::class) as $call) {
            $namespaced = $call->name instanceof Name ? $call->name->getAttribute('namespacedName') : null;
            if ($namespaced instanceof Name && !$call->name->hasAttribute('resolvedName') && isset($declared[$namespaced->toLowerString()])) {
                $call->name->setAttribute('resolvedName', new FullyQualified($namespaced, $namespaced->getAttributes()));
            }
        }
    }

    /**
     * Lower-case names of the functions declared at the top level of the file or of
     * one of its namespace blocks; a declaration in a branch or a body runs only there.
     *
     * @param array<Node> $ast
     *
     * @return array<string, true>
     */
    private static function unconditionalFunctions(array $ast): array
    {
        $declared = [];
        foreach ($ast as $statement) {
            foreach ($statement instanceof Namespace_ ? $statement->stmts : [$statement] as $member) {
                // A plain block is hoisted like the file around it.
                foreach ($member instanceof Block ? $member->stmts : [$member] as $declaration) {
                    if ($declaration instanceof Function_ && $declaration->namespacedName instanceof Name) {
                        $declared[$declaration->namespacedName->toLowerString()] = true;
                    }
                }
            }
        }

        return $declared;
    }
}
