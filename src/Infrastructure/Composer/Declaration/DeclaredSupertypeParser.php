<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Composer\Declaration;

use LogicException;
use PhpParser\Error as ParserError;
use PhpParser\ErrorHandler\Throwing;
use PhpParser\Node;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypes;
use Qualimetrix\Core\Ast\NameResolution;
use Qualimetrix\Core\Symbol\ClassNameSpelling;
use Qualimetrix\Infrastructure\Composer\Observation\InstallBudget;

final readonly class DeclaredSupertypeParser
{
    private Parser $parser;
    private DeclaredClassLikeFactExtractor $factExtractor;

    public function __construct(?Parser $parser)
    {
        $this->parser = $parser ?? (new ParserFactory())->createForHostVersion();
        $this->factExtractor = new DeclaredClassLikeFactExtractor();
    }

    public function parse(string $source, string $fqcn, ?InstallBudget $budget = null): ExternalSupertypes
    {
        try {
            $ast = $this->parser->parse($source) ?? [];
            NameResolution::resolveNames($ast, new Throwing());
        } catch (ParserError) {
            return ExternalSupertypes::unreadable('the mapped source file could not be parsed');
        }

        $declaration = $this->unconditionalDeclaration($ast, $fqcn);
        if ($declaration === null) {
            return ExternalSupertypes::unreadable(
                $this->containsDeclaration($ast, $fqcn)
                    ? 'the mapped declaration is conditional'
                    : 'the mapped source file does not declare the requested PHP identity',
            );
        }

        try {
            return $this->factExtractor->facts($declaration, $budget);
        } catch (LogicException) {
            return ExternalSupertypes::unreadable('the mapped declaration contains a class name that could not be resolved');
        }
    }

    /**
     * @param array<int, Node> $ast
     */
    private function unconditionalDeclaration(array $ast, string $fqcn): ?Stmt\ClassLike
    {
        foreach ($ast as $node) {
            if ($node instanceof Stmt\ClassLike && self::declares($node, $fqcn)) {
                return $node;
            }
            if (!$node instanceof Stmt\Namespace_) {
                continue;
            }
            foreach ($node->stmts as $statement) {
                if ($statement instanceof Stmt\ClassLike && self::declares($statement, $fqcn)) {
                    return $statement;
                }
            }
        }

        return null;
    }

    /**
     * @param array<int, Node> $ast
     */
    private function containsDeclaration(array $ast, string $fqcn): bool
    {
        return (new NodeFinder())->findFirst(
            $ast,
            static fn(Node $node): bool => $node instanceof Stmt\ClassLike && self::declares($node, $fqcn),
        ) !== null;
    }

    private static function declares(Stmt\ClassLike $declaration, string $fqcn): bool
    {
        $spelling = $declaration->namespacedName?->toString();

        return $spelling !== null
            && ClassNameSpelling::fold($spelling) === ClassNameSpelling::fold(ltrim($fqcn, '\\'));
    }
}
