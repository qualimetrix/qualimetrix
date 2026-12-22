<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Contract\Observation;

use Qualimetrix\Analysis\Run\Contract\Configuration\RunConfiguration;
use Qualimetrix\Analysis\Run\Contract\Pipeline\AnalysisResult;
use Qualimetrix\Analysis\Run\Contract\Pipeline\MetricRequirement;

interface ObservedAnalysisInterface
{
    /**
     * Null declines before discovery. A returned result is final even when take() declines.
     * Always close the transfer before reporting, including on failure.
     *
     * @return array{AnalysisResult, RunTransferInterface}|null
     */
    public function analyzeObserved(RunConfiguration $configuration, MetricRequirement $requirement, ObservationRequest $request): ?array;
}
