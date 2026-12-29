<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Contract\Capture;

use LogicException;
use Qualimetrix\Analysis\Run\Contract\Observation\Measurement\MeasurementRecords;
use Qualimetrix\Analysis\Run\Contract\Observation\ObservationRequest;
use Qualimetrix\Analysis\Run\Contract\Observation\RunEvidence;

/** One live pair on its way to its recording. */
final class MeasurementTransfer
{
    private bool $claimed = false;

    private function __clone() {}

    private function __construct(public readonly AnalysisObservation $observation, private ?MeasurementRecords $records) {}

    /** Only live assembly can issue a transfer. Detached facts carry no pairing authority. */
    public static function capture(
        ObservationAssemblerInterface $assembler,
        RunEvidence $run,
        CaptureScope $scope,
        ObservationRequest $request,
        InstallSessionInterface $install,
        MeasurementRecords $records,
    ): self|CaptureRefusal {
        if (!$records->measures($scope->measurement) || !$scope->covers($run->roster)) {
            return CaptureRefusal::Binding;
        }
        $observation = $assembler->assemble($run, $scope, $request, $install);
        if ($observation instanceof CaptureRefusal) {
            return $observation;
        }
        if ($observation->scope !== $scope || $observation->roster !== $run->roster || !$run->isCurrent()) {
            return CaptureRefusal::Binding;
        }

        return new self($observation, $records);
    }

    public function claim(): void
    {
        if ($this->claimed) {
            throw new LogicException('Measurement transfer already claimed.');
        }
        $this->claimed = true;
    }

    public function take(): MeasurementRecords
    {
        $records = $this->records ?? throw new LogicException('Released measurements.');
        $this->records = null;
        if (!$this->claimed || !$records->measures($this->observation->scope->measurement)) {
            throw new LogicException('Missing live measurement pair.');
        }

        return $records;
    }
}
