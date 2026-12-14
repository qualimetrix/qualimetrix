<?php

declare(strict_types=1);

namespace Qualimetrix\Core\Ast;

use PhpParser\Node;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\Variable;
use Qualimetrix\Core\Ast\VariableScope\LocalScope;
use Qualimetrix\Core\Ast\VariableScope\VariableRebinding;

/**
 * The variables of a function that hold an object of the class it is written in, given that
 * class's fully qualified name, decided from the function's own scope alone:
 *
 * - a parameter of a type admitting only that class and null ({@see OwnClass::isOwnType()}),
 *   never written to in the body;
 * - a local whose only binding is one assignment of `$this` or `new` of the own class
 *   (`$self = $this`), read anywhere in the body;
 * - a variable of the enclosing function that an arrow function sees, or a closure takes by
 *   value in its `use` list, and that the nested body neither declares as a parameter nor
 *   writes to.
 *
 * PHP lets a method read the private members of any object of its own class, so `$other->p` in
 * `equals(self $other)` uses `p`. A value reached through another variable, a property or a
 * call is value flow and stays outside the rule. The rule leans towards inclusion, since its
 * consumers only keep a member or a helper on it: an assignment counts when any branch of a
 * conditional holds an own object, and a write through a reference alias, `extract()` or
 * `$$name` is not seen.
 */
final class OwnObjectVariables
{
    /**
     * @param array<string, true> $enclosing the enclosing function's own-object variables
     *
     * @return array<string, true>
     */
    public static function of(Node\FunctionLike $function, string $ownClass, array $enclosing = []): array
    {
        $body = $function->getStmts() ?? [];
        $parameters = [];
        foreach ($function->getParams() as $parameter) {
            if ($parameter->var instanceof Variable && \is_string($parameter->var->name)) {
                $parameters[$parameter->var->name] = $parameter;
            }
        }
        $owned = array_filter($parameters, static fn(Node\Param $parameter): bool => !$parameter->variadic && !$parameter->byRef && OwnClass::isOwnType($parameter->type, $ownClass));
        $candidates = [...array_keys($owned), ...self::captured($function, $enclosing)];
        $names = array_filter($candidates, static fn(string $name): bool => !VariableRebinding::occursIn($body, $name));
        $locals = array_filter(self::locals($body, $ownClass), static fn(string $name): bool => !isset($parameters[$name]));

        return array_fill_keys([...$names, ...$locals], true);
    }

    /**
     * Locals bound once, by an assignment of an own object.
     *
     * @param array<Node> $body
     *
     * @return list<string>
     */
    private static function locals(array $body, string $ownClass): array
    {
        $names = [];
        foreach (LocalScope::nodes($body) as $node) {
            if ($node instanceof Assign && $node->var instanceof Variable && \is_string($node->var->name)
                && $node->var->name !== 'this'
                && OwnClass::holdsObject($node->expr, $ownClass)
                && VariableRebinding::count($body, $node->var->name) === 1
            ) {
                $names[] = $node->var->name;
            }
        }

        return $names;
    }

    /**
     * The enclosing variables a nested function sees by value, before its parameters shadow them.
     *
     * @param array<string, true> $enclosing
     *
     * @return list<string>
     */
    private static function captured(Node\FunctionLike $function, array $enclosing): array
    {
        $seen = match (true) {
            $function instanceof ArrowFunction => array_keys($enclosing),
            $function instanceof Closure => array_map(
                static fn(Node\ClosureUse $use): mixed => $use->byRef ? null : $use->var->name,
                $function->uses,
            ),
            default => [],
        };
        $shadowing = array_map(static fn(Node\Param $parameter): mixed => $parameter->var instanceof Variable ? $parameter->var->name : null, $function->getParams());

        return array_values(array_filter(
            $seen,
            static fn(mixed $name): bool => \is_string($name) && isset($enclosing[$name]) && !\in_array($name, $shadowing, true),
        ));
    }
}
