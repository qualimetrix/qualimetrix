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
    private ?DeclarationJournal $journal = null;
    private int $lookupDepth = 0;

    private function __clone() {}

    public function __construct(
        private readonly ComposerAutoloadMap $map,
        ?Parser $parser = null,
        private readonly ?ComparedInstall $comparison = null,
    ) {
        $this->parser = $parser ?? (new ParserFactory())->createForHostVersion();
        $this->factExtractor = new DeclaredClassLikeFactExtractor();
    }

    public function beginObservation(int $limit): void
    {
        if ($limit < 1 || $this->journal !== null || $this->lookupDepth !== 0) {
            throw new LogicException('Declaration observation requires an idle reader and a positive limit.');
        }
        $this->journal = new DeclarationJournal($this->map, $this->comparison, $limit, WeakReference::create($this));
    }

    public function referenceSource(): ReferenceDeclarations
    {
        return new ReferenceDeclarations(WeakReference::create($this->journal ?? throw new DeclarationObservationUnavailable()));
    }

    /** @return array{configured: bool, events: list<bool|DeclarationRead>, referenceDemands: list<bool|string>}|null */
    public function finishObservation(): ?array
    {
        $result = $this->journal?->seal();
        $this->journal = null;

        return $result;
    }

    public function discardObservation(): void
    {
        $this->journal?->invalidate();
        $this->journal = null;
    }

    public function isConfigured(): bool
    {
        $this->journal?->recordConfiguration();

        return $this->map->isConfigured();
    }

    public function supertypesOf(string $fqcn): ExternalSupertypes
    {
        // Keep the journal off argument lists: retained exception traces can own their arguments.
        ++$this->lookupDepth;
        try {
            $this->journal?->enter();
            if ($this->comparison?->active() === true) {
                return $this->comparison->lookup($this, $fqcn, $this->read(...));
            }

            return $this->read($this->map->fileFor($fqcn), $fqcn);
        } catch (Throwable $failure) {
            $this->journal?->invalidate();

            throw $failure;
        } finally {
            $this->journal?->leave();
            --$this->lookupDepth;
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
        if ($this->journal?->current() === true) {
            $this->journal->record(new DeclarationRead($fqcn, $answer, $file, $source));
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
