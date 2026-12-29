<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Contract\Capture;

use LogicException;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Observation\GraphObservation;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentEvidence;
use Qualimetrix\Analysis\Run\Contract\Observation\Measurement\MeasurementRecords;
use Qualimetrix\Analysis\Run\Contract\Observation\RunEvidence;
use Qualimetrix\Analysis\Run\Contract\Observation\SourceRoster;

/**
 * Detached owner facts with private replay evidence. No live preparation or report.
 *
 * @phpstan-import-type Schedule from RunEvidence
 */
final readonly class AnalysisObservation
{
    /**
     * @param Schedule $schedule
     */
    public function __construct(
        public CaptureScope $scope,
        public SourceRoster $roster,
        public GraphObservation $graph,
        public AssignmentEvidence $assignments,
        public array $schedule,
        public InstallEvidence $install,
        private bool $bound = false,
    ) {}

    public function pairedWith(MeasurementRecords $records): self
    {
        if ($this->bound || !$records->measures($this->scope->measurement) || !$this->scope->covers($this->roster)) {
            throw new LogicException('Expected an unbound observation of this measured scope.');
        }

        return new self($this->scope, $this->roster, $this->graph, $this->assignments, $this->schedule, $this->install, true);
    }

    public function hasReuseProof(): bool
    {
        return $this->roster->reusable && $this->install->reusable;
    }
}
