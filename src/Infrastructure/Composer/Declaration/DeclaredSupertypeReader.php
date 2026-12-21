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
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypeSourceInterface;
use Qualimetrix\Core\Ast\NameResolution;
use Qualimetrix\Core\Symbol\ClassNameSpelling;
use Qualimetrix\Infrastructure\Composer\Comparison\ComparedInstall;
use Qualimetrix\Infrastructure\Composer\ComposerAutoloadMap;
use Qualimetrix\Infrastructure\Composer\Declaration\Observation\DeclarationAttempts;
use Qualimetrix\Infrastructure\Composer\Declaration\Observation\DeclarationObservation;
use Qualimetrix\Infrastructure\Composer\Declaration\Observation\DeclarationRead;
use Throwable;
use WeakReference;

/**
 * Reads class-like facts from source files placed by the analysed Composer install.
 *
 * During movement, both readers share exact placement and declaration answers.
 * Ordinary lookups use the current map directly.
 */
final class DeclaredSupertypeReader implements ExternalSupertypeSourceInterface
{
    private readonly Parser $parser;
    private readonly DeclaredClassLikeFactExtractor $factExtractor;
    private readonly DeclarationObservation $observation;

    private function __clone() {}

    public function __construct(
        private readonly ComposerAutoloadMap $map,
        ?Parser $parser = null,
        private readonly ?ComparedInstall $comparison = null,
    ) {
        $this->parser = $parser ?? (new ParserFactory())->createForHostVersion();
        $this->factExtractor = new DeclaredClassLikeFactExtractor();
        $this->observation = new DeclarationObservation($this, $map, $comparison);
    }

    public function declarationAttempts(int $limit): DeclarationAttempts
    {
        return new DeclarationAttempts(WeakReference::create($this->observation), $limit);
    }

    public function isConfigured(): bool
    {
        $this->observation->configurationQuestion();

        return $this->map->isConfigured();
    }

    public function supertypesOf(string $fqcn): ExternalSupertypes
    {
        // Keep the journal off argument lists: retained exception traces can own their arguments.
        try {
            $this->observation->enter();
            if ($this->comparison?->active() === true) {
                return $this->comparison->lookup($this, $fqcn, $this->read(...));
            }

            return $this->read($this->map->fileFor($fqcn), $fqcn);
        } catch (Throwable $failure) {
            $this->observation->invalidate();

            throw $failure;
        } finally {
            $this->observation->leave();
        }
    }

    private function read(?string $file, string $fqcn): ExternalSupertypes
    {
        $source = $file === null ? false : @file_get_contents($file);
        $answer = match (true) {
            $file === null => ExternalSupertypes::notPlaced(),
            $source === false => ExternalSupertypes::unreadable('the mapped source file could not be read'),
            default => $this->parse($source, $fqcn),
        };
        if ($this->observation->recording()) {
            $this->observation->record(new DeclarationRead($fqcn, $answer, $file, $source));
        }

        return $answer;
    }

    private function parse(string $source, string $fqcn): ExternalSupertypes
    {
        try {
            $ast = $this->parser->parse($source) ?? [];
            NameResolution::resolve($ast, new Throwing());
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
            return $this->factExtractor->facts($declaration);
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
        $finder = new NodeFinder();
        foreach ($finder->findInstanceOf($ast, Stmt\ClassLike::class) as $declaration) {
            if (self::declares($declaration, $fqcn)) {
                return true;
            }
        }

        return false;
    }

    private static function declares(Stmt\ClassLike $declaration, string $fqcn): bool
    {
        $spelling = $declaration->namespacedName?->toString();

        return $spelling !== null
            && ClassNameSpelling::fold($spelling) === ClassNameSpelling::fold(ltrim($fqcn, '\\'));
    }
}
