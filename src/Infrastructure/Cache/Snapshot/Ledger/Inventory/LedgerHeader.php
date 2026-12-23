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

    public function nextTransaction(): self
    {
        $transaction = self::increment($this->transactions, LedgerFields::MAX_TRANSACTION);

        return new self($this->generation, self::increment($this->revision), $transaction, $this->orders);
    }

    public function nextOrder(): self
    {
        $order = self::increment($this->orders, $this->transactions);

        return new self($this->generation, self::increment($this->revision), $this->transactions, $order);
    }

    public function advance(): self
    {
        return new self($this->generation, self::increment($this->revision), $this->transactions, $this->orders);
    }

    private static function increment(int $current, int $limit = \PHP_INT_MAX): int
    {
        // Check before addition so an exhausted revision cannot become a float.
        return LedgerFields::number($current, 0, $limit - 1) + 1;
    }
}
