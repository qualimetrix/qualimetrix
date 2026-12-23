<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Format;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Observation\GraphObservation;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentEvidence;
use Qualimetrix\Analysis\Run\Contract\Observation\RosterRecords;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallEvidence;

/**
 * Internal evidence for queries and freshness. Private filesystem facts stay here.
 *
 * @phpstan-import-type Projection from RosterRecords
 */
final readonly class LoadedSnapshot
{
    /**
     * @param list<mixed> $scope
     * @param Projection $roster
     * @param array{bool, bool, list<string>|null} $schedule
     */
    public function __construct(
        public Publication $publication,
        public array $scope,
        public array $roster,
        public array $schedule,
        public InstallEvidence $install,
        public GraphObservation $graph,
        public AssignmentEvidence $assignments,
    ) {}
}
