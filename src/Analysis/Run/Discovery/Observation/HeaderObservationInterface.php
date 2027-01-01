<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Discovery\Observation;

use Qualimetrix\Analysis\Run\Contract\Discovery\GeneratedFileFilterInterface;
use Qualimetrix\Analysis\Run\Contract\Discovery\ProjectFilesInterface;

/** Install the invocation's header recorder on the actual discovery walk. */
interface HeaderObservationInterface
{
    public GeneratedFileFilterInterface $generatedFilter { get; }

    public function withGeneratedFilter(GeneratedFileFilterInterface $filter, CandidateObserverInterface $winners): ProjectFilesInterface;
}
