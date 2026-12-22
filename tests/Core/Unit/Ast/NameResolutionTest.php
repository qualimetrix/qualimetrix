<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Core\Unit\Ast;

use PhpParser\Error;
use PhpParser\ErrorHandler\Throwing;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Core\Ast\NameResolution;

#[CoversClass(NameResolution::class)]
final class NameResolutionTest extends TestCase
{
    #[Test]
    public function itSeparatesDeclarationNamesFromHoistedFunctionCalls(): void
    {
        $ast = (new ParserFactory())->createForHostVersion()->parse(
            '<?php namespace App; use Vendor\Base as Alias; class Child extends Alias {} local(); function local() {}',
        ) ?? [];
        $namespace = $ast[0] ?? null;
        self::assertInstanceOf(Namespace_::class, $namespace);
        $class = $namespace->stmts[1];
        self::assertInstanceOf(Class_::class, $class);
        $parent = $class->extends;
        self::assertInstanceOf(Name::class, $parent);
        $statement = $namespace->stmts[2];
        self::assertInstanceOf(Expression::class, $statement);
        self::assertInstanceOf(FuncCall::class, $statement->expr);
        $call = $statement->expr->name;
        self::assertInstanceOf(Name::class, $call);

        NameResolution::resolveNames($ast, new Throwing());
        self::assertSame($parent, $class->extends);
        self::assertSame('Vendor\Base', (string) $parent->getAttribute('resolvedName'));
        self::assertFalse($call->hasAttribute('resolvedName'));
        NameResolution::resolve($ast);
        self::assertSame('App\local', (string) $call->getAttribute('resolvedName'));
    }

    #[Test]
    public function itAnnotatesTheOriginalNameNodesBeforeConsumersVisitTheirParents(): void
    {
        $ast = (new ParserFactory())->createForHostVersion()->parse('<?php namespace App; use Vendor\\Base as ParentAlias; class Child extends ParentAlias {}') ?? [];
        $namespace = $ast[0] ?? null;
        self::assertInstanceOf(Namespace_::class, $namespace);
        $class = $namespace->stmts[1] ?? null;
        self::assertInstanceOf(Class_::class, $class);
        $name = $class->extends;
        self::assertInstanceOf(Name::class, $name);

        NameResolution::resolve($ast);

        self::assertSame($name, $class->extends);
        $resolved = $name->getAttribute('resolvedName');
        self::assertInstanceOf(Name::class, $resolved);
        self::assertSame('Vendor\\Base', $resolved->toString());
        NameResolution::resolve($ast);
        $resolved = $name->getAttribute('resolvedName');
        self::assertInstanceOf(Name::class, $resolved);
        self::assertSame('Vendor\\Base', $resolved->toString());
    }

    #[Test]
    public function itCollectsAliasErrorsWithoutFailingTheFile(): void
    {
        $ast = (new ParserFactory())->createForHostVersion()->parse('<?php namespace App; use Vendor\\One as Alias; use Vendor\\Two as Alias; class Subject extends Alias {}') ?? [];

        NameResolution::resolve($ast);

        self::assertCount(1, $ast);
    }

    #[Test]
    public function itLetsAConsumerRefuseNameResolutionErrors(): void
    {
        $ast = (new ParserFactory())->createForHostVersion()->parse('<?php namespace App; use Vendor\\One as Alias; use Vendor\\Two as Alias; class Subject extends Alias {}') ?? [];

        $this->expectException(Error::class);

        NameResolution::resolve($ast, new Throwing());
    }
}
