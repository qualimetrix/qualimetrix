<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\View;

use Closure;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphInterface;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ProjectScopeJudgement;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypeSourceInterface;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\ClassContextFactory;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\UncontestedFacts;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassSet;
use Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion\ExpansionWork;
use Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion\LayerExpansionStage;
use Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion\PlacementAlternatives;
use Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion\UncertainPlacement;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerRegistry;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MembershipWork;
use Qualimetrix\Core\Symbol\SymbolPath;

/**
 * Both sides expand the same configuration with independent class contexts.
 *
 * @phpstan-import-type Owners from PlacementAlternatives
 * @phpstan-import-type Entries from PlacementAlternatives
 *
 * @phpstan-type Refinement Closure(LayerRegistry,SymbolPath,Entries,Owners):Owners
 */
final readonly class ViewBinding
{
    /** @return Refinement One allowance for the full execution, across all views. */
    public static function refinement(): Closure
    {
        return (new PlacementAlternatives(new ExpansionWork(ExpansionWork::refinementBudget())))->refine(...);
    }

    /**
     * Rebuild the original ordered entries, including templates that had no
     * witnesses in the merged graph. A disputed exclusion may restore one.
     *
     * @param Refinement|null $refinement Only for a live run with proven supporting inputs.
     *
     * @return array{0: Closure(SymbolPath):(list<string|null>|string), 1: int, 2?: string}
     */
    public static function placement(ViewDefinition $view, ?UncontestedFacts $facts, ?Closure $refinement = null, ?string $supportProblem = null, int &$replayed = 0): array
    {
        if ($supportProblem !== null) {
            return UncertainPlacement::forEntries($view->entries());
        }
        $accepted = $view->registry();
        $facts = $facts?->forPlacement($accepted->contextFactory);
        $classes = $view->templates->placementClasses;
        if ($facts === null && $classes === null) {
            return [self::resolver($accepted, $view, $refinement), \count($view->layers())];
        }
        if (!$view->hasTemplates()) {
            \assert($facts !== null);
            return [self::staticResolver($view, $facts, $refinement), \count($view->layers())];
        }
        if ($facts !== null) {
            $contexts = $facts->bindWitnesses($accepted->contextFactory);
            $witnesses = new ClassSet($facts->universe, $contexts);
        } else {
            \assert($classes !== null);
            $witnesses = $classes();
        }
        $input = ['entries' => $view->entries(), 'path' => $view->sectionPath('layers')];
        $expanded = LayerExpansionStage::replay($view->name(), $input, $witnesses, $accepted->expansionLimit, $replayed);
        if (\is_string($expanded)) {
            return [...UncertainPlacement::forEntries($view->entries(), witnesses: $witnesses), $expanded];
        }
        // A changed witness can change the layer list even for other classes.
        $isolated = new LayerRegistry($expanded->expandedLayers, $witnesses->contextFactory, $expanded->provisionalLayers);
        $lookups = $facts === null ? 0 : self::ancestryLookups($isolated);
        $owners = self::resolver($isolated, $view, $refinement, $expanded->conditionalOwners, $lookups);
        return [$owners, \count($expanded->expandedLayers)];
    }

    /**
     * @param Refinement|null $refinement
     *
     * @return Closure(SymbolPath):Owners
     */
    private static function staticResolver(ViewDefinition $view, UncontestedFacts $facts, ?Closure $refinement): Closure
    {
        $accepted = $view->registry();
        $affected = $facts->affected($accepted->contextFactory);
        $ordinary = self::resolver($accepted, $view, $refinement);
        return static function (SymbolPath $class) use ($view, $accepted, $ordinary, $facts, $affected, $refinement): array {
            /** @var (Closure(SymbolPath):Owners)|null $isolated */
            static $isolated = null;
            // Physical declarations supply the project's exact path for every undisputed name.
            $facts->work->path($class);
            if (!isset($affected[strtolower($class->toString())]) && $accepted->contextFactory->cachedPath($class->toCanonical()) !== null) {
                return $ordinary($class);
            }
            if ($isolated === null) {
                $contexts = $facts->bindWitnesses($accepted->contextFactory);
                $registry = new LayerRegistry($view->layers(), $contexts, $accepted->provisionalLayers);
                $isolated = self::resolver($registry, $view, $refinement, lookups: self::ancestryLookups($registry));
            }
            return $isolated($class);
        };
    }

    public static function usesWitnessBudget(ViewDefinition $view, ?UncontestedFacts $facts): bool
    {
        return $facts?->forPlacement($view->registry()->contextFactory) === null && $view->templates->placementClasses !== null;
    }

    /**
     * @param Refinement|null $refinement
     * @param array<string,string> $conditional
     *
     * @return Closure(SymbolPath):Owners
     */
    private static function resolver(LayerRegistry $registry, ViewDefinition $view, ?Closure $refinement, array $conditional = [], int $lookups = 0): Closure
    {
        return static function (SymbolPath $class) use ($registry, $view, $refinement, $conditional, $lookups): array {
            if ($lookups !== 0 && $registry->contextFactory->build($class)->hasConditionalAncestry()) {
                $registry->contextFactory->work?->reserve($lookups, 2);
            }
            $owners = self::placementOwners($registry, $class, $conditional);
            return $refinement === null || \count($owners) === 1 ? $owners : $refinement($registry, $class, $view->entries(), $owners);
        };
    }

    /** Both the initial walk and the optional-owner walk can test every conditional ancestor. */
    private static function ancestryLookups(LayerRegistry $registry): int
    {
        $layers = $registry->definitions();
        $registry->contextFactory->work?->reserve(\count($layers), 2);
        $lookups = 0;
        foreach ($layers as $layer) {
            $lookups += MembershipWork::ancestryOperands($layer->membership);
        }

        return $lookups;
    }

    /**
     * On reaching its own certain witness instance the class cannot fall through.
     * Keep all earlier contenders, including siblings of the same template.
     *
     * @param array<string,string> $conditional
     *
     * @return non-empty-list<string|null>
     */
    private static function placementOwners(LayerRegistry $registry, SymbolPath $class, array $conditional): array
    {
        $owners = $registry->possibleOwners($class);
        if ($conditional === [] || \count($owners) === 1) {
            return $owners;
        }
        $factory = $registry->contextFactory;
        $fqn = $factory->build($class)->fqn;
        if (!isset($conditional[$fqn])) {
            return $owners;
        }
        $last = array_search($conditional[$fqn], $owners, true);
        if ($last === false || $last + 1 === \count($owners)) {
            return $owners;
        }
        $factory->work?->reserve($last + 1, upcoming: 256 + 32 * ($last + 1));
        return \array_slice($owners, 0, $last + 1);
    }

    public function __construct(
        private ViewSet $configured,
        private LayerExpansionStage $expansionStage = new LayerExpansionStage(),
    ) {}

    /**
     * Independent reference calculation. Discard the binding on any failure.
     *
     * @param iterable<SymbolPath> $classUniverse
     * @param iterable<SymbolPath> $metricClasses
     *
     * @return array{ClassSet, ViewSet, array<string, true>}
     */
    public function bindForAssignments(
        DependencyGraphInterface $graph,
        iterable $classUniverse,
        ?ExternalSupertypeSourceInterface $install,
        ?ProjectScopeJudgement $unmatchedTypeScope,
        iterable $metricClasses,
        ClassContextFactory $contextFactory = new ClassContextFactory(),
    ): array {
        [$classes, $views, $provisional] = $this->bind($graph, $classUniverse, $install, $contextFactory);
        if ($views->all() !== []) {
            // Even a query that emits no warning can teach ancestry about installed types.
            if ($unmatchedTypeScope !== null) {
                $views->unmatchedTypes($unmatchedTypeScope);
            }
            $classes->contextFactory->completeObserved($metricClasses);
        } elseif ($views->entryPoints !== []) {
            self::completeEntries($contextFactory);
        }

        return [$classes, $views, $provisional];
    }

    /** Without a view walk only declared names need ancestry, in canonical FQN order. */
    public static function completeEntries(ClassContextFactory $factory): void
    {
        $names = $factory->observedNames();
        $factory->work?->reserve(\count($names));
        sort($names, \SORT_STRING);
        foreach ($names as $name) {
            if ($factory->analysed->contains($name)) {
                $factory->work?->bytes(\strlen($name), 2);
                $factory->build(SymbolPath::fromClassFqn($name));
            }
        }
    }

    /**
     * @param iterable<SymbolPath> $classUniverse
     *
     * @return array{ClassSet, ViewSet, array<string, true>}
     */
    public function bind(
        DependencyGraphInterface $graph,
        iterable $classUniverse,
        ?ExternalSupertypeSourceInterface $install,
        ClassContextFactory $contextFactory = new ClassContextFactory(),
    ): array {
        // Ancestry and template observation both need the same one-shot universe.
        $analysedClasses = \is_array($classUniverse)
            ? array_values($classUniverse)
            : iterator_to_array($classUniverse, false);

        $this->reserveInputs($contextFactory);
        $contextFactory->bindExternalSupertypeSource($install);
        $contextFactory->bindGraph($graph, $analysedClasses);
        $classes = new ClassSet($analysedClasses, $contextFactory);
        $configured = $this->configured;
        $expanded = $this->expansionStage->expand($configured->expansionInputs(), $classes, $configured->maxExpandedLayers);
        $prepared = [];
        $provisionalViews = [];
        $replay = null;
        foreach ($configured->all() as $view) {
            $result = $expanded[$view->name()];
            if ($result->hasProvisionalTuples) {
                $provisionalViews[$view->name()] = true;
            }
            $registry = new LayerRegistry($result->expandedLayers, $contextFactory, $result->provisionalLayers, $configured->maxExpandedLayers);
            $templates = $result->templates;
            if ($contextFactory->work === null && $view->declarations->requiredRoots->roots !== [] && ($templates->uncertainPrecedence || $result->hasProvisionalTuples)) {
                $templates = $templates->forPlacement($replay ??= self::witnesses($classes));
            }
            $prepared[] = $view->withExpansion($registry, $templates);
        }

        return [$classes, new ViewSet(
            $prepared,
            $configured->maxExpandedLayers,
            $configured->entryPoints,
            $configured->maxReachWork,
            $configured->maxReachOutputBytes,
            $classes,
        ), $provisionalViews];
    }

    private function reserveInputs(ClassContextFactory $contextFactory): void
    {
        $work = $contextFactory->work;
        if ($work === null) {
            return;
        }
        $work->reserve($this->configured->count(), 12);
        foreach ($this->configured->all() as $view) {
            // expansionInputs builds the display path even for an empty expansion.
            $work->bytes(32);
            $work->bytes(\strlen($view->name()), 2);
        }
    }

    /** @return Closure():ClassSet */
    private static function witnesses(ClassSet $classes): Closure
    {
        return static function () use ($classes): ClassSet {
            static $cached = null;
            if ($cached === null) {
                $contexts = new ClassContextFactory(ExpansionWork::witnessBudget());
                foreach ($classes as $class) {
                    $contexts->reuseObserved($classes->contextFactory, $class);
                }
                $cached = new ClassSet($classes->classes, $contexts);
            }
            return $cached;
        };
    }
}
