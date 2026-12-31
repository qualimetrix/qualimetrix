<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\View;

use Qualimetrix\Analysis\Configuration\Contract\Document\ConfiguredValueWriters;

/** Authored layer and directory evidence retained across template expansion. */
final readonly class ViewDeclarations
{
    public function __construct(
        public RequiredRoots $requiredRoots = new RequiredRoots(),
        public ?ConfiguredValueWriters $layerWriters = null,
    ) {}
}
