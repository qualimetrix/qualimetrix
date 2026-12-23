<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory;

use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Bounds\LedgerFields;

use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\InvalidLedger;

/** The project and protection claimed at registration survive publication. */
final readonly class PublicationClaim
{
    public string $project;
    public string $category;
    public ?string $pin;

    public function __construct(mixed $project, mixed $category, mixed $pin)
    {
        $this->project = LedgerFields::hex($project);
        if (!\in_array($category, ['automatic', 'explicit', 'pin'], true)) {
            throw new InvalidLedger();
        }
        if ($category === 'pin') {
            if (!\is_string($pin) || preg_match('/\A[\x20-\x7e]{1,128}\z/', $pin) !== 1) {
                throw new InvalidLedger();
            }
        } elseif ($pin !== null) {
            throw new InvalidLedger();
        }
        $this->category = $category;
        $this->pin = $pin;
    }

    public function pinKey(): ?string
    {
        return $this->pin === null ? null : $this->project . ':' . $this->pin;
    }
}
