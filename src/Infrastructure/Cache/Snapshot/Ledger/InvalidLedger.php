<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Ledger;

use RuntimeException;

/**
 * @qmx-threshold coupling.class-rank 6.882506 -- Physical framing, inventory, wire and maintenance checks share one private refusal without disclosing record contents.
 */
final class InvalidLedger extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Invalid snapshot ledger.');
    }
}
