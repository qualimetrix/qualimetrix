<?php

declare(strict_types=1);

namespace Qualimetrix\Core\Ast;

use PhpParser\Node;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\InterpolatedStringPart;
use PhpParser\Node\Scalar\InterpolatedString;
use PhpParser\Node\Scalar\String_;

/**
 * The method of the class it is written in that a callable value names, given that
 * class's fully qualified name: a callable array or `new ReflectionMethod(...)` whose
 * owner denotes the class ({@see OwnClass}, {@see CallablePair}), or a callable text
 * `'self::m'`, `'static::m'` or `'App\Own::m'`, written as one string or as the own class
 * name value followed by `'::m'`. A form whose method name is not a literal, or a text
 * built further than that, names {@see self::UNNAMED}.
 */
final class OwnCallable
{
    /** An own method the value names only dynamically: no method is named ''. */
    public const string UNNAMED = '';

    /** @param array<string, true> $ownObjectVariables variables known to hold an object of the class */
    public static function method(Node $node, string $ownClass, array $ownObjectVariables = []): ?string
    {
        $pair = CallablePair::of($node);
        if ($pair === null) {
            return self::textMethod(self::text($node, $ownClass, $ownObjectVariables), $ownClass);
        }
        if (!OwnClass::denotes($pair[0], $ownClass, $ownObjectVariables)) {
            return null;
        }

        return $pair[1] instanceof String_ && $pair[1]->value !== '' ? $pair[1]->value : self::UNNAMED;
    }

    /**
     * The callable text a value spells, and whether that is all of it: a string, the literal start
     * of an interpolated one, or the own class name value followed by `'::m'`, read as `self`; the
     * own class name value followed by anything else may name any method.
     *
     * @param array<string, true> $ownObjectVariables
     *
     * @return array{string, bool}|null
     */
    private static function text(Node $node, string $ownClass, array $ownObjectVariables): ?array
    {
        return match (true) {
            $node instanceof String_ => [$node->value, true],
            $node instanceof InterpolatedString && $node->parts[0] instanceof InterpolatedStringPart => [$node->parts[0]->value, false],
            $node instanceof Concat && OwnClass::isNameValue($node->left, $ownClass, $ownObjectVariables) => $node->right instanceof String_ && str_starts_with($node->right->value, '::')
                ? ['self' . $node->right->value, true]
                : ['self::', false],
            default => null,
        };
    }

    /** @param array{string, bool}|null $text */
    private static function textMethod(?array $text, string $ownClass): ?string
    {
        $own = '(?:self|static|' . preg_quote($ownClass, '/') . ')';
        if ($text === null || preg_match('/^\\\\?' . $own . '::([a-z_\x80-\xff][a-z0-9_\x80-\xff]*|)(.*)$/is', $text[0], $match) !== 1) {
            return null;
        }

        return $text[1] && $match[1] !== '' && $match[2] === '' ? $match[1] : self::UNNAMED;
    }
}
