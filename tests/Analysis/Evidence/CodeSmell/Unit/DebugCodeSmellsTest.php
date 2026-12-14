<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Evidence\CodeSmell\Unit;

use PhpParser\Node\Expr\FuncCall;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\CodeSmell\Debug\DebugCodeSmells;
use Qualimetrix\Core\Ast\CaptureMarking;
use Qualimetrix\Core\Ast\NameResolution;

#[CoversClass(DebugCodeSmells::class)]
final class DebugCodeSmellsTest extends TestCase
{
    #[Test]
    public function itRecognizesOutputCallsButNotReturnModeOrDebugApis(): void
    {
        $calls = (new NodeFinder())->findInstanceOf(
            self::marked((new ParserFactory())->createForNewestSupportedVersion()->parse('<?php var_dump($x); var_export($x, true); function dump() { dd($x); }') ?? []),
            FuncCall::class,
        );
        $smells = new DebugCodeSmells();

        self::assertSame('debug_code', $smells->location($calls[0], 'file')?->type);
        self::assertNull($smells->location($calls[1], 'file'));
        self::assertSame('debug_code', $smells->location($calls[2], 'file')?->type);
    }

    #[Test]
    public function itDoesNotTreatPartialApplicationOfAnOutputFunctionAsDebugCode(): void
    {
        $calls = (new NodeFinder())->findInstanceOf(
            self::marked((new ParserFactory())->createForNewestSupportedVersion()->parse('<?php var_dump(?); print_r(?, true); dd(?, ...); var_dump($x);') ?? []),
            FuncCall::class,
        );
        $smells = new DebugCodeSmells();

        $found = [];
        foreach ($calls as $call) {
            $found[] = $smells->location($call, 'file')?->type;
        }

        self::assertSame([null, null, null, 'debug_code'], $found);
    }

    #[Test]
    public function itTreatsAnOutputCaptureCalledAtOnceAsDebugCode(): void
    {
        $calls = (new NodeFinder())->find(
            self::marked((new ParserFactory())->createForNewestSupportedVersion()->parse('<?php $x |> var_dump(?); $x |> var_dump(...); (print_r(?))($x); dd(...)($x); $x |> print_r(?, true); $x |> var_export(?, return: true); print_r(?, true)(value: $x); print_r(return: ?, value: true)(...$flags); print_r(value: $x, return: ?)(true);') ?? []),
            static fn(\PhpParser\Node $node): bool => $node instanceof FuncCall && $node->name instanceof \PhpParser\Node\Name,
        );
        $smells = new DebugCodeSmells();

        $found = [];
        foreach ($calls as $call) {
            \assert($call instanceof FuncCall);
            $found[] = $smells->location($call, 'file')?->type;
        }

        self::assertSame(['debug_code', 'debug_code', 'debug_code', 'debug_code', null, null, null, 'debug_code', null], $found);
    }

    #[Test]
    public function itTreatsAnOutputCaptureInABranchOfAConsumerAsDebugCode(): void
    {
        $calls = (new NodeFinder())->find(
            self::marked((new ParserFactory())->createForNewestSupportedVersion()->parse('<?php $x |> ($c ? var_dump(...) : strlen(...)); $x |> match ($m) { 1 => print_r(?), default => print_r(?, true) }; $x |> (strlen(...) ?: dump(...)); $f = $c ? dd(...) : null;') ?? []),
            static fn(\PhpParser\Node $node): bool => $node instanceof FuncCall && $node->name instanceof \PhpParser\Node\Name,
        );
        $smells = new DebugCodeSmells();

        $found = [];
        foreach ($calls as $call) {
            \assert($call instanceof FuncCall);
            $found[] = $smells->location($call, 'file')?->type;
        }

        // dump() never runs after a truthy capture; dd() is only kept for later.
        self::assertSame(['debug_code', null, 'debug_code', null, null, null, null], $found);
    }

    #[Test]
    public function itDetectsDebugZvalDump(): void
    {
        $calls = (new NodeFinder())->findInstanceOf(
            self::marked((new ParserFactory())->createForNewestSupportedVersion()->parse('<?php debug_zval_dump($x);') ?? []),
            FuncCall::class,
        );
        $smells = new DebugCodeSmells();

        $location = $smells->location($calls[0], 'file');

        self::assertNotNull($location);
        self::assertSame('debug_code', $location->type);
    }

    #[Test]
    public function itAppliesThePositionalReturnFlagOnlyToFunctionsThatHaveOne(): void
    {
        // var_dump(), dd() and dump() print every argument: a second `true` is one more printed value.
        $calls = (new NodeFinder())->findInstanceOf(
            self::marked((new ParserFactory())->createForNewestSupportedVersion()->parse('<?php var_dump($x, true); dd($x, true); dump($x, true); print_r($x, true); var_export($x, TRUE); print_r($x, return: true); var_export($x, false);') ?? []),
            FuncCall::class,
        );
        $smells = new DebugCodeSmells();

        $flagged = [];
        foreach ($calls as $call) {
            $flagged[] = $smells->location($call, 'file')?->extra;
        }

        self::assertSame(['var_dump', 'dd', 'dump', null, null, null, 'var_export'], $flagged);
    }

    #[Test]
    public function itAppliesTheNamedReturnFlagOnlyToFunctionsThatHaveOne(): void
    {
        $calls = (new NodeFinder())->findInstanceOf(
            self::marked((new ParserFactory())->createForNewestSupportedVersion()->parse('<?php dump($x, return: true); dd($x, return: true); var_dump($x, return: true); print_r($x, return: true);') ?? []),
            FuncCall::class,
        );
        $smells = new DebugCodeSmells();

        self::assertSame(['dump', 'dd', 'var_dump', null], array_map(
            static fn(FuncCall $call): ?string => $smells->location($call, 'file')?->extra,
            $calls,
        ));
    }

    #[Test]
    public function itDoesNotDetectDebugBacktraceBecauseItOnlyReturnsData(): void
    {
        $calls = (new NodeFinder())->findInstanceOf(
            self::marked((new ParserFactory())->createForNewestSupportedVersion()->parse('<?php debug_backtrace(); debug_print_backtrace();') ?? []),
            FuncCall::class,
        );
        $smells = new DebugCodeSmells();

        self::assertNull($smells->location($calls[0], 'file'));
        self::assertSame('debug_print_backtrace', $smells->location($calls[1], 'file')?->extra);
    }

    /**
     * The function a call invokes, not the name it is written with: an import alias or a
     * string callee names the global function, `namespace\f()`, `Foo\f()` and an import of a
     * namespaced function of the same short name name another one.
     */
    #[Test]
    public function itJudgesTheFunctionTheCallInvokes(): void
    {
        $calls = (new NodeFinder())->findInstanceOf(
            self::marked((new ParserFactory())->createForNewestSupportedVersion()->parse(<<<'PHP'
<?php
namespace App { use function var_dump as vd; use function print_r as pr;
    vd($x); $x |> vd(...); pr($x); pr($x, true); 'var_dump'($x); "\\var_dump"($x);
    namespace\var_dump($x); Foo\var_dump($x); var_dump($x); }
namespace Other { use function Lib\var_dump; var_dump($x); }
PHP) ?? []),
            FuncCall::class,
        );
        $smells = new DebugCodeSmells();

        self::assertSame(
            ['var_dump', 'var_dump', 'print_r', null, 'var_dump', 'var_dump', null, null, 'var_dump', null],
            array_map(static fn(FuncCall $call): ?string => $smells->location($call, 'file')?->extra, $calls),
        );
    }

    #[Test]
    public function itReadsATruthyLiteralReturnFlagAsReturnMode(): void
    {
        $calls = (new NodeFinder())->findInstanceOf(
            self::marked((new ParserFactory())->createForNewestSupportedVersion()->parse('<?php print_r($x, 1); print_r($x, "1"); print_r($x, 2.5); var_export($x, "yes"); print_r($x, -1); print_r($x, +2); print_r($x, -0.5); print_r($x, - -1); print_r($x, 0); print_r($x, "0"); print_r($x, ""); print_r($x, 0.0); print_r($x, false); print_r($x, -0); print_r($x, -0.0);') ?? []),
            FuncCall::class,
        );
        $smells = new DebugCodeSmells();

        self::assertSame(
            [false, false, false, false, false, false, false, false, true, true, true, true, true, true, true],
            array_map(static fn(FuncCall $call): bool => $smells->location($call, 'file') !== null, $calls),
        );
    }

    /**
     * @param array<\PhpParser\Node> $ast
     *
     * @return array<\PhpParser\Node>
     */
    private static function marked(array $ast): array
    {
        NameResolution::resolve($ast);
        CaptureMarking::mark($ast);

        return $ast;
    }
}
