<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Contract\Capture;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Observation\GraphObservation;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentEvidence;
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
    ) {}

    public function hasReuseProof(): bool
    {
        return $this->roster->reusable && $this->install->reusable;
    }
}
