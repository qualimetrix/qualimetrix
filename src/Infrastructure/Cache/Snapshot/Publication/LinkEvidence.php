<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Publication;

use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\LedgerInventory;

/** Historical evidence of the intended payload, never authorization to retire its stage. */
final readonly class LinkEvidence
{
    public function __construct(public LedgerInventory $inventory, public bool $linkedStage) {}
}
