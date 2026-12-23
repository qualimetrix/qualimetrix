<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Contract;

interface LayerAssignmentInspectorInterface
{
    /** Declared membership rules, independent of graph preparation and template expansion. */
    public function hasDeclaredLayers(): bool;
}
