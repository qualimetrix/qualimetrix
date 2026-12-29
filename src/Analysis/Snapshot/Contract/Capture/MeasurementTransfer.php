<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Contract\Capture;

use LogicException;
use Qualimetrix\Analysis\Run\Contract\Observation\Measurement\MeasurementRecords;

/** One live pair on its way to its recording. */
final class MeasurementTransfer
{
    public readonly AnalysisObservation $observation;
    private ?MeasurementRecords $records;
    private bool $claimed = false;

    private function __clone() {}

    public function __construct(AnalysisObservation $observation, MeasurementRecords $records)
    {
        $this->observation = $observation->pairedWith($records);
        $this->records = $records;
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
