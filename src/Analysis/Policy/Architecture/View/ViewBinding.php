<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\View;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphInterface;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ProjectScopeJudgement;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypeSourceInterface;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\ClassContextFactory;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassSet;
use Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion\LayerExpansionStage;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerRegistry;
use Qualimetrix\Core\Symbol\SymbolPath;

/** Both sides expand the same configuration with independent class contexts. */
final readonly class ViewBinding
{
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
                $templates = $templates->forPlacement($replay ??= ViewPlacement::witnesses($classes));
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
}
