<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Cohesion\OwnReference;

use PhpParser\Node;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\InterpolatedStringPart;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\InterpolatedString;
use PhpParser\Node\Scalar\String_;
use Qualimetrix\Analysis\Evidence\Cohesion\LcomMethodPopulation;
use Qualimetrix\Core\Ast\CaptureInvocation;

/**
 * The own method a node calls through an LCOM4 call edge ({@see self::callEdge()}), or names
 * without one ({@see self::referenced()}): a call through the own
 * class name or `$this::`, a dynamically named own call, an unkeyed two-element callable array
 * or `new ReflectionMethod(...)` whose first element names this object or class, or a callable
 * string `'self::m'`, `'static::m'` or `'App\Own::m'`. A string built from such a prefix, a
 * concatenation starting with the own class name, and a non-literal method name in any of
 * these forms give {@see LcomMethodPopulation::ANY_METHOD}. Over-matching only keeps helpers.
 */
final class OwnMethod
{
    public static function referenced(Node $node, string $ownClass): ?string
    {
        $pair = self::ownerAndMethod($node);
        if ($pair !== null) {
            return OwnClass::denotes($pair[0], $ownClass) ? self::methodName($pair[1]) : null;
        }

        return self::textReference($node, $ownClass);
    }

    /**
     * The callee of an LCOM4 call edge — `$this->m()`, `self::m()` or `static::m()` with a
     * literal name — and whether it is a capture nobody calls at once, which only names the method.
     *
     * @return array{string, bool}|null
     */
    public static function callEdge(Node $node): ?array
    {
        $own = match (true) {
            $node instanceof MethodCall => OwnClass::isThis($node->var),
            $node instanceof StaticCall => $node->class instanceof Name && \in_array($node->class->toLowerString(), ['self', 'static'], true),
            default => false,
        };
        if (!$own || !($node instanceof MethodCall || $node instanceof StaticCall) || !$node->name instanceof Identifier) {
            return null;
        }

        return [$node->name->toString(), !CaptureInvocation::invokes($node)];
    }

    /**
     * The owner and method of a call, an unkeyed two-element array or a two-argument
     * `new ReflectionMethod(...)`.
     *
     * @return array{Node, Node}|null
     */
    private static function ownerAndMethod(Node $node): ?array
    {
        $parts = match (true) {
            $node instanceof MethodCall => [$node->var, $node->name],
            $node instanceof StaticCall => [$node->class, $node->name],
            $node instanceof Array_ => array_map(static fn($item): ?Node => $item->key === null ? $item->value : null, $node->items),
            $node instanceof New_ && self::isNamed($node->class, ['reflectionmethod']) => array_map(static fn(Node\Arg $argument): Node => $argument->value, array_filter($node->getRawArgs(), static fn(Node $argument): bool => $argument instanceof Node\Arg)),
            default => [],
        };

        return \count($parts) === 2 && isset($parts[0], $parts[1]) ? [$parts[0], $parts[1]] : null;
    }

    /** A literal name, or {@see LcomMethodPopulation::ANY_METHOD} when the facts cannot read it. */
    private static function methodName(Node $name): string
    {
        return match (true) {
            $name instanceof Identifier => $name->toString(),
            $name instanceof String_ => $name->value,
            default => LcomMethodPopulation::ANY_METHOD,
        };
    }

    private static function textReference(Node $node, string $ownClass): ?string
    {
        $leading = self::leadingText($node, $ownClass);
        $own = '(?:self|static|' . preg_quote($ownClass, '/') . ')';
        if ($leading === null || preg_match('/^\\\\?' . $own . '::(\w*)(.*)$/is', $leading[0], $match) !== 1) {
            return null;
        }

        return $leading[1] && $match[1] !== '' && $match[2] === '' ? $match[1] : LcomMethodPopulation::ANY_METHOD;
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

    /** @param list<string> $names lower-case unqualified names */
    private static function isNamed(Node $name, array $names): bool
    {
        return $name instanceof Name && \in_array(strtolower($name->getLast()), $names, true);
    }
}
