<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Ast\Docblock;

use PHPStan\PhpDocParser\Ast\PhpDoc;
use PHPStan\PhpDocParser\Ast\Type\InvalidTypeNode;
use PHPStan\PhpDocParser\Lexer\Lexer;

final class TagBindings
{
    /**
     * Recovery inside an unfinished type alias can consume a following tag.
     *
     * @param list<array{string, int, int}> $tokens
     * @param array<PhpDoc\PhpDocTagNode> $tags
     * @param list<string> $binderTags
     */
    public static function complete(array $tokens, array $tags, array $binderTags): bool
    {
        $expected = [];
        $atStart = false;
        foreach ($tokens as [$value, $type]) {
            if ($type === Lexer::TOKEN_HORIZONTAL_WS) {
                continue;
            }
            if ($atStart && $type === Lexer::TOKEN_PHPDOC_TAG && \in_array($value, $binderTags, true)) {
                $expected[] = $value;
            }
            $atStart = $type === Lexer::TOKEN_OPEN_PHPDOC || $type === Lexer::TOKEN_PHPDOC_EOL;
        }

        return $expected === array_values(array_intersect(array_column($tags, 'name'), $binderTags));
    }

    /**
     * A malformed sibling invalidates publication but cannot unbind a known name.
     *
     * @param array<PhpDoc\PhpDocTagNode> $tags
     * @param list<string> $admittedTags
     * @param list<string> $binderTags
     *
     * @return array{array<string, true>|null, bool}
     */
    public static function collect(array $tags, array $admittedTags, array $binderTags): array
    {
        $bindings = [];
        $valid = true;
        foreach ($tags as $tag) {
            $value = $tag->value;
            if ($value instanceof PhpDoc\InvalidTagValueNode) {
                if (self::lostBindings($tag->name, $value, $binderTags)) {
                    return [null, false];
                }
                $valid = $valid && !\in_array($tag->name, $admittedTags, true);
            } elseif (\in_array($tag->name, $binderTags, true)) {
                $name = self::name($value);
                if ($name !== null) {
                    $bindings[$name] = true;
                }
                $valid = $valid && !self::invalidAlias($value);
            }
        }

        return [$bindings, $valid];
    }

    private static function name(PhpDoc\PhpDocTagValueNode $value): ?string
    {
        return match (true) {
            $value instanceof PhpDoc\TemplateTagValueNode => $value->name,
            $value instanceof PhpDoc\TypeAliasTagValueNode => $value->alias,
            $value instanceof PhpDoc\TypeAliasImportTagValueNode => $value->importedAs ?? $value->importedAlias,
            default => null,
        };
    }

    private static function invalidAlias(PhpDoc\PhpDocTagValueNode $value): bool
    {
        return $value instanceof PhpDoc\TypeAliasTagValueNode && $value->type instanceof InvalidTypeNode;
    }

    /** @param list<string> $binderTags */
    private static function lostBindings(string $name, PhpDoc\InvalidTagValueNode $value, array $binderTags): bool
    {
        // A missing closing token causes the parser to replace the entire tag list.
        return $value->exception->getExpectedTokenType() === Lexer::TOKEN_CLOSE_PHPDOC
            || \in_array($name, $binderTags, true);
    }
}
