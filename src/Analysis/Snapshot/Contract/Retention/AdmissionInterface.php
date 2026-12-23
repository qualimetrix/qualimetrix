<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Contract\Retention;

use Qualimetrix\Analysis\Snapshot\Contract\Retention\Capacity\Limits;

interface AdmissionInterface
{
    /**
     * Judge a sealed publication against a reconciled inventory.
     *
     * @param list<ProjectUsage> $projects Include empty directories and all reservations except the proposal's own.
     */
    public function admit(array $projects, Proposal $proposal, Limits $limits): Decision;
}
