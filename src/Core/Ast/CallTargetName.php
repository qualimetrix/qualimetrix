<?php

declare(strict_types=1);

namespace Qualimetrix\Core\Ast;

use LogicException;
use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;

/**
 * Which function or member a call names, as PHP resolves it rather than as it
 * is written.
 *
 * An imported alias, a qualified or a namespace-relative name call the
 * function they resolve to; an unqualified name inside a namespace without an
 * import calls the namespaced function when one is defined and the global one
 * otherwise. A namespaced function the file declares at its top level is
 * defined ({@see NameResolution}); any other is answered as the global one,
 * since its declaration in another file is not seen. A string literal callee
 * (`'var_dump'($x)`) is fully qualified. Function answers are lower-case,
 * without a leading backslash, because function names are case-insensitive.
 * A member name written as a string literal (`$this->{'m'}()`) names that
 * member.
 */
final class CallTargetName
{
    private const string NAME_PATTERN = '/^\\\\?[a-z_\x80-\xff][a-z0-9_\x80-\xff]*(?:\\\\[a-z_\x80-\xff][a-z0-9_\x80-\xff]*)*$/i';

    /** The global function $call invokes; null for a namespaced function or a callee that is not a literal name. */
    public static function globalFunction(FuncCall $call): ?string
    {
        if ($call->name instanceof Name && $call->name->getAttribute('namespacedName') instanceof Name && !$call->name->hasAttribute('resolvedName')) {
            return $call->name->toLowerString();
        }
        $qualified = self::qualifiedFunction($call);

        return $qualified === null || str_contains($qualified, '\\') ? null : $qualified;
    }

    /**
     * The fully qualified function $call invokes, the namespaced one first for
     * an unqualified name falling back to the global one; null for a callee
     * that is not a literal name.
     */
    public static function qualifiedFunction(FuncCall $call): ?string
    {
        $name = $call->name;
        if ($name instanceof String_) {
            return preg_match(self::NAME_PATTERN, $name->value) === 1 ? strtolower(ltrim($name->value, '\\')) : null;
        }
        if (!$name instanceof Name) {
            return null;
        }
        $resolved = $name->getAttribute('resolvedName') ?? $name->getAttribute('namespacedName');
        if (!$resolved instanceof Name) {
            throw new LogicException('No resolvedName or namespacedName: NameResolution::resolve() did not run over this AST');
        }

        return $resolved->toLowerString();
    }

    /** The member a literal name, also written as `{'m'}`, names; null for a computed one. */
    public static function literalMember(Node $name): ?string
    {
        $spelling = self::literalMemberSpelling($name);

        return $spelling === '' ? null : $spelling;
    }

    /** A literal property can have an empty name. Only a computed name lacks a spelling. */
    public static function literalMemberSpelling(Node $name): ?string
    {
        return match (true) {
            $name instanceof Identifier => $name->toString(),
            $name instanceof String_ => $name->value,
            default => null,
        };
    }
}
