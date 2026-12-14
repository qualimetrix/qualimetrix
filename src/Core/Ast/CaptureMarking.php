<?php

declare(strict_types=1);

namespace Qualimetrix\Core\Ast;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\ArgPlaceholder;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp\Pipe;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\VariadicPlaceholder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;

/**
 * Records for every capture in an AST whether it is called at once, for
 * {@see CaptureInvocation} to answer.
 *
 * A capture is called at once as the right side of the pipe operator
 * (`$x |> f(?, 1)` runs `f($x, 1)`) or as the called name (`(f(?, 1))($x)`).
 * Its placeholders take the supplied arguments as PHP 8.6 binds them:
 * positional ones fill the `?` in order (a named `?` keeps its name), the rest
 * go to the `...` position or are discarded, named ones follow. Too few
 * arguments for the `?` throw before the target runs, so that capture is not
 * an invocation.
 *
 * Where a `?` is filled by a named or an unpacked argument, which `?` takes it
 * depends on the target's signature. That `?` stays in the arguments as an
 * {@see ArgPlaceholder}, so every bound argument keeps its position. Past an
 * unpacked argument the positions are unknown: later arguments fill the next
 * `?` or are kept, never discarded.
 *
 * A capture the pipe's right side or the called name may evaluate to is
 * consumed too ({@see ConditionalValue}): `$x |> ($c ? f(...) : g(...))` runs
 * f or g, as `$c ? f($x) : g($x)` does, so each is invoked in its branch. A
 * capture called with more arguments than an internal function accepts, or
 * with a name the target lacks, throws at run time and still counts as an
 * invocation.
 */
final class CaptureMarking
{
    /**
     * Run once per AST, after parsing and before any reader of
     * {@see CaptureInvocation::arguments()}.
     *
     * @param array<Node> $ast
     */
    public static function mark(array $ast): void
    {
        $traverser = new NodeTraverser(new class extends NodeVisitorAbstract {
            public function enterNode(Node $node): null
            {
                CaptureMarking::markNode($node);

                return null;
            }
        });
        $traverser->traverse($ast);
    }

    /**
     * The captures $node may call at once, as its pipe's right side or its
     * called name, directly or through a branch, whether or not that call
     * reaches a capture's target.
     *
     * @return list<CallLike>
     */
    public static function consumed(Node $node): array
    {
        $callee = self::callee($node);

        return $callee === null ? [] : array_values(array_filter(
            ConditionalValue::alternatives($callee),
            CaptureInvocation::isCapture(...),
        ));
    }

    /** What $node calls at once: its pipe's right side or its called name; null for any other node. */
    public static function callee(Node $node): ?Expr
    {
        return match (true) {
            $node instanceof Pipe => $node->right,
            $node instanceof FuncCall && $node->name instanceof Expr => $node->name,
            default => null,
        };
    }

    /**
     * @internal one step of {@see mark()}: the traverser enters a consumer
     * before the capture it calls, so the capture is marked before it is read
     */
    public static function markNode(Node $node): void
    {
        if (CaptureInvocation::isCapture($node)) {
            CaptureInvocation::recordUncalled($node);
        }
        $captures = self::consumed($node);
        if ($captures === []) {
            return;
        }
        $supplied = match (true) {
            $node instanceof Pipe => [new Arg($node->left, attributes: $node->left->getAttributes())],
            $node instanceof CallLike => CaptureInvocation::arguments($node),
            default => null,
        };
        foreach ($captures as $capture) {
            CaptureInvocation::record($capture, $supplied === null ? null : self::fill($capture, $supplied));
        }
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
        // Arguments whose `?` cannot be told from the call alone.
        $unplaced = array_values(array_filter($supplied, static fn(Arg $arg): bool => $arg->unpack || $arg->name !== null));
        $arguments = [];
        foreach ($capture->getRawArgs() as $raw) {
            $bound = match (true) {
                $raw instanceof Arg => [$raw],
                $raw instanceof VariadicPlaceholder => self::takeAll($positional),
                $raw instanceof ArgPlaceholder => self::bind($raw, $positional, $unplaced),
                default => [],
            };
            if ($bound === null) {
                return null;
            }
            array_push($arguments, ...$bound);
        }
        $unpacked = \count($unplaced) > \count($named);

        return [...$arguments, ...($unpacked ? $positional : []), ...$named];
    }

    /**
     * What one `?` receives; null when no argument is left for it and none
     * can arrive by name or through an unpacked one.
     *
     * @param list<Arg> $positional
     * @param list<Arg> $unplaced
     *
     * @return list<Arg|ArgPlaceholder>|null
     */
    private static function bind(ArgPlaceholder $placeholder, array &$positional, array $unplaced): ?array
    {
        $next = array_shift($positional);
        if ($next === null) {
            return $unplaced !== [] ? [$placeholder] : null;
        }
        if ($next->unpack) {
            // An unpacked argument may not reach a named `?`: keep both.
            return $placeholder->name === null ? [$next] : [$next, $placeholder];
        }

        return [$placeholder->name === null ? $next : new Arg($next->value, $next->byRef, false, $next->getAttributes(), $placeholder->name)];
    }

    /**
     * @param list<Arg> $positional
     *
     * @return list<Arg>
     */
    private static function takeAll(array &$positional): array
    {
        $all = $positional;
        $positional = [];

        return $all;
    }
}
