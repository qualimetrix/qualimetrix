<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Ledger;

use RuntimeException;

/**
 * @qmx-threshold coupling.class-rank 7.984781 -- Framing, inventory, publication and maintenance checks share one private refusal across ordinary and interrupted reads.
 */
final class InvalidLedger extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Invalid snapshot ledger.');
    }
}
