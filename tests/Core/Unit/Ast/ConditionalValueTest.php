<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Core\Unit\Ast;

use PhpParser\Node\Expr;
use PhpParser\Node\Stmt\Expression;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Core\Ast\CaptureMarking;
use Qualimetrix\Core\Ast\ConditionalValue;
use Qualimetrix\Core\Ast\NameResolution;

#[CoversClass(ConditionalValue::class)]
final class ConditionalValueTest extends TestCase
{
    /**
     * @param list<string> $expected
     */
    #[Test]
    #[DataProvider('provideAlternatives')]
    public function itAnswersTheValuesAnExpressionMayTake(string $expression, array $expected): void
    {
        $ast = (new ParserFactory())->createForNewestSupportedVersion()->parse("<?php {$expression};") ?? [];
        NameResolution::resolve($ast);
        CaptureMarking::mark($ast);
        $statement = $ast[0] ?? null;
        self::assertInstanceOf(Expression::class, $statement);

        self::assertSame($expected, array_map(
            static fn(Expr $alternative): string => (new Standard())->prettyPrintExpr($alternative),
            ConditionalValue::alternatives($statement->expr),
        ));
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function provideAlternatives(): iterable
    {
        yield 'ternary' => ['$c ? $a : $b', ['$a', '$b']];
        yield 'a capture is truthy' => ['f(...) ?: $b', ['f(...)']];
        yield 'a closure is truthy' => ['(fn() => 1) ?: $b', ['fn() => 1']];
        // `new SimpleXMLElement('<a/>')` is falsy: an object is not truthy by being one.
        yield 'a new object may be falsy' => ['new \SimpleXMLElement(\'<a/>\') ?: $b', ['new \SimpleXMLElement(\'<a/>\')', '$b']];
        yield 'a new object is never null' => ['new Foo() ?? $b', ['new Foo()']];
        yield 'a capture is never null' => ['f(...) ?? $b', ['f(...)']];
        yield 'a variable may be null' => ['$a ?? $b', ['$a', '$b']];
    }
}
