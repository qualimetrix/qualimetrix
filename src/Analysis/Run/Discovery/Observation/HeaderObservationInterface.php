<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Discovery\Observation;

use Closure;
use Qualimetrix\Analysis\Run\Contract\Discovery\GeneratedFileFilterInterface;
use Qualimetrix\Analysis\Run\Contract\Discovery\ProjectFilesInterface;
use SplFileInfo;

/** Install the invocation's header recorder on the actual discovery walk. */
interface HeaderObservationInterface
{
    public GeneratedFileFilterInterface $generatedFilter { get; }

    /** @param Closure(array<string, SplFileInfo>): void $winners */
    public function withGeneratedFilter(GeneratedFileFilterInterface $filter, Closure $winners): ProjectFilesInterface;
}
