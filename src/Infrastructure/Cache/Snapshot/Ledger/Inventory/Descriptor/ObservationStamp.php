<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Inventory\Descriptor;

use Qualimetrix\Infrastructure\Cache\Snapshot\Ledger\Bounds\LedgerFields;

final readonly class ObservationStamp
{
    public string $scope;
    public string $compatibility;
    public string $roster;
    public string $configuration;
    public int $start;
    public int $end;
    public int $schema;

    public function __construct(mixed $scope, mixed $compatibility, mixed $roster, mixed $configuration, mixed $start, mixed $end, mixed $schema)
    {
        $this->scope = LedgerFields::hex($scope);
        $this->compatibility = LedgerFields::hex($compatibility);
        $this->roster = LedgerFields::hex($roster);
        $this->configuration = LedgerFields::hex($configuration);
        $this->start = LedgerFields::number($start, 0);
        $this->end = LedgerFields::number($end, $this->start);
        $this->schema = LedgerFields::number($schema);
    }
}
