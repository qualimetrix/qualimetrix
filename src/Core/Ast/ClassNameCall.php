<?php

declare(strict_types=1);

namespace Qualimetrix\Core\Ast;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\FuncCall;

/**
 * Whether a value is the class name `get_called_class()` or `get_class()` returns for the
 * calling class or for an object the caller recognises, called where it is written: directly,
 * through the pipe or as an immediate call of a capture, in any branch the call takes.
 */
final class ClassNameCall
{
    /** @param callable(Expr): bool $isObjectOfClass whether an argument holds an object of the class */
    public static function namesClass(Expr $value, callable $isObjectOfClass): bool
    {
        $consumed = CaptureMarking::consumed($value);
        $calls = $consumed !== [] ? $consumed : [$value];

        return array_any($calls, static fn(Node $call): bool => $call instanceof FuncCall && self::returnsClass($call, $isObjectOfClass));
    }

    /** @param callable(Expr): bool $isObjectOfClass */
    private static function returnsClass(FuncCall $call, callable $isObjectOfClass): bool
    {
        $arguments = CaptureInvocation::arguments($call);
        if ($arguments === null) {
            return false;
        }

        return match (CallTargetName::globalFunction($call)) {
            'get_called_class' => $arguments === [],
            'get_class' => $arguments === [] || (\count($arguments) === 1 && self::isObjectArgument($arguments[0], $isObjectOfClass)),
            default => false,
        };
    }

    /**
     * `get_class()`'s argument, by position or by its name `object`.
     *
     * @param callable(Expr): bool $isObjectOfClass
     */
    private static function isObjectArgument(Node $argument, callable $isObjectOfClass): bool
    {
        return $argument instanceof Arg && !$argument->unpack
            && ($argument->name === null || $argument->name->toLowerString() === 'object')
            && $isObjectOfClass($argument->value);
    }
}
