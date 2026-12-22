<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Discovery\Observation;

use Qualimetrix\Analysis\Run\Contract\Configuration\RunConfiguration;
use Qualimetrix\Analysis\Run\Contract\Discovery\DiscoveredProjectFiles;

/** Optional Run-only access to the decisions of the same walk. */
interface ObservedProjectFilesInterface
{
    public function discoverObserved(RunConfiguration $run): ObservedSelection;

    public function discoverBounded(RunConfiguration $run, int $maxEntries, int $maxBytes): ObservedSelection|DiscoveredProjectFiles;
}
