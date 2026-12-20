<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Extraction\Docblock;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DocumentedTypeSyntaxInterface;

final class DocumentedClassName
{
    private const array KEYWORDS = [
        'array', 'bool', 'boolean', 'callable', 'double', 'false', 'float', 'int', 'integer',
        'iterable', 'list', 'mixed', 'never', 'noreturn', 'null', 'numeric', 'object',
        'parent', 'real', 'resource', 'scalar', 'self', 'static', 'string', 'true', 'void',
    ];

    /** @param array<string, true>|null $bindings */
    public static function resolve(string $name, DocumentedTypeSyntaxInterface $syntax, ?array $bindings): ?string
    {
        if (!str_contains($name, '\\')
            && ($bindings === null || isset($bindings[$name]) || \in_array(strtolower($name), self::KEYWORDS, true))
        ) {
            return null;
        }

        return $syntax->resolve($name);
    }
}
