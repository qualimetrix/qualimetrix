<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Observation;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerMatch;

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
}
