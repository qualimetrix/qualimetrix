<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory;

use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Bounds\LedgerFields;

use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\InvalidLedger;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\Descriptor\PayloadIdentity;

final readonly class Registration
{
    public int $transaction;
    public int $maximum;
    public ?int $inode;
    public string $phase;
    public string $leaf;

    public function __construct(
        public PublicationClaim $claim,
        mixed $transaction,
        mixed $maximum,
        mixed $inode,
        public ?Publication $intent = null,
    ) {
        $this->transaction = LedgerFields::number($transaction, 1, LedgerFields::MAX_TRANSACTION);
        $this->maximum = LedgerFields::number($maximum, 1, PayloadIdentity::MAX_BYTES);
        $this->inode = $inode === null ? null : LedgerFields::inode($inode);
        $this->leaf = \sprintf('.qmx-%012x', $this->transaction);
        if ($intent !== null) {
            $this->verifyCandidate($intent);
        }
        $this->phase = $intent !== null ? 'attempting' : ($this->inode === null ? 'reserved' : 'bound');
    }

    public function verifyCandidate(Publication $intent): void
    {
        if ($intent->inode !== $this->inode || $intent->payload->length > $this->maximum
            || $intent->claim->project !== $this->claim->project || $intent->claim->category !== $this->claim->category
            || $intent->claim->pin !== $this->claim->pin) {
            throw new InvalidLedger();
        }
    }
}
