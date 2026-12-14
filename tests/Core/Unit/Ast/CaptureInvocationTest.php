<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Core\Unit\Ast;

use LogicException;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Core\Ast\CaptureInvocation;
use Qualimetrix\Core\Ast\CaptureMarking;

#[CoversClass(CaptureInvocation::class)]
#[CoversClass(CaptureMarking::class)]
final class CaptureInvocationTest extends TestCase
{
    /**
     * The call named `t` in the source, and what `t` receives where it is
     * written: `t(<arguments>)`, or null for a closure nobody calls there.
     * Rows mirror PHP 8.6's own answers for the same calls.
     *
     * @return iterable<string, array{string, ?string}>
     */
    public static function calls(): iterable
    {
        yield 'ordinary call' => ['t($a, 1);', 't($a, 1)'];
        yield 'first-class callable' => ['$f = t(...);', null];
        yield 'partial application' => ['$f = t(?, 1);', null];
        yield 'piped first-class callable' => ['$x |> t(...);', 't($x)'];
        yield 'piped partial application' => ['$x |> t(?, 1);', 't($x, 1)'];
        yield 'piped into a later placeholder' => ['$x |> t(1, ?);', 't(1, $x)'];
        yield 'piped into a named placeholder' => ['$x |> t(b: ?, a: 1);', 't(b: $x, a: 1)'];
        yield 'piped method capture' => ['$x |> $o->t(?);', 't($x)'];
        yield 'piped nullsafe method capture' => ['$x |> $o?->t(?);', 't($x)'];
        yield 'piped static capture' => ['$x |> C::t(...);', 't($x)'];
        yield 'immediately called first-class callable' => ['t(...)($a, $b);', 't($a, $b)'];
        yield 'immediately called partial application' => ['t(?, 1)($a);', 't($a, 1)'];
        yield 'placeholders in order' => ['t(?, ?)($a, $b);', 't($a, $b)'];
        yield 'named placeholders keep their names' => ['t(c: ?, a: ?)($c, $a);', 't(c: $c, a: $a)'];
        yield 'surplus to the variadic position' => ['t(?, 1, ...)($a, $b, $c);', 't($a, 1, $b, $c)'];
        yield 'surplus discarded without a variadic placeholder' => ['t(?, 1)($a, $b);', 't($a, 1)'];
        yield 'named arguments follow' => ['t(?, ...)($a, c: $c);', 't($a, c: $c)'];
        yield 'unpacked argument keeps later placeholders' => ['t(?, ?, 1)(...$all);', 't(...$all, ?, 1)'];
        yield 'unpacked argument keeps the named placeholder it may fill' => ['t(return: ?, value: 1)(...$all);', 't(...$all, return: ?, value: 1)'];
        yield 'arguments after an unpacked one fill no fewer placeholders' => ['t(?)(...$none, ...$all);', 't(...$none, ...$all)'];
        yield 'arguments after an unpacked one are kept' => ['t(?, ?)(...$none, ...$all);', 't(...$none, ...$all)'];
        yield 'named argument keeps the placeholder it may fill' => ['t(?, 2)(a: $a);', 't(?, 2, a: $a)'];
        yield 'named argument after positional ones' => ['t(?, ?, 3)($a, b: $b);', 't($a, ?, 3, b: $b)'];
        yield 'immediately called pipe consumer' => ['$x |> (t(?))(?);', 't($x)'];
        yield 'too few arguments throw before the target runs' => ['t(?, ?)($a);', null];
        yield 'piped into two placeholders throws' => ['$x |> t(?, ?);', null];
        yield 'consumed by a capture nobody calls' => ['$f = t(?)(?);', null];
        yield 'consumed by a capture that is called' => ['$x |> t(?)(?);', 't($x)'];
        yield 'ternary branch of a pipe consumer' => ['$x |> ($c ? t(...) : g(...));', 't($x)'];
        yield 'else branch of a pipe consumer' => ['$x |> ($c ? g(...) : t(?, 1));', 't($x, 1)'];
        yield 'nested ternary branch' => ['$x |> ($c ? g(...) : ($d ? t(...) : h(...)));', 't($x)'];
        yield 'match arm of a pipe consumer' => ['$x |> match ($c) { 1 => g(...), default => t(...) };', 't($x)'];
        yield 'branch of an immediately called ternary' => ['($c ? t(?, 2) : g(...))($a);', 't($a, 2)'];
        yield 'branch with too few arguments' => ['$x |> ($c ? t(?, ?) : g(...));', null];
        yield 'short ternary: a capture on the left always runs' => ['$x |> (t(...) ?: g(...));', 't($x)'];
        yield 'short ternary: the right never runs after a capture' => ['$x |> (g(...) ?: t(...));', null];
        yield 'short ternary: the right runs after a value' => ['$x |> ($cb ?: t(...));', 't($x)'];
        yield 'coalesce: the right never runs after a capture' => ['$x |> (g(...) ?? t(...));', null];
        yield 'coalesce: the right never runs after a conditional capture' => ['$x |> (($c ? g(...) : h(...)) ?? t(...));', null];
        yield 'coalesce: the right never runs after a closure' => ['$x |> ((fn($v) => $v) ?? t(...));', null];
        yield 'coalesce: the right runs after a value' => ['$x |> ($cb ?? t(...));', 't($x)'];
        yield 'coalescing assignment' => ['$x |> ($cb ??= t(...));', 't($x)'];
        yield 'assigned capture' => ['$x |> ($f = t(...));', 't($x)'];
        yield 'cloned capture' => ['$x |> (clone t(...));', 't($x)'];
        yield 'outer capture of a ternary stays uncalled' => ['$f = ($c ? t(...) : g(...))(...);', null];
        yield 'chained ternary stage' => ['$x |> ($c ? t(...) : g(...)) |> h(...);', 't($x)'];
        yield 'ternary kept for later' => ['$f = $c ? t(...) : g(...);', null];
        yield 'chain: the first stage' => ['$x |> t(?) |> g(...);', 't($x)'];
        yield 'chain: the last stage' => ['$x |> g(?) |> t(...);', 't($x |> g(?))'];
        yield 'nested in a piped value' => ['t(...) |> g(...);', null];
        yield 'nested in a supplied argument' => ['g(...)(t(...));', null];
    }

    #[Test]
    #[DataProvider('calls')]
    public function itReadsWhatTheTargetReceivesWhereTheCallIsWritten(string $source, ?string $expected): void
    {
        $call = $this->call($source);

        $arguments = CaptureInvocation::arguments($call);

        self::assertSame($expected, $arguments === null ? null : (new Standard())->prettyPrintExpr(new FuncCall(new Name('t'), $arguments)));
        self::assertSame($expected !== null, CaptureInvocation::invokes($call));
    }

    #[Test]
    public function itRefusesACaptureFromAnUnmarkedAst(): void
    {
        $ast = (new ParserFactory())->createForNewestSupportedVersion()->parse('<?php $x |> t(?);') ?? [];
        $call = (new NodeFinder())->findFirstInstanceOf($ast, FuncCall::class);
        self::assertInstanceOf(FuncCall::class, $call);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('CaptureMarking::mark() did not run');

        CaptureInvocation::arguments($call);
    }

    private function call(string $source): CallLike
    {
        $ast = (new ParserFactory())->createForNewestSupportedVersion()->parse('<?php ' . $source) ?? [];
        CaptureMarking::mark($ast);
        $call = (new NodeFinder())->findFirst($ast, static fn($node): bool => match (true) {
            $node instanceof FuncCall => $node->name instanceof Name && $node->name->toString() === 't',
            $node instanceof MethodCall, $node instanceof StaticCall, $node instanceof \PhpParser\Node\Expr\NullsafeMethodCall => $node->name instanceof Identifier && $node->name->toString() === 't',
            default => false,
        });
        self::assertInstanceOf(CallLike::class, $call);

        return $call;
    }
}
