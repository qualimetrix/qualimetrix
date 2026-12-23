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

    public static function candidate(
        LedgerHeader $header,
        PublicationClaim $claim,
        int $inode,
        ObservationStamp $stamp,
        int $length,
        string $digest,
        int $epoch,
    ): self {
        $order = $header->orders + 1;
        $token = self::locator($header->generation, $claim, $stamp, $order, $epoch, $length, $digest);

        return new self($claim, $stamp, new PayloadIdentity($length, $digest, $token), $order, $inode, $epoch);
    }

    public function matchesLocator(string $generation): bool
    {
        return $this->payload->snapshot === self::locator(
            $generation,
            $this->claim,
            $this->observation,
            $this->order,
            $this->epoch,
            $this->payload->length,
            $this->payload->digest,
        );
    }

    private static function locator(
        string $generation,
        PublicationClaim $claim,
        ObservationStamp $stamp,
        int $order,
        int $epoch,
        int $length,
        string $digest,
    ): string {
        // All text fields exclude LF and only an absent pin can be empty.
        return hash('sha256', implode("\n", [
            'qmx-publication-v1', $generation, $claim->project, $claim->category, $claim->pin ?? '',
            $order, $epoch, $stamp->scope, $stamp->compatibility, $stamp->roster, $stamp->configuration,
            $stamp->start, $stamp->end, $stamp->schema, $length, $digest,
        ]));
    }
}
