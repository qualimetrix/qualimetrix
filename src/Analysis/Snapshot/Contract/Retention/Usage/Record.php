<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Contract\Retention\Usage;

use Qualimetrix\Analysis\Snapshot\Contract\Retention\History\HistoryEntry;
use Qualimetrix\Analysis\Snapshot\Retention\Charge;

final readonly class Record extends Charge
{
    public function __construct(public HistoryEntry $entry, int $bytes)
    {
        parent::__construct($entry->category, $bytes);
    }
}
