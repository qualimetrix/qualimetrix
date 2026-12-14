<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Evidence\CodeSmell\Unit;

use PhpParser\Node\Stmt\Foreach_;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\CodeSmell\ControlFlow\ChainOfAttempts;
use Qualimetrix\Core\Ast\CaptureInvocation;

#[CoversClass(ChainOfAttempts::class)]
final class ChainOfAttemptsTest extends TestCase
{
    /**
     * @return iterable<string, array{string, int}>
     */
    public static function provideChainAttemptShapes(): iterable
    {
        yield 'nullsafe return' => ['<?php foreach ($a as $x) { try { return $o?->parse($x); } catch (Throwable) {} }', 1];
        yield 'assigned nullsafe' => ['<?php foreach ($a as $x) { try { $r = $o?->parse($x); return $r; } catch (Throwable) {} }', 1];
        yield 'shell return' => ['<?php foreach ($a as $x) { try { return `cmd`; } catch (Throwable) {} }', 1];
        yield 'eval return' => ['<?php foreach ($a as $x) { try { return eval($x); } catch (Throwable) {} }', 1];
        yield 'deferred nullsafe' => ['<?php foreach ($a as $x) { try { return fn () => $o?->parse($x); } catch (Throwable) {} }', 0];
        yield 'deferred shell' => ['<?php foreach ($a as $x) { try { return fn () => `cmd`; } catch (Throwable) {} }', 0];
        yield 'deferred eval' => ['<?php foreach ($a as $x) { try { return fn () => eval($x); } catch (Throwable) {} }', 0];
        yield 'piped capture return' => ['<?php foreach ($a as $x) { try { return $x |> parse(...); } catch (Throwable) {} }', 1];
        yield 'piped closure return' => ['<?php foreach ($a as $x) { try { return $x |> $parse; } catch (Throwable) {} }', 1];
        yield 'capture called at once return' => ['<?php foreach ($a as $x) { try { return parse(?)($x); } catch (Throwable) {} }', 1];
        yield 'deferred capture return' => ['<?php foreach ($a as $x) { try { return parse(?); } catch (Throwable) {} }', 0];
        yield 'return ends the try' => ['<?php foreach ($a as $x) { try { return work($x); } catch (Throwable) {} }', 1];
        yield 'continue skips a fallback' => ['<?php foreach ($a as $x) { try { work($x); continue; } catch (Throwable) {} fallback($x); }', 1];
        yield 'continue with nothing to skip' => ['<?php foreach ($a as $x) { try { work($x); continue; } catch (Throwable) {} }', 0];
        yield 'comment after the try skips nothing' => ["<?php foreach (\$a as \$x) { try { work(\$x); continue; } catch (Throwable) {}\n// done\n}", 0];
        yield 'return in a branch, more work after it' => ['<?php foreach ($a as $x) { try { check($x); if (valid()) { return; } collect(); } catch (Throwable) {} }', 1];
        yield 'continue in a branch skips a fallback' => ['<?php foreach ($a as $x) { try { if ($x) { work($x); continue; } } catch (Throwable) {} fallback($x); }', 1];
        yield 'continue in a branch with nothing to skip' => ['<?php foreach ($a as $x) { try { if ($x) { work($x); continue; } other(); } catch (Throwable) {} }', 0];
        yield 'no exit at all' => ['<?php foreach ($a as $x) { try { work($x); } catch (Throwable) {} if ($ok) { work(); } }', 0];
        yield 'try nested below the loop body' => ['<?php foreach ($a as $x) { if ($x) { try { return work($x); } catch (Throwable) {} } }', 0];
        yield 'break after work ends an attempt' => ['<?php foreach ($a as $x) { try { work($x); break; } catch (Throwable) {} }', 1];
        yield 'guard before work is not an attempt' => ['<?php foreach ($a as $x) { try { if ($x === null) { continue; } work($x); } catch (Throwable) {} fallback($x); }', 0];
        yield 'deferred arrow before guard is not work' => ['<?php foreach ($a as $x) { try { $later = fn () => work($x); if ($x === null) { continue; } work($x); } catch (Throwable) {} fallback($x); }', 0];
        yield 'deferred closure before guard is not work' => ['<?php foreach ($a as $x) { try { $later = function () use ($x) { work($x); }; if ($x === null) { continue; } work($x); } catch (Throwable) {} fallback($x); }', 0];
        yield 'returned arrow creates a callback without work' => ['<?php foreach ($a as $x) { try { return fn () => work($x); } catch (Throwable) {} }', 0];
        yield 'first class function callable before guard is not work' => ['<?php foreach ($a as $x) { try { $later = work(...); if ($x === null) { continue; } work($x); } catch (Throwable) {} fallback($x); }', 0];
        yield 'first class method callable before guard is not work' => ['<?php foreach ($a as $x) { try { $later = $obj->work(...); if ($x === null) { continue; } work($x); } catch (Throwable) {} fallback($x); }', 0];
        yield 'first class static callable before guard is not work' => ['<?php foreach ($a as $x) { try { $later = Worker::work(...); if ($x === null) { continue; } work($x); } catch (Throwable) {} fallback($x); }', 0];
        yield 'partial function application alone is not an attempt' => ['<?php foreach ($a as $x) { try { $later = work(?, 1); continue; } catch (Throwable) {} fallback($x); }', 0];
        yield 'partial method application alone is not an attempt' => ['<?php foreach ($a as $x) { try { $later = $obj->work(?); continue; } catch (Throwable) {} fallback($x); }', 0];
        yield 'partial nullsafe application alone is not an attempt' => ['<?php foreach ($a as $x) { try { $later = $obj?->work(?); continue; } catch (Throwable) {} fallback($x); }', 0];
        yield 'partial static application alone is not an attempt' => ['<?php foreach ($a as $x) { try { $later = Worker::work(?, n: ?); continue; } catch (Throwable) {} fallback($x); }', 0];
        yield 'first class callable alone is not an attempt' => ['<?php foreach ($a as $x) { try { $later = work(...); continue; } catch (Throwable) {} fallback($x); }', 0];
        yield 'outer call with arrow argument is work' => ['<?php foreach ($a as $x) { try { consume(fn () => work($x)); continue; } catch (Throwable) {} fallback($x); }', 1];
        yield 'outer call with closure argument is work' => ['<?php foreach ($a as $x) { try { consume(function () use ($x) { work($x); }); continue; } catch (Throwable) {} fallback($x); }', 1];
        yield 'invoking a callback is work' => ['<?php foreach ($a as $x) { try { $later = fn () => work($x); $later(); continue; } catch (Throwable) {} fallback($x); }', 1];
        yield 'eager receiver creation remains work' => ['<?php foreach ($a as $x) { try { receiver()->work(...); continue; } catch (Throwable) {} fallback($x); }', 1];
        yield 'call in early guard still precedes later work' => ['<?php foreach ($a as $x) { try { if (!supports($x)) { continue; } work($x); } catch (Throwable) {} fallback($x); }', 0];
        yield 'early guard return does not excuse catch' => ['<?php foreach ($a as $x) { try { if (!$x) { return; } work($x); } catch (Throwable) {} }', 0];
        yield 'last condition computes work before continue' => ['<?php foreach ($a as $x) { try { if (work($x)) { continue; } } catch (Throwable) {} fallback($x); }', 1];
        yield 'last condition computes work before return' => ['<?php foreach ($a as $x) { try { if (work($x)) { return; } } catch (Throwable) {} }', 1];
        yield 'prepared value guard before work is not an attempt' => ['<?php foreach ($a as $x) { try { $y = prepare($x); if ($y === null) { continue; } work($y); } catch (Throwable) {} fallback($x); }', 0];
        yield 'comment after the guard continue is not a statement' => ['<?php foreach ($a as $x) { try { $y = prepare($x); if ($y === null) { continue; // why
 } work($y); } catch (Throwable) {} fallback($x); }', 0];
        yield 'break can mean a prepared value was found' => ['<?php foreach ($a as $x) { try { $y = prepare($x); if ($y === null) { break; } work($y); } catch (Throwable) {} fallback($x); }', 1];
        yield 'extra statements retain the attempt exemption' => ['<?php foreach ($a as $x) { try { $y = prepare($x); if ($y === null) { $later = static function () { return; }; continue; } work($y); } catch (Throwable) {} fallback($x); }', 1];
        yield 'nested final work condition restores a continue attempt after an outer guard' => ['<?php foreach ($a as $x) { try { prepare($x); if ($x) { if (work($x)) { continue; } } other(); } catch (Throwable) {} fallback($x); }', 1];
        yield 'nested final work condition restores a break attempt after an outer guard' => ['<?php foreach ($a as $x) { try { prepare($x); if ($x) { if (work($x)) { break; } } other(); } catch (Throwable) {} fallback($x); }', 1];
        yield 'connectFirst break after valid connection remains an attempt' => ['<?php foreach ($drivers as $driver) { try { $conn = $driver->connect(); if ($conn->isValid()) { break; } $conn->close(); } catch (Throwable) {} }', 1];
        yield 'resolveFirst assignment and break remain an attempt' => ['<?php foreach ($resolvers as $r) { try { $v = $r->resolve($x); if ($v !== null) { $found = $v; break; } miss($r); } catch (Throwable) {} }', 1];
        yield 'resolveFirst assignment and continue remain an attempt' => ['<?php foreach ($resolvers as $r) { try { $v = $r->resolve($x); if ($v !== null) { $found = $v; continue; } miss($r); } catch (Throwable) {} fallback($r); }', 1];
        yield 'prepared value branch ends an attempt when it skips the fallback' => ['<?php foreach ($a as $x) { try { $y = prepare($x); if ($y !== null) { continue; } } catch (Throwable) {} fallback($x); }', 1];
    }

    #[Test]
    #[DataProvider('provideChainAttemptShapes')]
    public function itRecognizesOnlyTheChainAttemptShape(string $code, int $expected): void
    {
        self::assertCount($expected, (new ChainOfAttempts())->attempts($this->firstForeach($code)));
    }

    private function firstForeach(string $code): Foreach_
    {
        $loop = (new NodeFinder())->findFirstInstanceOf(self::marked((new ParserFactory())->createForNewestSupportedVersion()->parse($code) ?? []), Foreach_::class);
        self::assertInstanceOf(Foreach_::class, $loop);

        return $loop;
    }

    /**
     * @param array<\PhpParser\Node> $ast
     *
     * @return array<\PhpParser\Node>
     */
    private static function marked(array $ast): array
    {
        CaptureInvocation::mark($ast);

        return $ast;
    }
}
