<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Discovery\Observation;

use Qualimetrix\Analysis\Run\Contract\Discovery\DiscoveredProjectFiles;

/** Release this pair after consuming the live files; only evidence can outlive replay. */
final readonly class ObservedSelection
{
    public function __construct(
        public DiscoveredProjectFiles $files,
        public SelectionEvidence $evidence,
    ) {}
}
