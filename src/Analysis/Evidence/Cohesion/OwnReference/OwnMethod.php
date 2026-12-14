<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Cohesion\OwnReference;

use PhpParser\Node;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\InterpolatedStringPart;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\InterpolatedString;
use PhpParser\Node\Scalar\String_;
use Qualimetrix\Core\Ast\CallTargetName;
use Qualimetrix\Core\Ast\CaptureInvocation;

/**
 * The own method a node calls through an LCOM4 call edge ({@see self::callEdge()}), or names
 * without one ({@see self::referenced()}): a call through the own
 * class name or `$this::`, a dynamically named own call, a callable array keyed 0 and 1
 * or `new ReflectionMethod(...)` whose first element names this object or class, or a callable
 * string `'self::m'`, `'static::m'` or `'App\Own::m'`. A string built from such a prefix, a
 * concatenation starting with the own class name, and a non-literal method name in any of
 * these forms give {@see self::UNNAMED}. Over-matching only keeps helpers.
 */
final class OwnMethod
{
    /** An own method the reference names only dynamically: no method is named ''. */
    public const string UNNAMED = '';

    public static function referenced(Node $node, string $ownClass): ?string
    {
        $pair = self::ownerAndMethod($node);
        if ($pair !== null) {
            return OwnClass::denotes($pair[0], $ownClass) ? self::methodName($pair[1]) : null;
        }

        return self::textReference($node, $ownClass);
    }

    /**
     * The callee of an LCOM4 call edge — `$this->m()`, `$this?->m()`, `self::m()` or
     * `static::m()` with a literal name, `$this->{'m'}()` included — and whether it is a
     * capture nobody calls at once, which only names the method.
     *
     * @return array{string, bool}|null
     */
    public static function callEdge(Node $node): ?array
    {
        $call = self::ownCall($node);
        $name = $call === null ? null : CallTargetName::literalMember($call->name);

        return $call === null || $name === null ? null : [$name, !CaptureInvocation::invokes($call)];
    }

    private static function ownCall(Node $node): MethodCall|NullsafeMethodCall|StaticCall|null
    {
        $own = match (true) {
            $node instanceof MethodCall, $node instanceof NullsafeMethodCall => OwnClass::isThis($node->var),
            $node instanceof StaticCall => $node->class instanceof Name && \in_array($node->class->toLowerString(), ['self', 'static'], true),
            default => false,
        };

        return $own && ($node instanceof MethodCall || $node instanceof NullsafeMethodCall || $node instanceof StaticCall) ? $node : null;
    }

    /**
     * The owner and method of a call, a callable array or a two-argument
     * `new ReflectionMethod(...)`.
     *
     * @return array{Node, Node}|null
     */
    private static function ownerAndMethod(Node $node): ?array
    {
        return match (true) {
            $node instanceof MethodCall, $node instanceof NullsafeMethodCall => [$node->var, $node->name],
            $node instanceof StaticCall => [$node->class, $node->name],
            default => CallablePair::of($node),
        };
    }

    /** A literal name, or {@see self::UNNAMED} when the facts cannot read it. */
    private static function methodName(Node $name): string
    {
        return CallTargetName::literalMember($name) ?? self::UNNAMED;
    }

    private static function textReference(Node $node, string $ownClass): ?string
    {
        $leading = self::leadingText($node, $ownClass);
        $own = '(?:self|static|' . preg_quote($ownClass, '/') . ')';
        if ($leading === null || preg_match('/^\\\\?' . $own . '::(\w*)(.*)$/is', $leading[0], $match) !== 1) {
            return null;
        }

        return $leading[1] && $match[1] !== '' && $match[2] === '' ? $match[1] : self::UNNAMED;
    }

    /**
     * The literal text a string expression starts with, and whether that is all of it. A
     * concatenation starting with the own class name reads as `self::`.
     *
     * @return array{string, bool}|null
     */
    private static function leadingText(Node $node, string $ownClass): ?array
    {
        $first = $node instanceof InterpolatedString ? ($node->parts[0] ?? null) : null;

        return match (true) {
            $node instanceof String_ => [$node->value, true],
            $first instanceof InterpolatedStringPart => [$first->value, false],
            $node instanceof Concat && OwnClass::isNameValue($node->left, $ownClass) => ['self::', false],
            default => null,
        };
    }
}
