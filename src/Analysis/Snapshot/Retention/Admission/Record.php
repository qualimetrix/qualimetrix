<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Retention\Admission;

use Qualimetrix\Analysis\Snapshot\Retention\HistoryEntry;

final readonly class Record extends Charge
{
    public function __construct(public HistoryEntry $entry, int $bytes)
    {
        parent::__construct($entry->category, $bytes);
    }
}
