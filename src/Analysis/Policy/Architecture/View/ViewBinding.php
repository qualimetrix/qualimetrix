<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\View;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypeSourceInterface;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\ClassContextFactory;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassSet;
use Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion\LayerExpansionStage;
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
     *
     * @return array{ClassSet, ViewSet, array<string, true>}
     */
    public function bindForAssignments(
        DependencyGraphInterface $graph,
        iterable $classUniverse,
        ?ExternalSupertypeSourceInterface $install,
    ): array {
        $binding = $this->bind($graph, $classUniverse, $install);
        if ($binding[1]->all() !== []) {
            $binding[0]->contextFactory->completeObserved();
        }

        return $binding;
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
    ): array {
        // Ancestry and template observation both need the same one-shot universe.
        $analysedClasses = \is_array($classUniverse)
            ? array_values($classUniverse)
            : iterator_to_array($classUniverse, false);

        $contextFactory = new ClassContextFactory();
        $contextFactory->bindExternalSupertypeSource($install);
        $contextFactory->bindGraph($graph, $analysedClasses);
        $classes = new ClassSet($analysedClasses, $contextFactory);
        $configured = $this->configured;
        $expanded = $this->expansionStage->expand($configured->expansionInputs(), $classes, $configured->maxExpandedLayers);
        $prepared = [];
        $provisionalViews = [];
        foreach ($configured->all() as $view) {
            $result = $expanded[$view->name()];
            if ($result->hasProvisionalTuples) {
                $provisionalViews[$view->name()] = true;
            }
            $prepared[] = $view->withExpansion($result->expandedLayers, $result->emptyTemplateNames, $contextFactory);
        }

        return [$classes, new ViewSet($prepared, $configured->maxExpandedLayers), $provisionalViews];
    }
}
