<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Observation;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerDefinition;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerMatch;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerRegistry;

/**
 * One physical dependency between layers,
 * with the layer each end was assigned to in this view.
 */
final readonly class LayerEdge
{
    public function __construct(
        public Dependency $dependency,
        public LayerMatch $fromMatch,
        public LayerMatch $toMatch,
        /** Both assignments are certain and no marked permission admits the dependency. */
        public bool $joinsCycles = true,
    ) {}

    /** @param array<string, LayerDefinition> $restricted */
    public function isInternalTarget(array $restricted, LayerRegistry $registry): bool
    {
        $target = $restricted[$this->toMatch->layerName] ?? null;
        if ($target === null) {
            return false;
        }
        $context = $registry->contextFactory()->build($this->dependency->targetLogical());

        return !$target->exposesClass($context->fqn);
    }

    /** @param array<string, LayerDefinition> $restricted */
    public function leaksContract(array $restricted, LayerRegistry $registry): bool
    {
        $layer = $restricted[$this->fromMatch->layerName] ?? null;
        if ($layer === null || !$layer->encapsulation->isActive()) {
            return false;
        }
        if ($layer->encapsulation->checksSignaturesOnly() && !$this->dependency->isSignature()) {
            return false;
        }
        $source = $registry->contextFactory()->build($this->dependency->sourceLogical());

        return $layer->exposesClass($source->fqn) && $this->isInternalTarget($restricted, $registry);
    }
}
