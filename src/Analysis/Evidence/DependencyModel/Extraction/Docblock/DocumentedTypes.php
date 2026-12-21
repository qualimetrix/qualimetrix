<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Extraction\Docblock;

use PhpParser\Node;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DocumentedTypeSyntaxInterface;

final class DocumentedTypes
{
    private const array TAGS = [
        '@param', '@return', '@var', '@throws', '@property', '@property-read', '@property-write',
        '@method', '@template', '@template-covariant', '@template-contravariant', '@extends', '@implements', '@use',
    ];

    private const array BINDERS = [
        '@template', '@template-covariant', '@template-contravariant',
        '@phpstan-template', '@phpstan-template-covariant', '@phpstan-template-contravariant',
        '@psalm-template', '@psalm-template-covariant', '@psalm-template-contravariant', '@phan-template',
        '@phpstan-type', '@psalm-type', '@phan-type', '@phpstan-import-type', '@psalm-import-type',
    ];

    /** @return iterable<array{array<string, true>|null, list<array{string, int}>}> */
    public static function parse(DocumentedTypeSyntaxInterface $syntax, Node $node): iterable
    {
        return $syntax->parseAttached($node, self::TAGS, self::BINDERS);
    }
}
