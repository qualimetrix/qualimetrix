<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Extraction\Docblock;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DocumentedTypeSyntaxInterface;

final class DocumentedClassName
{
    private const array KEYWORDS = [
        'array', 'bool', 'boolean', 'callable', 'double', 'false', 'float', 'int', 'integer',
        'iterable', 'list', 'mixed', 'never', 'noreturn', 'null', 'numeric', 'object',
        'real', 'resource', 'scalar', 'string', 'true', 'void',
        'number', 'empty', '__stringandstringable', '__stringnotstringable',
    ];

    /** @param array<string, true>|null $bindings */
    public static function resolve(string $name, DocumentedTypeSyntaxInterface $syntax, ?array $bindings): ?string
    {
        $separator = strrpos($name, '\\');
        $short = $separator === false ? $name : substr($name, $separator + 1);
        if (\in_array(strtolower($short), ['self', 'static', 'parent'], true)) {
            return null;
        }
        if ($separator === false && self::shadowed($name, $syntax, $bindings)) {
            return null;
        }

        return $syntax->resolve($name);
    }

    /** @param array<string, true>|null $bindings */
    private static function shadowed(string $name, DocumentedTypeSyntaxInterface $syntax, ?array $bindings): bool
    {
        return $bindings === null || isset($bindings[$name])
            || (\in_array(strtolower($name), self::KEYWORDS, true) && !$syntax->hasClassImport($name));
    }
}
