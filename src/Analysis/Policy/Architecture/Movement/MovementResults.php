<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Movement;

use Qualimetrix\Analysis\Policy\Architecture\Contract\Movement\MovementStatus;
use Qualimetrix\Analysis\Policy\Architecture\Movement\Comparison\ComparisonResult;

/** Shared by preparation and both event producers for one rule execution. */
final class MovementResults
{
    private ?ComparisonResult $result = null;

    public function current(): ?ComparisonResult
    {
        return $this->result;
    }

    public function publish(ComparisonResult $result): MovementStatus
    {
        $this->result = $result;

        return $result->status;
    }

    public function clear(): void
    {
        $this->result = null;
    }
}
