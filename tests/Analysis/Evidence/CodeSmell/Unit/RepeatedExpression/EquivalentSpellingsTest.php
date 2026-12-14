<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Evidence\CodeSmell\Unit\RepeatedExpression;

use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\CodeSmell\RepeatedExpression\ClassSpelling;
use Qualimetrix\Analysis\Evidence\CodeSmell\RepeatedExpression\EquivalentSpellings;
use Qualimetrix\Analysis\Evidence\CodeSmell\RepeatedExpression\RepeatedConditions;
use Qualimetrix\Analysis\Evidence\CodeSmell\RepeatedExpression\RepeatedExpressions;
use Qualimetrix\Core\Ast\NameResolution;

#[CoversClass(EquivalentSpellings::class)]
#[CoversClass(ClassSpelling::class)]
#[CoversClass(RepeatedExpressions::class)]
final class EquivalentSpellingsTest extends TestCase
{
    #[Test]
    #[DataProvider('provideOperandPairs')]
    public function itComparesOperandsByTheValueTheLanguageReads(string $left, string $right, bool $expected): void
    {
        $binary = $this->binary($left, $right);

        self::assertSame($expected, (new RepeatedExpressions())->areEqual($binary->left, $binary->right));
        self::assertSame($expected, (new RepeatedExpressions())->findings($binary, 'file') !== []);
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function provideOperandPairs(): iterable
    {
        yield 'true case' => ['true', 'TRUE', true];
        yield 'null case' => ['null', 'NULL', true];
        yield 'false fully qualified' => ['false', '\False', true];
        yield 'class constant, class case' => ['Foo::BAR', 'foo::BAR', true];
        yield 'class constant, qualified' => ['Foo::BAR', '\App\Foo::BAR', true];
        yield 'class constant, namespace relative' => ['Foo::BAR', 'namespace\Foo::BAR', true];
        yield 'class constant, imported' => ['Foo::BAR', 'Alias::BAR', true];
        yield 'class constant name is case sensitive' => ['Foo::BAR', 'Foo::bar', false];
        yield 'class keyword case' => ['Foo::class', 'Foo::CLASS', true];
        // `::class` keeps the class name as written: `Foo::class` is 'App\Foo', `foo::class` is 'App\foo'.
        yield 'class name fetch keeps the class case' => ['Foo::class', 'foo::class', false];
        yield 'class name fetch, qualified' => ['Foo::class', '\App\Foo::class', true];
        yield 'class name fetch, imported' => ['Foo::class', 'Alias::class', true];
        yield 'class name fetch, other class' => ['Foo::class', 'Other::class', false];
        yield 'class name fetch of static' => ['static::class', 'STATIC::class', true];
        yield 'other class' => ['Foo::BAR', 'Other::BAR', false];
        yield 'constant case is significant' => ['M_PI', 'm_pi', false];
        yield 'unqualified constant may be namespaced' => ['PHP_INT_MAX', '\PHP_INT_MAX', false];
        yield 'same unqualified constant' => ['PHP_INT_MAX', 'PHP_INT_MAX', true];
        yield 'static property class case' => ['Foo::$p', 'foo::$p', true];
        yield 'instanceof class case' => ['$a instanceof Foo', '$a instanceof foo', true];
        // An ArrayAccess object receives the key as written: int 0 and string '0' may differ.
        yield 'integer key as string' => ['$a[0]', '$a[\'0\']', false];
        yield 'negative integer key as string' => ['$a[-1]', '$a[\'-1\']', false];
        yield 'same integer key' => ['$a[0]', '$a[0]', true];
        yield 'leading zero string key stays a string' => ['$a[0]', '$a[\'00\']', false];
        yield 'fraction string key stays a string' => ['$a[0]', '$a[\'0.0\']', false];
        yield 'plus sign string key stays a string' => ['$a[1]', '$a[\'+1\']', false];
        yield 'other integer key' => ['$a[0]', '$a[1]', false];
        yield 'string key' => ['$a[\'x\']', '$a["x"]', true];
        yield 'property name literal' => ['$a->x', '$a->{\'x\'}', true];
        yield 'property name literal differs' => ['$a->x', '$a->{\'y\'}', false];
        yield 'property name case' => ['$a->x', '$a->{\'X\'}', false];
        yield 'nullsafe property name literal' => ['$a?->x', '$a?->{\'x\'}', true];
        yield 'nullsafe is not plain' => ['$a?->x', '$a->x', false];
    }

    #[Test]
    #[DataProvider('provideConditionCases')]
    public function itFlagsDuplicateConditionsWrittenInEquivalentSpellings(string $code, int $expectedFindings): void
    {
        $ast = (new ParserFactory())->createForNewestSupportedVersion()->parse("<?php namespace App; use App\\Foo as Alias; class Foo {} function f(\$a) { {$code} }") ?? [];
        NameResolution::resolve($ast);
        $node = (new NodeFinder())->findFirst($ast, static fn($n): bool => $n instanceof Stmt\If_ || $n instanceof Stmt\Switch_ || $n instanceof Expr\Match_);

        self::assertTrue($node instanceof Stmt\If_ || $node instanceof Stmt\Switch_ || $node instanceof Expr\Match_);
        self::assertCount($expectedFindings, (new RepeatedConditions())->findings($node, 'file'));
    }

    /** @return iterable<string, array{string, int}> */
    public static function provideConditionCases(): iterable
    {
        yield 'elseif spelled with a string key' => ['if ($a[0]) {} elseif ($a[\'0\']) {}', 0];
        yield 'elseif spelled with a double-quoted key' => ['if ($a[\'x\']) {} elseif ($a["x"]) {}', 1];
        yield 'match arm spelled with a quoted property' => ['match (true) { $a->x => 1, $a->{\'x\'} => 2, default => 3 };', 1];
        yield 'switch case with an aliased class' => ['switch ($a) { case Foo::A: break; case Alias::A: break; }', 1];
        yield 'switch case with a different class' => ['switch ($a) { case Foo::A: break; case Other::A: break; }', 0];
        yield 'switch case with a case-folded class' => ['switch ($a) { case Foo::A: break; case foo::A: break; }', 1];
        yield 'distinct keys' => ['if ($a[0]) {} elseif ($a[\'1\']) {}', 0];
    }

    private function binary(string $left, string $right): BinaryOp
    {
        $code = "<?php namespace App; use App\\Foo as Alias; class Foo { const BAR = 1; public \$p; } function f(\$a) { return {$left} - {$right}; }";
        $ast = (new ParserFactory())->createForNewestSupportedVersion()->parse($code) ?? [];
        NameResolution::resolve($ast);
        $binary = (new NodeFinder())->findFirstInstanceOf($ast, BinaryOp\Minus::class);
        self::assertInstanceOf(BinaryOp::class, $binary);

        return $binary;
    }
}
