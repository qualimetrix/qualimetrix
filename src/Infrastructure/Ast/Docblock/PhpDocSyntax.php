<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Ast\Docblock;

use LogicException;
use PhpParser\Comment\Doc;
use PhpParser\Node;
use PhpParser\Node\Stmt;
use PHPStan\PhpDocParser\Ast\Attribute;
use PHPStan\PhpDocParser\Ast\PhpDoc;
use PHPStan\PhpDocParser\Lexer\Lexer;
use PHPStan\PhpDocParser\Parser\ConstExprParser;
use PHPStan\PhpDocParser\Parser\ParserException;
use PHPStan\PhpDocParser\Parser\PhpDocParser;
use PHPStan\PhpDocParser\Parser\TypeParser;
use PHPStan\PhpDocParser\ParserConfig;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DocumentedTypeSyntaxInterface;

/** One physical block is the unit of recovery, even when PHPStan recovers individual tags. */
final class PhpDocSyntax implements DocumentedTypeSyntaxInterface
{
    private readonly LexicalNames $names;
    private ?Lexer $lexer = null;
    private ?PhpDocParser $parser = null;
    /** @var array<int, true> */
    private array $seen = [];

    public function __construct()
    {
        $this->names = new LexicalNames();
    }

    private function parser(): PhpDocParser
    {
        $config = new ParserConfig(['lines' => true]);
        $constants = new ConstExprParser($config);
        return new PhpDocParser($config, new TypeParser($config, $constants), $constants);
    }

    public function reset(): void
    {
        $this->names->reset();
        $this->seen = [];
    }

    public function observe(Stmt $statement): void
    {
        $this->names->observe($statement);
    }

    public function resolve(string $name): ?string
    {
        return $this->names->resolve($name);
    }

    public function hasClassImport(string $name): bool
    {
        return $this->names->hasClassImport($name);
    }

    public function parseAttached(Node $node, array $admittedTags, array $binderTags): iterable
    {
        foreach ($node->getComments() as $comment) {
            if ($comment instanceof Doc && $this->claim($comment)) {
                yield $this->parse($comment, $admittedTags, $binderTags);
            }
        }
    }

    private function claim(Doc $comment): bool
    {
        $offset = $comment->getStartFilePos();
        if ($offset < 0 || $comment->getStartLine() < 1 || isset($this->seen[$offset])) {
            return false;
        }
        $this->seen[$offset] = true;

        return true;
    }

    /**
     * @param list<string> $admittedTags
     * @param list<string> $binderTags
     *
     * @return array{array<string, true>|null, list<array{string, int}>}
     */
    public function parse(Doc $comment, array $admittedTags, array $binderTags): array
    {
        $this->parser ??= $this->parser();
        $tokens = $this->tokens($comment->getText());
        try {
            $document = $this->parser->parse(new BoundedTokenIterator($tokens));
        } catch (DocblockLimitReached) {
            // Without a possible binder, nested declarations can still use their imports.
            return [TagBindings::complete($tokens, [], $binderTags) ? [] : null, []];
        } catch (ParserException|LogicException) {
            // The parser can also reject unconsumed comments during error recovery.
            return [null, []];
        }

        $tags = $document->getTags();
        [$bindings, $valid] = TagBindings::collect($tags, $admittedTags, $binderTags);
        if (!$valid && $bindings !== null && !TagBindings::complete($tokens, $tags, $binderTags)) {
            return [null, []];
        }

        return [$bindings, $valid ? self::references($tags, $admittedTags, $comment->getStartLine()) : []];
    }

    /** @return list<array{string, int, int}> */
    private function tokens(string $text): array
    {
        $this->lexer ??= new Lexer(new ParserConfig(['lines' => true]));
        $tokens = $this->lexer->tokenize($text);
        // The lexer counts EOL tokens but misses line breaks inside quoted literals.
        if ($tokens !== [] && $tokens[array_key_last($tokens)][Lexer::LINE_OFFSET] !== 1 + substr_count($text, "\n")) {
            $line = 1;
            foreach ($tokens as $index => [$value]) {
                $tokens[$index][Lexer::LINE_OFFSET] = $line;
                $line += substr_count($value, "\n");
            }
        }

        return $tokens;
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
