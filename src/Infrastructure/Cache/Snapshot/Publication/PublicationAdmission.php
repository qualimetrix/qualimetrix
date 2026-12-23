<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Publication;

use Qualimetrix\Analysis\Snapshot\Contract\Retention\AdmissionInterface;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\Capacity\Limits;
use Qualimetrix\Analysis\Snapshot\Contract\Retention\Refusal;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Bounds\LedgerLimits;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\LedgerInventory;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\Publication;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\Registration;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Maintenance\PublicationProgress;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Maintenance\PublicationWork;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootFailure;
use Qualimetrix\Infrastructure\Cache\Snapshot\Root\RootRefusal;

/** Prepare a detached before-link image. No authority to publish or execute its removals. */
final readonly class PublicationAdmission
{
    public function __construct(private AdmissionInterface $policy, private Limits $limits) {}

    /** The complete string is available before reservation. No charge is estimated from the maximum. */
    public function preflight(LedgerInventory $inventory, Registration $proposed, string $scope, int $length): void
    {
        if ($length < 1 || $length > min($proposed->maximum, $this->limits->maxRecordBytes, 1_048_576)) {
            throw new RootFailure(RootRefusal::Limit);
        }
        $charges = PublicationCharges::preview($inventory, $proposed, $scope, $length);
        $decision = $this->policy->admit($charges->projects, $charges->proposal, $this->limits);
        if ($decision->refusal !== null || $decision->removals !== [] || $decision->directories !== []) {
            throw new RootFailure(RootRefusal::Limit);
        }
    }

    /** This writer has no authority to remove files or empty projects. */
    public function withoutRemovals(LedgerInventory $inventory, int $transaction, Publication $candidate): ?LedgerInventory
    {
        $next = $this->prepare($inventory, $transaction, $candidate);
        if ($next instanceof Refusal || $next->work?->files !== [] || $next->work->directories !== []) {
            return null;
        }

        return $next;
    }

    public function prepare(LedgerInventory $inventory, int $transaction, Publication $candidate): LedgerInventory|Refusal
    {
        self::requireBound($inventory);
        $charges = PublicationCharges::bound($inventory, $transaction, $candidate);
        if (\count($inventory->records) >= LedgerLimits::RECORDS) {
            throw new RootFailure(RootRefusal::Limit);
        }
        $decision = $this->policy->admit($charges->projects, $charges->proposal, $this->limits);
        if ($decision->refusal !== null) {
            return $decision->refusal;
        }
        $work = new PublicationWork('before', $candidate->claim->project, $candidate->order, $decision->removals, $decision->directories);
        // One revision to prepare, plus one abort for each other reservation.
        $needed = \count($inventory->reservations) + $work->header->remainingRevisions();
        if ($inventory->header->revision > \PHP_INT_MAX - $needed) {
            throw new RootFailure(RootRefusal::Limit);
        }

        return PublicationProgress::prepare($inventory, $transaction, $candidate, $work);
    }

    private static function requireBound(LedgerInventory $inventory): void
    {
        if ($inventory->work !== null) {
            throw new RootFailure(RootRefusal::Incomplete);
        }
        foreach ($inventory->projects as $project) {
            if ($project->inode === null) {
                throw new RootFailure(RootRefusal::Incomplete);
            }
        }
        foreach ($inventory->reservations as $reservation) {
            if ($reservation->phase !== 'bound') {
                throw new RootFailure(RootRefusal::Incomplete);
            }
        }
    }
}
