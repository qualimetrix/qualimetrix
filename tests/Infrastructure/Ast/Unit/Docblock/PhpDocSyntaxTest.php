<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Ast\Unit\Docblock;

use PhpParser\Comment\Doc;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Namespace_;
use PHPStan\PhpDocParser\Lexer\Lexer;
use PHPStan\PhpDocParser\ParserConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Infrastructure\Ast\Docblock\BoundedTokenIterator;
use Qualimetrix\Infrastructure\Ast\Docblock\DocblockLimitReached;
use Qualimetrix\Infrastructure\Ast\Docblock\GenericArguments;
use Qualimetrix\Infrastructure\Ast\Docblock\LexicalNames;
use Qualimetrix\Infrastructure\Ast\Docblock\PhpDocSyntax;
use Qualimetrix\Infrastructure\Ast\Docblock\SignatureTypes;
use Qualimetrix\Infrastructure\Ast\Docblock\TagBindings;
use Qualimetrix\Infrastructure\Ast\Docblock\TypeChildren;
use Qualimetrix\Infrastructure\Ast\Docblock\TypeReferences;

#[CoversClass(PhpDocSyntax::class)]
#[CoversClass(BoundedTokenIterator::class)]
#[CoversClass(DocblockLimitReached::class)]
#[CoversClass(TagBindings::class)]
#[CoversClass(TypeReferences::class)]
#[CoversClass(TypeChildren::class)]
#[CoversClass(GenericArguments::class)]
#[CoversClass(SignatureTypes::class)]
#[CoversClass(LexicalNames::class)]
final class PhpDocSyntaxTest extends TestCase
{
    #[Test]
    public function itLimitsStructuralTokensPerTagAndRecoversPerBlock(): void
    {
        $syntax = new PhpDocSyntax();
        $tags = ['@return'];
        $binders = ['@template'];
        foreach (['Leaf' . str_repeat('[]', 385), str_repeat('Box<', 385) . 'Leaf' . str_repeat('>', 385),
            '(' . str_repeat('T is A ? B : ', 384) . 'Leaf)', 'array{key: Leaf' . str_repeat('[]', 384) . '}'] as $type) {
            self::assertSame([[], []], $syntax->parse(new Doc("/** @return $type */", 1), $tags, $binders));
            self::assertSame([null, []], $syntax->parse(new Doc("/** @return $type\n * @template T */", 1), $tags, $binders));
        }
        $allowed = 'Leaf' . str_repeat('[]', 384);
        $conditional = '(' . str_repeat('T is A ? B : ', 383) . 'Leaf)';
        [, $names] = $syntax->parse(new Doc("/** @return $conditional */", 1), $tags, $binders);
        self::assertCount(383 * 3 + 1, $names);
        $literal = str_repeat('<?>', 400);
        foreach ([$allowed, "'$literal'|Leaf"] as $type) {
            self::assertSame([[], [['Leaf', 1]]], $syntax->parse(new Doc("/** @return $type */", 1), $tags, $binders));
        }
    }

    #[Test]
    public function itSeparatesIndependentTagsAfterSpeculationAndSkipsProse(): void
    {
        $syntax = new PhpDocSyntax();
        $text = str_repeat('(?) ', 500) . "\n * " . str_repeat("@method Builder<Thing> get(?V \$v)\n * ", 200);
        $text .= str_repeat("@\\ORM\\Column()\n * ", 400) . '@return Leaf' . str_repeat('[]', 384);
        [, $names] = $syntax->parse(new Doc("/** $text */", 1), ['@method', '@return'], []);
        self::assertCount(601, $names);
        self::assertSame(['Leaf', 602], $names[600]);
    }

    #[Test]
    public function itChargesNestedAnnotationsAndSpeculativeTagsToTheirParent(): void
    {
        $syntax = new PhpDocSyntax();
        foreach ([str_repeat('@unknown ', 390), str_repeat('@\\ORM\\Item(', 200) . '1' . str_repeat(')', 200)] as $nested) {
            $doc = new Doc("/** @return Leaf\n * $nested\n */", 1);
            self::assertSame([[], []], $syntax->parse($doc, ['@return'], []));
        }

        $lexer = new Lexer(new ParserConfig([]));
        $tokens = new BoundedTokenIterator($lexer->tokenize('/** ' . str_repeat('@unknown ', 385) . '*/'));
        $tokens->consumeTokenType(Lexer::TOKEN_OPEN_PHPDOC);
        $tokens->pushSavePoint();
        for ($i = 0; $i < 384; ++$i) {
            $tokens->consumeTokenType(Lexer::TOKEN_PHPDOC_TAG);
        }
        $this->expectException(DocblockLimitReached::class);
        $tokens->consumeTokenType(Lexer::TOKEN_PHPDOC_TAG);
    }

    #[Test]
    public function itBoundsRepeatedParsingWithoutLimitingOrdinaryNesting(): void
    {
        $syntax = new PhpDocSyntax();
        $wide = "/** @return Foo<Bar>\n * " . str_repeat("@param Foo \$p\n * ", 390);
        $tags = ['@return', '@param'];
        self::assertCount(392, $syntax->parse(new Doc($wide . ' */', 1), $tags, [])[1]);
        // HTML lookahead visits subsequent tags before the parser can roll back.
        self::assertSame([[], []], $syntax->parse(new Doc($wide . '</Bar> */', 1), $tags, []));

        $expensive = str_repeat('Box<T of ', 12) . 'Leaf' . str_repeat('>', 12);
        $doc = new Doc("/** @return $expensive */", 1);
        self::assertSame([[], []], $syntax->parse($doc, ['@return'], ['@template']));

        $plain = str_repeat('Box<', 64) . 'Leaf' . str_repeat('>', 64);
        [, $references] = $syntax->parse(new Doc("/** @return $plain */", 1), ['@return'], []);
        self::assertCount(65, $references);
        self::assertSame(['Leaf', 1], $references[64]);
    }

    #[Test]
    public function itKeepsSignatureOrderAndRawNamesIncludingDuplicatesOnPhysicalTagLines(): void
    {
        $syntax = new PhpDocSyntax();
        $doc = new Doc("/**\r\n * @method R make<T of Bound>(T \$x, A \$y)\r\n * @return callable<T of B>(T, A, A): Box<T|C>\r\n */", 12, 0);
        self::assertSame([[], [
            ['R', 13], ['Bound', 13], ['A', 13],
            ['callable', 14], ['B', 14], ['A', 14], ['A', 14], ['Box', 14], ['C', 14],
        ]], $syntax->parse($doc, ['@method', '@return'], []));
    }

    #[Test]
    public function itUsesTheSuppliedBinderAndPublicationListsIndependently(): void
    {
        $syntax = new PhpDocSyntax();
        $doc = new Doc("/** @template T of Base\n * @return T\n */", 1, 0);
        self::assertSame([['T' => true], [['T', 2]]], $syntax->parse($doc, ['@return'], ['@template']));
        self::assertSame([[], [['Base', 1]]], $syntax->parse($doc, ['@template'], []));
        $truncated = new Doc("/** @template T\n * @return X", 1, 0);
        self::assertSame([null, []], $syntax->parse($truncated, ['@return'], ['@template']));
    }

    #[Test]
    public function itValidatesPathPartsAndResetsLexicalState(): void
    {
        $syntax = new PhpDocSyntax();
        $syntax->observe(new Namespace_(new Name('App')));
        self::assertSame('App\Child', $syntax->resolve('Namespace\Child'));
        self::assertSame('Child', $syntax->resolve('\Child'));
        foreach (['', '\\', 'namespace\\', 'A\\\\B', 'A\\2B', 'non-empty-list'] as $invalid) {
            self::assertNull($syntax->resolve($invalid));
        }
        $syntax->reset();
        self::assertSame('Child', $syntax->resolve('Child'));
    }
}
