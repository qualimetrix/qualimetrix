<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Core\Unit\Ast;

use LogicException;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Core\Ast\CallTargetName;
use Qualimetrix\Core\Ast\NameResolution;

#[CoversClass(CallTargetName::class)]
final class CallTargetNameTest extends TestCase
{
    #[Test]
    public function itAnswersTheFunctionPhpCallsRatherThanTheWrittenName(): void
    {
        $calls = self::calls(<<<'PHP'
<?php
namespace App { use function var_dump as vd; use function Other\var_dump;
    strlen($x); STRLEN($x); \strlen($x); namespace\strlen($x); Foo\strlen($x); \Foo\Bar($x);
    vd($x); var_dump($x); 'strlen'($x); '\STRLEN'($x); 'Lib\f'($x); 'Foo::bar'($x); ''($x); 'two words'($x); $f($x); }
namespace { strlen($x); f(); }
PHP);

        self::assertSame(
            [
                ['strlen', 'app\strlen'], ['strlen', 'app\strlen'], ['strlen', 'strlen'], [null, 'app\strlen'],
                [null, 'app\foo\strlen'], [null, 'foo\bar'], ['var_dump', 'var_dump'], [null, 'other\var_dump'],
                ['strlen', 'strlen'], ['strlen', 'strlen'], [null, 'lib\f'], [null, null], [null, null], [null, null],
                [null, null], ['strlen', 'strlen'], ['f', 'f'],
            ],
            array_map(static fn(FuncCall $call): array => [CallTargetName::globalFunction($call), CallTargetName::qualifiedFunction($call)], $calls),
        );
    }

    /**
     * PHP declares a function written at the top level of a file before the file runs, so an
     * unqualified call in that namespace calls it, even before the declaration or from another
     * block of that namespace. A declaration in a branch or in a function body does not count.
     */
    #[Test]
    public function itReadsAnUnqualifiedCallOfAFunctionTheFileDeclaresAsThatFunction(): void
    {
        $calls = self::calls(<<<'PHP'
<?php
namespace App { count($x); COUNT($x); strlen($x); dump($x); helper($x); later($x); blocked($x);
    function count($a) { return 0; }
    { function blocked($a) {} }
    if (true) { function dump($a) {} }
    function outer() { function helper($a) {} }
}
namespace Other { count($x); }
namespace App { function later() {} }
PHP);

        self::assertSame(
            [
                [null, 'app\count'], [null, 'app\count'], ['strlen', 'app\strlen'], ['dump', 'app\dump'],
                ['helper', 'app\helper'], [null, 'app\later'], [null, 'app\blocked'], ['count', 'other\count'],
            ],
            array_map(static fn(FuncCall $call): array => [CallTargetName::globalFunction($call), CallTargetName::qualifiedFunction($call)], $calls),
        );
    }

    #[Test]
    public function itReadsALiteralMemberNameInEitherSpelling(): void
    {
        self::assertSame('Run', CallTargetName::literalMember(new Identifier('Run')));
        self::assertSame('run', CallTargetName::literalMember(new String_('run')));
        self::assertSame('0', CallTargetName::literalMember(new String_('0')));
        self::assertNull(CallTargetName::literalMember(new String_('')));
        self::assertNull(CallTargetName::literalMember(new Variable('name')));
    }

    #[Test]
    public function itPreservesLiteralMemberSpellingsEvenWhenEmptyOrNumeric(): void
    {
        self::assertSame('Run', CallTargetName::literalMemberSpelling(new Identifier('Run')));
        self::assertSame('run', CallTargetName::literalMemberSpelling(new String_('run')));
        self::assertSame('', CallTargetName::literalMemberSpelling(new String_('')));
        self::assertSame('0', CallTargetName::literalMemberSpelling(new String_('0')));
        self::assertNull(CallTargetName::literalMemberSpelling(new Variable('name')));
    }

    #[Test]
    public function itRefusesANameThatWasNeverResolved(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('NameResolution::resolve() did not run');

        CallTargetName::globalFunction(new FuncCall(new Name('strlen')));
    }

    /** @return list<FuncCall> */
    private static function calls(string $code): array
    {
        $ast = (new ParserFactory())->createForNewestSupportedVersion()->parse($code) ?? [];
        NameResolution::resolve($ast);

        return array_values((new NodeFinder())->findInstanceOf($ast, FuncCall::class));
    }
}
