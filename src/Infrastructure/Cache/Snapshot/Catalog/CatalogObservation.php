<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Catalog;

use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\LedgerInventory;

/** Historical metadata only. In particular, a bound stage may still be growing. */
final readonly class CatalogObservation
{
    public function __construct(public LedgerInventory $inventory) {}
}
