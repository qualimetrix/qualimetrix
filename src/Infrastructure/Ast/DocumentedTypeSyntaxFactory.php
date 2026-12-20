<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Ast;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DocumentedTypeSyntaxInterface;
use Qualimetrix\Infrastructure\Ast\Docblock\PhpDocSyntax;

final class DocumentedTypeSyntaxFactory
{
    public static function create(): DocumentedTypeSyntaxInterface
    {
        return new PhpDocSyntax();
    }
}
