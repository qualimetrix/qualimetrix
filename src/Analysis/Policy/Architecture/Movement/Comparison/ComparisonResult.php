<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Movement\Comparison;

use Qualimetrix\Analysis\Policy\Architecture\Contract\Movement\MovementStatus;
use Qualimetrix\Analysis\Policy\Architecture\Movement\Pairing\PairingEntry;

final readonly class ComparisonResult
{
    /**
     * @param list<MoveObservation> $moves Includes unchanged assignments.
     * @param list<NewObservation> $additions
     * @param list<PairingEntry> $ambiguous
     */
    public function __construct(
        public MovementStatus $status,
        public array $moves = [],
        public array $additions = [],
        public array $ambiguous = [],
    ) {}
}
