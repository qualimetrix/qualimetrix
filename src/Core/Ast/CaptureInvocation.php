<?php

declare(strict_types=1);

namespace Qualimetrix\Core\Ast;

use LogicException;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\ArgPlaceholder;
use PhpParser\Node\Expr\CallLike;

/**
 * Whether a call runs its target where it is written, and with which arguments.
 *
 * A first-class callable (`f(...)`) or a partial application (`f(?, 1)`)
 * creates a closure and calls nothing, unless the pipe operator or an
 * immediate call runs it at once; {@see CaptureMarking} records which, and
 * how the supplied arguments fill the placeholders.
 */
final class CaptureInvocation
{
    private const ATTRIBUTE = 'qmxCaptureInvocation';

    /**
     * The arguments the target receives where $call is written: its own for an
     * ordinary call, the filled placeholders for a capture called at once (a
     * placeholder whose argument cannot be placed stays), and null for a
     * capture nobody calls here.
     *
     * @return list<Arg|ArgPlaceholder>|null
     */
    public static function arguments(CallLike $call): ?array
    {
        if (!$call->isPartialFunctionApplication()) {
            return array_values(array_filter($call->getRawArgs(), static fn(Node $arg): bool => $arg instanceof Arg));
        }

        $arguments = $call->getAttribute(self::ATTRIBUTE);
        if ($arguments === null) {
            throw new LogicException('No capture invocation: CaptureMarking::mark() did not run over this AST');
        }

        return \is_array($arguments)
            ? array_values(array_filter($arguments, static fn(mixed $argument): bool => $argument instanceof Arg || $argument instanceof ArgPlaceholder))
            : null;
    }

    /** Whether $call runs its target where it is written. */
    public static function invokes(CallLike $call): bool
    {
        return self::arguments($call) !== null;
    }

    /**
     * A call with a `?` or `...` placeholder.
     *
     * @phpstan-assert-if-true CallLike $node
     */
    public static function isCapture(Node $node): bool
    {
        return $node instanceof CallLike && $node->isPartialFunctionApplication();
    }

    /**
     * @internal written by {@see CaptureMarking} only
     *
     * @param list<Arg|ArgPlaceholder>|null $arguments null for a capture nobody calls here
     */
    public static function record(CallLike $capture, ?array $arguments): void
    {
        $capture->setAttribute(self::ATTRIBUTE, $arguments ?? false);
    }

    /** @internal written by {@see CaptureMarking} only: a capture no consumer recorded is called nowhere */
    public static function recordUncalled(CallLike $capture): void
    {
        if (!$capture->hasAttribute(self::ATTRIBUTE)) {
            self::record($capture, null);
        }
    }
}
