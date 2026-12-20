<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Ast\Docblock;

use LogicException;
use PhpParser\Comment\Doc;
use PhpParser\Node\Stmt;
use PHPStan\PhpDocParser\Ast\Attribute;
use PHPStan\PhpDocParser\Ast\PhpDoc;
use PHPStan\PhpDocParser\Lexer\Lexer;
use PHPStan\PhpDocParser\Parser\ConstExprParser;
use PHPStan\PhpDocParser\Parser\ParserException;
use PHPStan\PhpDocParser\Parser\PhpDocParser;
use PHPStan\PhpDocParser\Parser\TokenIterator;
use PHPStan\PhpDocParser\Parser\TypeParser;
use PHPStan\PhpDocParser\ParserConfig;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DocumentedTypeSyntaxInterface;

/** One physical block is the unit of recovery, even when PHPStan recovers individual tags. */
final readonly class PhpDocSyntax implements DocumentedTypeSyntaxInterface
{
    private LexicalNames $names;
    private Lexer $lexer;
    private PhpDocParser $parser;

    public function __construct()
    {
        $this->names = new LexicalNames();
        $config = new ParserConfig(['lines' => true]);
        $this->lexer = new Lexer($config);
        $constants = new ConstExprParser($config);
        $this->parser = new PhpDocParser($config, new TypeParser($config, $constants), $constants);
    }

    public function reset(): void
    {
        $this->names->reset();
    }

    public function observe(Stmt $statement): void
    {
        $this->names->observe($statement);
    }

    public function resolve(string $name): ?string
    {
        return $this->names->resolve($name);
    }

    public function parse(Doc $comment, array $admittedTags, array $binderTags): array
    {
        try {
            $document = $this->parser->parse(new TokenIterator($this->lexer->tokenize($comment->getText())));
        } catch (ParserException|LogicException) {
            // The parser can also reject unconsumed comments during error recovery.
            return [null, []];
        }

        $tags = $document->getTags();
        [$bindings, $valid] = TagBindings::collect($tags, $admittedTags, $binderTags);

        return [$bindings, $valid ? self::references($tags, $admittedTags, $comment->getStartLine()) : []];
    }

    /**
     * @param array<PhpDoc\PhpDocTagNode> $tags
     * @param list<string> $admittedTags
     *
     * @return list<array{string, int}>
     */
    private static function references(array $tags, array $admittedTags, int $start): array
    {
        $references = [];
        foreach ($tags as $tag) {
            $line = $tag->getAttribute(Attribute::START_LINE);
            if (!\in_array($tag->name, $admittedTags, true) || !\is_int($line) || $line < 1) {
                continue;
            }
            foreach (TypeReferences::inTag($tag->value) as $name) {
                $references[] = [$name, $start + $line - 1];
            }
        }

        return $references;
    }
}
