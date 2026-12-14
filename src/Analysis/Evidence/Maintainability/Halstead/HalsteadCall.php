<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Maintainability\Halstead;

use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use Qualimetrix\Core\Ast\CallTargetName;
use Qualimetrix\Core\Ast\CaptureInvocation;

/**
 * The Halstead operator and operand a function or method call contributes.
 *
 * A first-class callable or a partial application has its own operator and
 * names its target as an operand only when the pipe or an immediate call,
 * whose own operator is the call, consumes it at once. PHP 8.5 clone-with
 * (`clone($o, [...])`) parses as a call of `clone` and is the `clone`
 * operator, not a target function operand; `namespace\clone()` calls another
 * function.
 */
final class HalsteadCall
{
    public static function operator(Node $node): ?string
    {
        return match (true) {
            $node instanceof FuncCall => self::functionOperator($node),
            $node instanceof MethodCall => $node->isPartialFunctionApplication() ? 'callable_method' : '->',
            $node instanceof NullsafeMethodCall => $node->isPartialFunctionApplication() ? 'callable_method' : '?->',
            $node instanceof StaticCall => $node->isPartialFunctionApplication() ? 'callable_static_method' : '::',
            default => null,
        };
    }

    public static function operand(Node $node): ?string
    {
        return match (true) {
            $node instanceof MethodCall, $node instanceof NullsafeMethodCall, $node instanceof StaticCall => self::methodOperand($node),
            $node instanceof FuncCall => self::functionOperand($node),
            default => null,
        };
    }

    private static function functionOperator(FuncCall $call): string
    {
        if (self::isCloneWith($call)) {
            return 'clone';
        }

        return $call->isPartialFunctionApplication() ? 'callable_function' : 'call';
    }

    private static function methodOperand(MethodCall|NullsafeMethodCall|StaticCall $call): ?string
    {
        if (!$call->name instanceof Identifier || !CaptureInvocation::invokes($call)) {
            return null;
        }

        return 'method:' . $call->name->toString();
    }

    private static function functionOperand(FuncCall $call): ?string
    {
        if (!$call->name instanceof Name || self::isCloneWith($call) || !CaptureInvocation::invokes($call)) {
            return null;
        }

        return 'func:' . (CallTargetName::globalFunction($call) ?? CallTargetName::qualifiedFunction($call));
    }

    private static function isCloneWith(FuncCall $call): bool
    {
        return $call->name instanceof Name && CallTargetName::globalFunction($call) === 'clone';
    }
}
