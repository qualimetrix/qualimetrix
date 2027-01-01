<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Discovery;

use Qualimetrix\Analysis\Run\Contract\Configuration\RunConfiguration;
use Qualimetrix\Analysis\Run\Discovery\Observation\CandidatePasses;
use Qualimetrix\Analysis\Run\Discovery\Observation\SelectionCapture;
use Qualimetrix\Analysis\Run\Discovery\Scope\DirectionCoverage;

/**
 * Captured run policy used by every zone of one walk, and the survey the walk
 * adds the removed code's namespaces to.
 */
final readonly class WalkRequest
{
    public ?DirectionCoverage $directions;

    public function __construct(
        public RunConfiguration $run,
        public RemovedNamespaceSurvey $removedNamespaces = new RemovedNamespaceSurvey(),
        public ?SelectionCapture $capture = null,
        public ?CandidatePasses $passes = null,
    ) {
        $this->directions = $passes?->direction?->coverage;
    }
}
