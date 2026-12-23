<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Pipeline;

use LogicException;
use Qualimetrix\Analysis\Run\Configuration\ProjectScopeCoverage;
use Qualimetrix\Analysis\Run\Contract\Observation\ObservationRequest;
use Qualimetrix\Analysis\Run\Contract\Observation\RunEvidence;
use Qualimetrix\Analysis\Run\Contract\Observation\RunTransferInterface;
use Qualimetrix\Analysis\Run\Contract\Pipeline\MeasuredRunResult;
use Qualimetrix\Analysis\Run\Observation\ObservedPreparation;
use Qualimetrix\Analysis\Run\Observation\Roster\RosterCapture;
use Qualimetrix\Analysis\Run\Preparation\PreparedRun;

/** Single consumer; the preparation controller retains exclusive release authority. */
final class RunTransfer implements RunTransferInterface
{
    private function __clone() {}

    public function __construct(
        private ?PreparedRun $prepared,
        private ?ObservedPreparation $owner,
        private readonly int $maxEntries,
        private readonly int $maxBytes,
        private ?MeasuredRunResult $measured,
    ) {}

    public function __serialize(): never
    {
        throw new LogicException('A live observation cannot be serialized.');
    }

    public static function controller(ObservationRequest $request): ObservedPreparation
    {
        return new ObservedPreparation($request->attempts, $request->maxEntries, $request->spelling, [
            'maxEntries' => $request->maxEntries,
            'maxBytes' => $request->maxBytes,
        ], $request->onOutcomes);
    }

    public function take(): ?RunEvidence
    {
        $run = $this->prepared;
        $scope = $this->measured?->projectScope;
        $this->measured = null;
        $this->prepared = null;
        if ($run === null || $this->owner === null || $scope === null) {
            return null;
        }
        if (!ProjectScopeCoverage::admits($scope, $this->maxEntries, $this->maxBytes)) {
            return null;
        }

        $evidence = RosterCapture::forTransfer($run, $this->owner, $this->maxEntries, $this->maxBytes);

        return $evidence !== null && $scope->judgement() === $evidence->roster->scope ? $evidence : null;
    }

    public function close(): void
    {
        $this->prepared = null;
        $this->measured = null;
        $owner = $this->owner;
        $this->owner = null;
        $owner?->abort();
    }
}
