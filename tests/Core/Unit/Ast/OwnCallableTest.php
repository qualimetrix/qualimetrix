<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Core\Unit\Ast;

use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Core\Ast\CallablePair;
use Qualimetrix\Core\Ast\CaptureMarking;
use Qualimetrix\Core\Ast\ClassNameCall;
use Qualimetrix\Core\Ast\NameResolution;
use Qualimetrix\Core\Ast\OwnCallable;
use Qualimetrix\Core\Ast\OwnClass;

#[CoversClass(OwnCallable::class)]
#[CoversClass(OwnClass::class)]
#[CoversClass(CallablePair::class)]
#[CoversClass(ClassNameCall::class)]
final class OwnCallableTest extends TestCase
{
    #[Test]
    #[DataProvider('provideCallableValues')]
    public function itAnswersTheOwnMethodACallableValueNames(string $value, ?string $expected): void
    {
        $ast = (new ParserFactory())->createForNewestSupportedVersion()->parse("<?php namespace App; use App\\Own as Alias; {$value};") ?? [];
        NameResolution::resolve($ast);
        CaptureMarking::mark($ast);
        $namespace = $ast[0] ?? null;
        self::assertInstanceOf(Namespace_::class, $namespace);
        $statement = $namespace->stmts[1] ?? null;
        self::assertInstanceOf(Expression::class, $statement);

        self::assertSame($expected, OwnCallable::method($statement->expr, 'App\Own', ['same' => true]));
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function provideCallableValues(): iterable
    {
        yield 'this' => ['[$this, "h"]', 'h'];
        yield 'non-ASCII method name in callable text' => ['"self::hé"', 'hé'];
        yield 'own object variable' => ['[$same, "h"]', 'h'];
        yield 'other variable' => ['[$other, "h"]', null];
        yield 'new self' => ['[new self(), "h"]', 'h'];
        yield 'new of an own object' => ['[new $same(), "h"]', 'h'];
        yield 'imported own name' => ['[Alias::class, "h"]', 'h'];
        yield 'own name in another case' => ['[\app\own::class, "h"]', 'h'];
        yield 'own name string' => ['["\\\\App\\\\Own", "h"]', 'h'];
        yield 'short name string is another class' => ['["Own", "h"]', null];
        yield 'class name of an own object' => ['[$same::class, "h"]', 'h'];
        yield 'get_class of an own object' => ['[get_class($same), "h"]', 'h'];
        yield 'get_class of another object' => ['[get_class($other), "h"]', null];
        yield 'get_called_class with an argument throws' => ['[get_called_class($this), "h"]', null];
        yield 'get_class through the pipe' => ['[$same |> get_class(...), "h"]', 'h'];
        yield 'clone of an own object' => ['[clone $same, "h"]', 'h'];
        yield 'either branch' => ['[$c ? $other : __CLASS__, "h"]', 'h'];
        yield 'non-literal method' => ['[$this, $m]', OwnCallable::UNNAMED];
        yield 'string keys' => ['["1" => "h", "0" => $this]', 'h'];
        yield 'non-canonical string key' => ['["00" => $this, "1" => "h"]', null];
        yield 'ReflectionMethod by name' => ['new \ReflectionMethod(method: "h", objectOrMethod: $same)', 'h'];
        yield 'ReflectionMethod resolved in the namespace' => ['new ReflectionMethod($this, "h")', null];
        yield 'callable text' => ['"self::h"', 'h'];
        yield 'qualified callable text' => ['"\\\\App\\\\Own::h"', 'h'];
        yield 'built callable text' => ['"self::{$m}"', OwnCallable::UNNAMED];
        yield 'own name value and member text' => ['$same::class . "::h"', 'h'];
        yield 'own name value and computed member' => ['self::class . $m', OwnCallable::UNNAMED];
        // `__CLASS__ . ' failed'` reads as a message, but the facts cannot tell it from a callable text.
        yield 'own name value and other text' => ['__CLASS__ . " failed"', OwnCallable::UNNAMED];
        yield 'own name string and member text' => ['"App\\\\Own" . "::h"', 'h'];
        yield 'foreign name string and member text' => ['"Other" . "::h"', null];
        yield 'foreign text' => ['"Other::h"', null];
    }
}
