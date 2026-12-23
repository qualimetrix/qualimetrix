<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Ledger;

/** Hard representation bounds, independent of the lower admission quotas. */
final class LedgerLimits
{
    public const int PROJECTS = 1_024;
    public const int RECORDS = 10_000;
    public const int RESERVATIONS = 32;
    public const int LINE_BYTES = 2_048;
    public const int DOCUMENT_BYTES = 24 * 1024 * 1024;
}
