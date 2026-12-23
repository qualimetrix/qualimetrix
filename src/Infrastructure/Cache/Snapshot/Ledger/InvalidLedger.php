<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Ledger;

use RuntimeException;

/**
 * @qmx-threshold coupling.class-rank 7.410040 -- Physical framing, inventory, registration and maintenance checks share one private refusal without disclosing record contents.
 */
final class InvalidLedger extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Invalid snapshot ledger.');
    }
}
