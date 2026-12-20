<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Movement\Comparison;

use Qualimetrix\Analysis\Policy\Architecture\Movement\Pairing\PairingEntry;

final readonly class NewObservation
{
    /** @param array<string, string|false|null> $assignments False means unknown; null means certainly unassigned. */
    public function __construct(
        public PairingEntry $entry,
        public array $assignments,
    ) {}
}
