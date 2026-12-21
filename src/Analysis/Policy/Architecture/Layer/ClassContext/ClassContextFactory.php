<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext;

use Closure;
use InvalidArgumentException;
use LogicException;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypeSourceInterface;
use Qualimetrix\Analysis\Policy\Architecture\Layer\KnownTypes;
use Qualimetrix\Core\Symbol\PhpBuiltinClassHierarchy;
use Qualimetrix\Core\Symbol\SymbolPath;

/**
 * Builds class membership facts from one bound dependency graph.
 *
 * Declaration indexing, bounded ancestry and implicit Stringable inference are
 * separate parts of this subject. The factory owns their shared run lifecycle:
 * rebinding either input rebuilds all derived facts and clears context memoization.
 * Each ancestry branch includes at most 256 links; a relation beyond that limit
 * is carried as an unresolved cut rather than a complete negative answer.
 */
final class ClassContextFactory
{
    private ?DependencyGraphInterface $graph = null;

    private ?NameSpellingIndex $nameSpellings = null;

    private ?DeclarationRelations $relations = null;

    private ?Ancestry $ancestry = null;

    private ?ImplicitStringability $implicitStringability = null;

    /** @var array<string, ClassContext> */
    private array $contextCache = [];

    public private(set) AnalysedDeclarations $analysed;

    public private(set) bool $completedForAssignments = false;

    /** @var (Closure(string): bool)|null */
    private ?Closure $installDeclares = null;

    private ?ExternalSupertypeSourceInterface $externalSupertypes = null;

    public function __construct()
    {
        $this->analysed = AnalysedDeclarations::unknown();
    }

    public function bindExternalSupertypeSource(?ExternalSupertypeSourceInterface $source): void
    {
        $this->externalSupertypes = $source;
        $this->rebuildDerivedFacts();
    }

    /**
     * @param iterable<SymbolPath>|null $analysedClasses
     * @param (Closure(string): bool)|null $installDeclares
     */
    public function bindGraph(
        ?DependencyGraphInterface $graph,
        ?iterable $analysedClasses = null,
        ?Closure $installDeclares = null,
    ): void {
        $analysedList = $analysedClasses === null
            ? null
            : (\is_array($analysedClasses) ? array_values($analysedClasses) : iterator_to_array($analysedClasses, false));

        $this->graph = $graph;
        $this->installDeclares = $installDeclares;
        $this->analysed = $analysedList === null
            ? AnalysedDeclarations::unknown()
            : AnalysedDeclarations::of($analysedList);
        $this->nameSpellings = $graph === null ? null : new NameSpellingIndex($graph, $analysedList ?? []);
        $this->rebuildDerivedFacts();
    }

    /** @return list<string> */
    public function observedNames(): array
    {
        return ($this->nameSpellings ?? throw new LogicException('A bound graph is required for observed names.'))->observedNames();
    }

    /** A cold lookup must not change the order in which ancestry facts are learned. */
    public function cachedObserved(string $observedFqn): ?ClassContext
    {
        $spellings = $this->nameSpellings ?? throw new LogicException('A bound graph is required for context lookup.');
        if ($observedFqn === '' || $spellings->spellingOf($observedFqn) !== $observedFqn) {
            throw new InvalidArgumentException('Expected an exact observed class name.');
        }

        return $this->contextCache[SymbolPath::fromClassFqn($observedFqn)->toCanonical()] ?? null;
    }

    /**
     * Only for a fresh assignment binding after expansion and any early diagnostic.
     *
     * @param iterable<SymbolPath> $metricClasses
     */
    public function completeObserved(iterable $metricClasses): void
    {
        $graph = $this->graph ?? throw new LogicException('Context completion requires a bound graph.');
        $spellings = $this->nameSpellings;
        \assert($spellings !== null);

        // The first use of an external parent can affect later Stringable answers.
        foreach ($spellings->assignmentPaths($graph, $metricClasses, $this->analysed) as $path) {
            $this->build($path);
        }
        if (!(new ContextCoverage($spellings, $this->contextCache))->isComplete()) {
            throw new LogicException('Assignment contexts do not cover exactly the observed names.');
        }
        $this->completedForAssignments = true;
    }

    /** Compare only the answers already used by the accepted run, without warming either side. */
    public function coversResolved(self $accepted): bool
    {
        return $this->graph === $accepted->graph
            && (new ContextCoverage($this->nameSpellings, $this->contextCache))
                ->covers(new ContextCoverage($accepted->nameSpellings, $accepted->contextCache));
    }

    public function build(SymbolPath $class): ClassContext
    {
        $fqn = self::fqnFor($class);
        if ($fqn === null) {
            return new ClassContext('', '');
        }

        $cacheKey = $class->toCanonical();
        if (isset($this->contextCache[$cacheKey])) {
            return $this->contextCache[$cacheKey];
        }

        return $this->contextCache[$cacheKey] = $this->buildUncached($class, $fqn);
    }

    private function buildUncached(SymbolPath $class, string $fqn): ClassContext
    {
        if ($this->graph === null) {
            return new ClassContext(
                $fqn,
                self::deriveShortName($fqn),
                graphBacked: false,
            );
        }
        if ($class->type === null || $class->type === '') {
            return new ClassContext($fqn, self::deriveShortName($fqn));
        }

        $relations = $this->relations;
        $ancestry = $this->ancestry;
        $stringability = $this->implicitStringability;
        \assert($relations !== null && $ancestry !== null && $stringability !== null);

        $fqn = $relations->spellingOf($fqn);
        $stringability->apply($fqn);
        $parentCuts = [];
        $interfaceCuts = [];
        $parents = $ancestry->parentsOf($fqn, $parentCuts);
        $interfaces = $ancestry->interfacesOf($fqn, $parents, $interfaceCuts);
        $attributes = $relations->attributesOf($fqn)
            ?? PhpBuiltinClassHierarchy::attributesOf($fqn)
            ?? [];

        return new ClassContext(
            $fqn,
            self::deriveShortName($fqn),
            $attributes,
            $interfaces,
            $parents,
            ancestryCuts: ['parentChain' => array_keys($parentCuts), 'interfaces' => array_keys($interfaceCuts)],
            memberAttributeFqns: $relations->memberAttributesOf($fqn),
            implicitStringableKnown: $stringability->knownFor([$fqn, ...$parents, ...$interfaces]),
            declarationAnalysed: $ancestry->hasOwnDeclarationFacts($fqn),
        );
    }

    public function knownTypes(): KnownTypes
    {
        $source = $this->externalSupertypes;
        $ancestry = $this->ancestry;
        $installDeclares = $this->installDeclares;
        $declaredSpelling = null;
        if ($source !== null && $source->isConfigured()) {
            $installDeclares = $ancestry === null
                ? static fn(string $fqn): bool => self::sourceDeclares($source, $fqn)
                : $ancestry->externalTypeExists(...);
            $declaredSpelling = $ancestry === null
                ? static fn(string $fqn): ?string => self::sourceSpelling($source, $fqn)
                : $ancestry->externalDeclaredSpelling(...);
        }

        return new KnownTypes(
            $this->graph,
            $this->analysed,
            $installDeclares,
            $this->nameSpellings,
            $declaredSpelling,
        );
    }

    private function rebuildDerivedFacts(): void
    {
        $this->completedForAssignments = false;
        $this->contextCache = [];
        $graph = $this->graph;
        $spellings = $this->nameSpellings;
        if ($graph === null || $spellings === null) {
            $this->relations = null;
            $this->ancestry = null;
            $this->implicitStringability = null;

            return;
        }

        $relations = new DeclarationRelations($graph, $spellings);
        $ancestry = new Ancestry($relations, $this->analysed, $this->externalSupertypes);
        $stringability = new ImplicitStringability($relations, $ancestry);
        $stringability->applyToDeclarations();
        $this->relations = $relations;
        $this->ancestry = $ancestry;
        $this->implicitStringability = $stringability;
    }

    private static function sourceDeclares(ExternalSupertypeSourceInterface $source, string $fqn): bool
    {
        $facts = $source->supertypesOf($fqn);

        return $facts->placed && $facts->declaredSpelling === ltrim($fqn, '\\');
    }

    private static function sourceSpelling(ExternalSupertypeSourceInterface $source, string $fqn): ?string
    {
        $facts = $source->supertypesOf($fqn);

        return $facts->placed ? $facts->declaredSpelling : null;
    }

    private static function fqnFor(SymbolPath $class): ?string
    {
        $fqn = trim("{$class->namespace}\\{$class->type}", '\\');

        return $fqn === '' ? null : $fqn;
    }

    private static function deriveShortName(string $fqn): string
    {
        $position = strrpos($fqn, '\\');

        return $position === false ? $fqn : substr($fqn, $position + 1);
    }
}
