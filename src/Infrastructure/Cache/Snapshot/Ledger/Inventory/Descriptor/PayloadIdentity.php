<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\Descriptor;

use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Bounds\LedgerFields;

/** Identical bytes can belong to distinct snapshot publications. */
final readonly class PayloadIdentity
{
    public const int MAX_BYTES = 1 << 40;
    public int $length;
    public string $digest;
    public string $snapshot;

    public function __construct(mixed $length, mixed $digest, mixed $snapshot)
    {
        $this->length = LedgerFields::number($length, 1, self::MAX_BYTES);
        $this->digest = LedgerFields::hex($digest);
        $this->snapshot = LedgerFields::hex($snapshot);
    }
}
