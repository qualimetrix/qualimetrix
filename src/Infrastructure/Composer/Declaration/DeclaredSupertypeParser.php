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

        $budget?->require(1, \strlen($fqcn));
        $identity = self::fold(ltrim($fqcn, '\\'), $budget);
        $declaration = $this->unconditionalDeclaration($ast, $identity, $budget);
        if ($declaration === null) {
            return ExternalSupertypes::unreadable(
                $this->containsDeclaration($ast, $identity, $budget)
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
    private function unconditionalDeclaration(array $ast, string $identity, ?InstallBudget $budget): ?Stmt\ClassLike
    {
        foreach ($ast as $node) {
            if ($node instanceof Stmt\ClassLike && self::declares($node, $identity, $budget)) {
                return $node;
            }
            if (!$node instanceof Stmt\Namespace_) {
                continue;
            }
            foreach ($node->stmts as $statement) {
                if ($statement instanceof Stmt\ClassLike && self::declares($statement, $identity, $budget)) {
                    return $statement;
                }
            }
        }

        return null;
    }

    /**
     * @param array<int, Node> $ast
     */
    private function containsDeclaration(array $ast, string $identity, ?InstallBudget $budget): bool
    {
        return (new NodeFinder())->findFirst(
            $ast,
            static fn(Node $node): bool => $node instanceof Stmt\ClassLike && self::declares($node, $identity, $budget),
        ) !== null;
    }

    private static function declares(Stmt\ClassLike $declaration, string $identity, ?InstallBudget $budget): bool
    {
        $spelling = $declaration->namespacedName?->toString();

        return $spelling !== null && self::fold($spelling, $budget) === $identity;
    }

    private static function fold(string $spelling, ?InstallBudget $budget): string
    {
        $budget?->require(1, \strlen($spelling));

        return ClassNameSpelling::fold($spelling);
    }
}
