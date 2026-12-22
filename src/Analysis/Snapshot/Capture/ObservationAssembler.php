<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Capture;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Observation\GraphObservation;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypeSourceInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentCaptureInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentEvidence;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\ExternalAnswerUnavailable;
use Qualimetrix\Analysis\Run\Contract\Observation\ObservationRequest;
use Qualimetrix\Analysis\Run\Contract\Observation\RunEvidence;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\AnalysisObservation;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\CaptureRefusal;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\CaptureScope;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallSessionInterface;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\ObservationAssemblerInterface;

/** @phpstan-import-type Schedule from RunEvidence */
final readonly class ObservationAssembler implements ObservationAssemblerInterface
{
    public function assemble(
        RunEvidence $run,
        CaptureScope $scope,
        ObservationRequest $request,
        InstallSessionInterface $install,
    ): AnalysisObservation|CaptureRefusal {
        if (!$scope->covers($run->roster)
            || !$install->matches($request->spelling, $run->policy)
            || !$run->isCurrent()
        ) {
            return self::refusal($install, CaptureRefusal::Binding);
        }
        try {
            return $this->capture($run, $scope, $request, $install);
        } catch (ExternalAnswerUnavailable) {
            return self::refusal($install, CaptureRefusal::Installation);
        }
    }

    private static function refusal(InstallSessionInterface $install, CaptureRefusal $reason): CaptureRefusal
    {
        return $install->limitExceeded() ? CaptureRefusal::InstallationLimit : $reason;
    }

    private function capture(
        RunEvidence $run,
        CaptureScope $scope,
        ObservationRequest $request,
        InstallSessionInterface $install,
    ): AnalysisObservation|CaptureRefusal {
        $schedule = $run->assignment;
        unset($schedule['binding']);
        $reference = $this->assignments($run, $request, $schedule, $install->reference());
        if ($reference === null) {
            return CaptureRefusal::Assignments;
        }
        $lookups = $run->graphLookups();
        if ($lookups === null) {
            return CaptureRefusal::Replay;
        }
        $proof = $install->seal($lookups, $run->roster->retries);
        if ($proof === null) {
            return self::refusal($install, CaptureRefusal::Installation);
        }
        $closed = new ClosedInstall($proof);
        $graph = GraphObservation::capture($run->input, $closed, $request->maxEntries, $request->maxBytes);
        if ($graph === null) {
            return CaptureRefusal::Graph;
        }
        // Context coverage requires the accepted graph instance on both passes.
        $replay = $this->assignments($run, $request, $schedule, $closed);
        if ($replay === null || !$closed->exhausted() || !$reference->equivalentTo($replay)
            || !$run->isCurrent()
        ) {
            return CaptureRefusal::Replay;
        }

        return new AnalysisObservation($scope, $run->roster, $graph, $replay, $schedule, $proof);
    }

    /** @param Schedule $schedule */
    private function assignments(
        RunEvidence $run,
        ObservationRequest $request,
        array $schedule,
        ExternalSupertypeSourceInterface $source,
    ): ?AssignmentEvidence {
        if (!$run->policy instanceof AssignmentCaptureInterface) {
            return null;
        }

        return $run->policy->captureAssignments(
            $run->assignment['binding'],
            $run->graph,
            $source,
            $run->roster->scope,
            $schedule,
            $request->maxEntries,
            $request->maxBytes,
        );
    }
}
