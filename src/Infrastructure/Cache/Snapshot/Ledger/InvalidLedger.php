<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Ledger;

use RuntimeException;

/**
 * @qmx-threshold coupling.class-rank 8.000475 -- Framing, inventory, publication and maintenance checks share one private refusal across reads and writes.
 */
final class InvalidLedger extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Invalid snapshot ledger.');
    }
}
