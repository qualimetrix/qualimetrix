<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory;

use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Bounds\LedgerFields;

final readonly class LedgerHeader
{
    public string $generation;
    public int $revision;
    public int $transactions;
    public int $orders;

    public function __construct(mixed $generation, mixed $revision, mixed $transactions, mixed $orders)
    {
        $this->generation = LedgerFields::hex($generation, 32);
        $this->transactions = LedgerFields::number($transactions, 0, LedgerFields::MAX_TRANSACTION);
        $this->orders = LedgerFields::number($orders, 0, $this->transactions);
        $this->revision = LedgerFields::number($revision, $this->transactions + $this->orders);
    }
}
