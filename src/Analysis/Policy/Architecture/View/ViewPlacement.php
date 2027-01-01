<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\View;

use Closure;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentWork;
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
 * One validator owns replay and refinement across its views. Direction checks use
 * an independent witness cache to preserve the root validator's allowance.
 *
 * @phpstan-import-type Owners from PlacementAlternatives
 * @phpstan-import-type Entries from PlacementAlternatives
 *
 * @phpstan-type Refinement Closure(LayerRegistry,SymbolPath,Entries,Owners):Owners
 */
final class ViewPlacement
{
    private int $replayed = 0;
    /** @var Refinement */
    private readonly Closure $refinement;
    /** @var (Closure():ClassSet)|null */
    private readonly ?Closure $witnesses;
    public readonly MembershipWork $scan;

    public function __construct(?ClassSet $classes, AssignmentWork $work)
    {
        $this->refinement = self::refinement($work);
        $this->witnesses = $classes === null ? null : self::witnesses($classes, $work);
        $this->scan = new MembershipWork($work);
    }

    /** @return array{0: Closure(SymbolPath):(list<string|null>|string), 1: int, 2?: string, replay?: LayerRegistry} */
    public function bind(ViewDefinition $view, ?UncontestedFacts $facts): array
    {
        $problem = $facts === null ? 'Incomplete consumer population.' : null;
        return self::placement($view, $facts, $this->refinement, $problem, $this->replayed, $this->witnesses, $this->scan);
    }

    /** @return Refinement One allowance for the full execution, across all views. */
    public static function refinement(?AssignmentWork $budget = null): Closure
    {
        return (new PlacementAlternatives(new ExpansionWork($budget ?? ExpansionWork::refinementBudget())))->refine(...);
    }

    /**
     * Rebuild the original ordered entries, including templates that had no
     * witnesses in the merged graph. A disputed exclusion may restore one.
     *
     * @param Refinement|null $refinement Only for a live run with proven supporting inputs.
     * @param (Closure():ClassSet)|null $witnesses Independent replay when another validator owns the prepared closure.
     *
     * @return array{0: Closure(SymbolPath):(list<string|null>|string), 1: int, 2?: string, replay?: LayerRegistry}
     */
    public static function placement(
        ViewDefinition $view,
        ?UncontestedFacts $facts,
        ?Closure $refinement = null,
        ?string $supportProblem = null,
        int &$replayed = 0,
        ?Closure $witnesses = null,
        ?MembershipWork $scan = null,
    ): array {
        if ($supportProblem !== null) {
            return UncertainPlacement::forEntries($view->entries(), shared: $scan);
        }
        $accepted = $view->registry();
        $facts = $facts?->forPlacement($accepted->contextFactory);
        $classes = $view->templates->placementClasses;
        if ($facts === null && $classes === null) {
            return [self::resolver($accepted, $view, $refinement, scan: $scan), \count($view->layers())];
        }
        if (!$view->hasTemplates()) {
            \assert($facts !== null);
            return [self::staticResolver($view, $facts, $refinement, $scan), \count($view->layers())];
        }
        $witnesses = self::replayClasses($accepted, $facts, $witnesses ?? $classes);
        $input = ['entries' => $view->entries(), 'path' => $view->sectionPath('layers')];
        $expanded = LayerExpansionStage::replay($view->name(), $input, $witnesses, $accepted->expansionLimit, $replayed);
        if (\is_string($expanded)) {
            return [...UncertainPlacement::forEntries($view->entries(), witnesses: $witnesses, shared: $scan), $expanded];
        }
        // A changed witness can change the layer list even for other classes.
        $isolated = new LayerRegistry($expanded->expandedLayers, $witnesses->contextFactory, $expanded->provisionalLayers);
        $lookups = $facts === null ? 0 : self::ancestryLookups($isolated);
        $owners = self::resolver($isolated, $view, $refinement, $expanded->conditionalOwners, $lookups, $scan);
        return [$owners, \count($expanded->expandedLayers), 'replay' => $isolated];
    }

    /** @param (Closure():ClassSet)|null $classes */
    private static function replayClasses(LayerRegistry $accepted, ?UncontestedFacts $facts, ?Closure $classes): ClassSet
    {
        if ($facts !== null) {
            $contexts = $facts->bindWitnesses($accepted->contextFactory);
            return new ClassSet($facts->universe, $contexts);
        }
        \assert($classes !== null);
        return $classes();
    }

    /**
     * @param Refinement|null $refinement
     *
     * @return Closure(SymbolPath):Owners
     */
    private static function staticResolver(ViewDefinition $view, UncontestedFacts $facts, ?Closure $refinement, ?MembershipWork $scan): Closure
    {
        $accepted = $view->registry();
        $reusable = $facts->prepareReuse($accepted->contextFactory);
        $ordinary = self::resolver($accepted, $view, $refinement, scan: $scan);
        return static function (SymbolPath $class) use ($view, $accepted, $ordinary, $facts, $reusable, $refinement, $scan): array {
            /** @var (Closure(SymbolPath):Owners)|null $isolated */
            static $isolated = null;
            if ($reusable($class->toString())) {
                return $ordinary($class);
            }
            if ($isolated === null) {
                $contexts = $facts->bindWitnesses($accepted->contextFactory);
                $registry = new LayerRegistry($view->layers(), $contexts, $accepted->provisionalLayers);
                $isolated = self::resolver($registry, $view, $refinement, lookups: self::ancestryLookups($registry), scan: $scan);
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
    private static function resolver(LayerRegistry $registry, ViewDefinition $view, ?Closure $refinement, array $conditional = [], int $lookups = 0, ?MembershipWork $scan = null): Closure
    {
        return static function (SymbolPath $class) use ($registry, $view, $refinement, $conditional, $lookups, $scan): array {
            if ($lookups !== 0 && $registry->contextFactory->build($class)->hasConditionalAncestry()) {
                $registry->contextFactory->work?->reserve($lookups, 2);
            }
            $owners = self::placementOwners($registry, $class, $conditional, $scan);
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
    private static function placementOwners(LayerRegistry $registry, SymbolPath $class, array $conditional, ?MembershipWork $scan): array
    {
        $owners = $registry->possibleOwners($class, $scan === null ? null : $scan->layer(...));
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

    /** @return Closure():ClassSet */
    public static function witnesses(ClassSet $classes, ?AssignmentWork $budget = null): Closure
    {
        return static function () use ($classes, $budget): ClassSet {
            static $cached = null;
            if ($cached === null) {
                $contexts = new ClassContextFactory($budget ?? ExpansionWork::witnessBudget());
                foreach ($classes as $class) {
                    $contexts->reuseObserved($classes->contextFactory, $class);
                }
                $cached = new ClassSet($classes->classes, $contexts);
            }
            return $cached;
        };
    }
}
