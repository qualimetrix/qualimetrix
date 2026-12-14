<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Cohesion\OwnReference;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\MagicConst;
use PhpParser\Node\Scalar\String_;
use Qualimetrix\Core\Ast\CallTargetName;
use Qualimetrix\Core\Ast\CaptureInvocation;
use Qualimetrix\Core\Ast\CaptureMarking;
use Qualimetrix\Core\Ast\ConditionalValue;

/**
 * Whether an expression denotes the object or class $ownClass (fully qualified) that is
 * written in: `$this`, `self`, `static` or the own fully qualified name, as a name or a string, or a value naming
 * the own class, in any branch of a conditional: over-matching only keeps helpers. A short
 * name in a namespace denotes another class.
 */
final class OwnClass
{
    public static function denotes(Node $node, string $ownClass): bool
    {
        $alternatives = $node instanceof Expr ? ConditionalValue::alternatives($node) : [];
        if ($alternatives !== [] && $alternatives !== [$node]) {
            return array_any($alternatives, static fn(Expr $alternative): bool => self::denotes($alternative, $ownClass));
        }
        $resolved = $node instanceof Name ? $node->getAttribute('resolvedName') : null;

        return match (true) {
            $node instanceof Name => self::isOwnName(($resolved instanceof Name ? $resolved : $node)->toString(), $ownClass),
            $node instanceof String_ => self::isOwnName(ltrim($node->value, '\\'), $ownClass),
            default => self::isThis($node) || self::isNameValue($node, $ownClass),
        };
    }

    /**
     * `__CLASS__`, `self::class`, `static::class`, `Own::class`, `$this::class`, or a call of
     * `get_class($this)`, `get_class()` or `get_called_class()` — written directly, through the
     * pipe (`$this |> get_class(...)`) or as an immediate call (`(get_called_class(...))()`).
     */
    public static function isNameValue(Node $node, string $ownClass): bool
    {
        if ($node instanceof ClassConstFetch) {
            return $node->name instanceof Identifier && $node->name->toLowerString() === 'class' && self::denotes($node->class, $ownClass);
        }
        $consumed = CaptureMarking::consumed($node);
        if ($consumed !== []) {
            return array_any($consumed, static fn(Node $capture): bool => $capture instanceof FuncCall && self::callsClassFunction($capture));
        }

        return $node instanceof FuncCall ? self::callsClassFunction($node) : $node instanceof MagicConst\Class_;
    }

    public static function isThis(Node $node): bool
    {
        return $node instanceof Variable && $node->name === 'this';
    }

    private static function callsClassFunction(FuncCall $call): bool
    {
        $arguments = CaptureInvocation::arguments($call);

        return \in_array(CallTargetName::globalFunction($call), ['get_class', 'get_called_class'], true)
            && ($arguments === [] || ($arguments[0] ?? null) instanceof Arg && self::isThis($arguments[0]->value));
    }

    private static function isOwnName(string $name, string $ownClass): bool
    {
        return \in_array(strtolower($name), ['self', 'static', strtolower($ownClass)], true);
    }
}
