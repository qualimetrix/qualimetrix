<?php

declare(strict_types=1);

namespace Qualimetrix\Core\Ast;

use LogicException;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\ArgPlaceholder;
use PhpParser\Node\Expr\BinaryOp\Pipe;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\VariadicPlaceholder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;

/**
 * Whether a call runs its target where it is written, and with which arguments.
 *
 * A first-class callable (`f(...)`) or a partial application (`f(?, 1)`)
 * creates a closure and calls nothing, unless the closure is called at once:
 * as the right side of the pipe operator (`$x |> f(?, 1)` runs `f($x, 1)`) or
 * by an immediate call (`(f(?, 1))($x)`). Such a capture is an invocation
 * whose placeholders take the supplied arguments, as PHP 8.6 binds them:
 * positional ones fill the `?` in order (a named `?` keeps its name), the rest
 * go to the `...` position or are discarded, named ones follow. Too few
 * arguments for the `?` throw before the target runs, so that capture is not
 * an invocation.
 *
 * Where a `?` is filled by a named or an unpacked argument, which `?` takes it
 * depends on the target's signature. That `?` stays in the arguments as an
 * {@see ArgPlaceholder}, so every bound argument keeps its position.
 *
 * Only a capture that is itself the pipe's right side or the called name is
 * consumed: `$x |> ($c ? f(...) : g(...))` calls a capture through a ternary
 * and leaves both unconsumed. A capture called with more arguments than an
 * internal function accepts, or with a name the target lacks, throws at run
 * time and still counts as an invocation.
 */
final class CaptureInvocation
{
    private const ATTRIBUTE = 'qmxCaptureInvocation';

    /**
     * Records for every capture in $ast whether it is called at once. Run it
     * once per AST, after parsing and before any reader of {@see arguments()}.
     *
     * @param array<Node> $ast
     */
    public static function mark(array $ast): void
    {
        $traverser = new NodeTraverser(new class extends NodeVisitorAbstract {
            public function enterNode(Node $node): null
            {
                CaptureInvocation::markNode($node);

                return null;
            }
        });
        $traverser->traverse($ast);
    }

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
        if (!self::isCapture($call)) {
            return array_values(array_filter($call->getRawArgs(), static fn(Node $arg): bool => $arg instanceof Arg));
        }

        $arguments = $call->getAttribute(self::ATTRIBUTE);
        if ($arguments === null) {
            throw new LogicException('No capture invocation: CaptureInvocation::mark() did not run over this AST');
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

    /** @phpstan-assert-if-true FuncCall|MethodCall|NullsafeMethodCall|StaticCall $node */
    public static function isCapture(Node $node): bool
    {
        return ($node instanceof FuncCall || $node instanceof MethodCall || $node instanceof NullsafeMethodCall || $node instanceof StaticCall)
            && $node->isPartialFunctionApplication();
    }

    /**
     * The capture $node calls at once, as its pipe's right side or its called
     * name, whether or not that call reaches the capture's target.
     *
     * @phpstan-return FuncCall|MethodCall|NullsafeMethodCall|StaticCall|null
     */
    public static function consumed(Node $node): ?CallLike
    {
        $callee = match (true) {
            $node instanceof Pipe => $node->right,
            $node instanceof FuncCall => $node->name,
            default => null,
        };

        return $callee !== null && self::isCapture($callee) ? $callee : null;
    }

    /**
     * @internal one step of {@see mark()}: the traverser enters a consumer
     * before the capture it calls, so the capture is marked before it is read
     */
    public static function markNode(Node $node): void
    {
        if (self::isCapture($node) && !$node->hasAttribute(self::ATTRIBUTE)) {
            $node->setAttribute(self::ATTRIBUTE, false);
        }
        $capture = self::consumed($node);
        if ($capture === null) {
            return;
        }
        $supplied = match (true) {
            $node instanceof Pipe => [new Arg($node->left, attributes: $node->left->getAttributes())],
            $node instanceof FuncCall => self::arguments($node),
            default => null,
        };
        $capture->setAttribute(self::ATTRIBUTE, $supplied === null ? false : (self::fill($capture, $supplied) ?? false));
    }

    /**
     * @param list<Arg|ArgPlaceholder> $supplied
     *
     * @return list<Arg|ArgPlaceholder>|null
     */
    private static function fill(CallLike $capture, array $supplied): ?array
    {
        $supplied = array_filter($supplied, static fn(Node $arg): bool => $arg instanceof Arg);
        $positional = array_values(array_filter($supplied, static fn(Arg $arg): bool => $arg->name === null));
        $named = array_values(array_filter($supplied, static fn(Arg $arg): bool => $arg->name !== null));
        $arguments = [];
        $spread = false;
        foreach ($capture->getRawArgs() as $raw) {
            if ($raw instanceof Arg) {
                $arguments[] = $raw;
            } elseif ($raw instanceof VariadicPlaceholder) {
                array_push($arguments, ...$positional);
                $positional = [];
            } elseif ($raw instanceof ArgPlaceholder) {
                $next = $spread ? null : array_shift($positional);
                if ($next === null && !$spread && $named === []) {
                    return null;
                }
                $spread = $spread || $next?->unpack === true;
                if ($next !== null && $next->unpack && $raw->name !== null) {
                    // An unpacked argument may not reach a named `?`: keep both.
                    array_push($arguments, $next, $raw);
                    continue;
                }
                $arguments[] = match (true) {
                    $next === null => $raw,
                    $raw->name === null || $next->unpack => $next,
                    default => new Arg($next->value, $next->byRef, false, $next->getAttributes(), $raw->name),
                };
            }
        }

        // Past an unpacked argument the positions are unknown, so a later
        // argument may still reach a `?`; it is kept rather than discarded.
        return [...$arguments, ...($spread ? $positional : []), ...$named];
    }
}
