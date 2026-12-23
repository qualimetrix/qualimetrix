<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory;

use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Bounds\LedgerFields;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\Descriptor\ObservationStamp;
use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\Descriptor\PayloadIdentity;

/** Both a committed record and an exact candidate have these facts. */
final readonly class Publication
{
    public int $order;
    public int $inode;
    public int $epoch;

    public function __construct(
        public PublicationClaim $claim,
        public ObservationStamp $observation,
        public PayloadIdentity $payload,
        mixed $order,
        mixed $inode,
        mixed $epoch,
    ) {
        $this->order = LedgerFields::number($order, 1, LedgerFields::MAX_TRANSACTION);
        $this->inode = LedgerFields::inode($inode);
        $this->epoch = LedgerFields::number($epoch, 0);
    }
}
