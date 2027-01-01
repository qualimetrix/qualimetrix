<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext;

use Closure;
use LogicException;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyFactsInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypeSourceInterface;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentWork;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Names\AnalysedDeclarations;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Names\BoundNames;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Names\NameSpellingIndex;
use Qualimetrix\Core\Symbol\SymbolPath;

/**
 * Builds class membership facts from one bound dependency graph.
 *
 * Declaration indexing, bounded ancestry and implicit Stringable inference are
 * separate parts of this subject. The factory owns their shared run lifecycle:
 * rebinding either input rebuilds all derived facts and clears context memoization.
 * Each ancestry branch includes at most 256 links; a relation beyond that limit
 * is carried as an unresolved cut rather than a complete negative answer.
 *
 * @qmx-threshold coupling.cbo 21 -- Initial binding and isolated placement both need context creation and observed-only reuse without another installation reader.
 *
 * @phpstan-import-type Observations from DeclarationRelations
 * @phpstan-import-type Projection from DeclarationRelations
 */
final class ClassContextFactory
{
    private BoundNames $names;

    private ?DeclarationRelations $relations = null;

    private ?Ancestry $ancestry = null;

    private ?ImplicitStringability $implicitStringability = null;

    /** @var array<string, ClassContext> */
    private array $contextCache = [];
    private bool $localHistory = false;

    public private(set) AnalysedDeclarations $analysed;

    public private(set) bool $completedForAssignments = false;

    /** @var (Closure(string): bool)|null */
    private ?Closure $installDeclares = null;

    private ?ExternalSupertypeSourceInterface $externalSupertypes = null;

    /**
     * @param array<string, true>|null $stated the declared classes whose headers are whole in the graph, when that
     *                                         is not every analysed one. The header of any other declared class is
     *                                         unknown, and no source is asked about it.
     * @param Projection|null $projection
     */
    public function __construct(
        public readonly ?AssignmentWork $work = null,
        private readonly ?array $stated = null,
        private readonly ?array $projection = null,
    ) {
        $this->analysed = AnalysedDeclarations::unknown();
        $this->names = BoundNames::forGraph(null, [], $this->work);
    }

    /** @return Observations */
    public function observations(): array
    {
        return [$this->contextCache, $this->relations?->installed->answers ?? []];
    }

    /** @return array<string, int>|null First doubtful observation, only for an uninterrupted binding. */
    public function methodDoubts(): ?array
    {
        return $this->localHistory ? $this->implicitStringability?->doubts : null;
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
        ?DependencyFactsInterface $graph,
        ?iterable $analysedClasses = null,
        ?Closure $installDeclares = null,
    ): void {
        $analysedList = $analysedClasses === null
            ? null
            : (\is_array($analysedClasses) ? array_values($analysedClasses) : iterator_to_array($analysedClasses, false));

        $this->installDeclares = $installDeclares;
        $this->analysed = $analysedList === null
            ? AnalysedDeclarations::unknown()
            : AnalysedDeclarations::of($analysedList);
        $this->names = BoundNames::forGraph($graph, $analysedList ?? [], $this->work);
        $this->rebuildDerivedFacts();
    }

    /**
     * Both live validators cut disputed headers from the same graph.
     * Only identical cuts preserve the declaration and relation spellings.
     *
     * @param list<SymbolPath> $classes
     */
    public function bindProjection(self $accepted, DependencyFactsInterface $original, DependencyFactsInterface $cut, array $classes): void
    {
        \assert($this->projection !== null);
        $this->analysed = AnalysedDeclarations::of($classes);
        $this->names = $accepted->names->project($original, $cut, $classes, $this->projection['conflicts'], $this->work);
        $this->rebuildDerivedFacts();
    }

    /** @return list<string> */
    public function observedNames(): array
    {
        return ($this->names->index ?? throw new LogicException('A bound graph is required for observed names.'))->observedNames();
    }

    /** A cold lookup must not change the order in which ancestry facts are learned. */
    public function cachedObserved(string $observedFqn): ?ClassContext
    {
        $spellings = $this->names->index ?? throw new LogicException('A bound graph is required for context lookup.');
        $spellings->requireObserved($observedFqn);
        $this->work?->observedKey($observedFqn);

        return $this->cachedPath(SymbolPath::fromClassFqn($observedFqn)->toCanonical());
    }

    /** Reuse already observed, uncontested witnesses without opening an external source. */
    public function reuseObserved(self $accepted, SymbolPath $class): void
    {
        $this->work?->path($class);
        $key = $class->toCanonical();
        $observed = $accepted->cachedPath($key);
        if ($observed !== null) {
            $this->work?->growing(\count($this->contextCache));
            $this->localHistory = false;
            $this->contextCache[$key] = $observed;
        }
    }

    /** Optional placement refinement pays for the key itself and never warms the accepted binding. */
    public function cachedPath(string $canonical): ?ClassContext
    {
        return $this->contextCache[$canonical] ?? null;
    }

    /**
     * Only for a fresh assignment binding after expansion and any early diagnostic.
     *
     * @param iterable<SymbolPath> $metricClasses
     */
    public function completeObserved(iterable $metricClasses): void
    {
        $graph = $this->names->graph ?? throw new LogicException('Context completion requires a bound graph.');
        $spellings = $this->names->index;
        \assert($spellings !== null);

        // The first use of an external parent can affect later Stringable answers.
        foreach ($spellings->assignmentPaths($graph, $metricClasses, $this->analysed) as $path) {
            $this->build($path);
        }
        (new ContextCoverage($spellings, $this->contextCache))->requireComplete();
        $this->completedForAssignments = true;
    }

    /** Compare only the answers already used by the accepted run, without warming either side. */
    public function coversResolved(self $accepted): bool
    {
        return $this->names->graph === $accepted->names->graph
            && (new ContextCoverage($this->names->index, $this->contextCache))
                ->covers(new ContextCoverage($accepted->names->index, $accepted->contextCache));
    }

    public function build(SymbolPath $class): ClassContext
    {
        $this->work?->path($class);
        $fqn = trim("{$class->namespace}\\{$class->type}", '\\');
        if ($fqn === '') {
            return new ClassContext('', '');
        }

        $cacheKey = $class->toCanonical();
        if (isset($this->contextCache[$cacheKey])) {
            return $this->contextCache[$cacheKey];
        }

        return $this->contextCache[$cacheKey] = $this->buildUncached($class, $fqn, $cacheKey);
    }

    private function buildUncached(SymbolPath $class, string $fqn, string $cacheKey): ClassContext
    {
        if ($this->names->graph === null) {
            return new ClassContext(
                $fqn,
                ClassContext::deriveShortName($fqn),
                graphBacked: false,
            );
        }
        if (\in_array($class->type, [null, ''], true)) {
            return new ClassContext($fqn, ClassContext::deriveShortName($fqn));
        }

        $relations = $this->relations;
        $ancestry = $this->ancestry;
        $stringability = $this->implicitStringability;
        \assert(isset($relations, $ancestry, $stringability));

        $fqn = $relations->spellingOf($fqn);
        $stringability->apply($fqn, 1 + \count($this->contextCache));
        $parentCuts = [];
        $interfaceCuts = [];
        $parents = $ancestry->parentsOf($fqn, $parentCuts);
        $interfaces = $ancestry->interfacesOf($fqn, $parents, $interfaceCuts);
        $attributes = $relations->attributesOf($fqn);
        $memberAttributes = $relations->memberAttributesOf($fqn);
        $this->work?->context(
            $fqn,
            \count($parentCuts) + \count($interfaceCuts),
            \count($parents) + \count($interfaces),
            \count($attributes) + \count($memberAttributes),
            \count($this->contextCache),
        );

        $cuts = ['parentChain' => array_keys($parentCuts), 'interfaces' => array_keys($interfaceCuts)];
        $known = $stringability->knownFor([$fqn, ...$parents, ...$interfaces], $cacheKey, $cuts);

        return new ClassContext(
            $fqn,
            ClassContext::deriveShortName($fqn),
            $attributes,
            $interfaces,
            $parents,
            ancestryCuts: $cuts,
            memberAttributeFqns: $memberAttributes,
            implicitStringableKnown: $known,
            declarationAnalysed: $ancestry->hasOwnDeclarationFacts($fqn),
        );
    }

    /**
     * Capture the current binding before another graph or installation is bound.
     *
     * @return array{
     *     graph: ?DependencyFactsInterface,
     *     analysed: AnalysedDeclarations,
     *     installDeclares: (Closure(string): bool)|null,
     *     spellings: ?NameSpellingIndex,
     *     installSpelling: (Closure(string): ?string)|null,
     *     work: ?AssignmentWork
     * }
     */
    public function typeSources(): array
    {
        $source = $this->externalSupertypes;
        $installed = $this->relations?->installed;
        $installDeclares = $this->installDeclares;
        $declaredSpelling = null;
        if ($source !== null && $source->isConfigured()) {
            $installDeclares = $installed === null
                ? static fn(string $fqn): bool => self::sourceSpelling($source, $fqn) === ltrim($fqn, '\\')
                : $installed->declares(...);
            $declaredSpelling = $installed === null
                ? static fn(string $fqn): ?string => self::sourceSpelling($source, $fqn)
                : $installed->spelling(...);
        }

        return [
            'graph' => $this->names->graph,
            'analysed' => $this->analysed,
            'installDeclares' => $installDeclares,
            'spellings' => $this->names->index,
            'installSpelling' => $declaredSpelling,
            'work' => $this->work,
        ];
    }

    private function rebuildDerivedFacts(): void
    {
        $this->completedForAssignments = false;
        $this->localHistory = $this->projection === null;
        $this->contextCache = [];
        $graph = $this->names->graph;
        $spellings = $this->names->index;
        if ($graph === null || $spellings === null) {
            $this->relations = null;
            $this->ancestry = null;
            $this->implicitStringability = null;

            return;
        }

        $source = $this->externalSupertypes;
        $lookup = static fn(string $name) => $source?->isConfigured() === true ? $source->supertypesOf($name) : null;
        $relations = new DeclarationRelations($graph, $spellings, $lookup, $this->work, $this->stated, $this->projection);
        $ancestry = new Ancestry($relations, $this->analysed->orStated($this->stated), $this->work);
        $stringability = new ImplicitStringability($relations, $ancestry, $this->work, $this->projection);
        $stringability->applyToDeclarations();
        $this->relations = $relations;
        $this->ancestry = $ancestry;
        $this->implicitStringability = $stringability;
    }

    private static function sourceSpelling(ExternalSupertypeSourceInterface $source, string $fqn): ?string
    {
        $facts = $source->supertypesOf($fqn);

        return $facts->placed ? $facts->declaredSpelling : null;
    }
}
