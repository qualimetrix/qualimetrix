<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Contract\Capture;

use Qualimetrix\Analysis\Run\Contract\Observation\ObservationRequest;
use Qualimetrix\Analysis\Run\Contract\Observation\RunEvidence;

interface ObservationAssemblerInterface
{
    public function assemble(
        RunEvidence $run,
        CaptureScope $scope,
        ObservationRequest $request,
        InstallSessionInterface $install,
    ): AnalysisObservation|CaptureRefusal;
}
