<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Contract\Movement;

use Qualimetrix\Analysis\Policy\Architecture\Contract\Movement\MovementStatus;

/** Reprojection must use the exact request that supplied the comparison. */
final readonly class MovementOutcome
{
    public function __construct(public MovementRequest $request, public MovementStatus $status) {}
}
