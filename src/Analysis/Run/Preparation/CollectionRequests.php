<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Preparation;

/** Snapshot reconciliation and live policy share parser reads but have independent admission. */
final readonly class CollectionRequests
{
    public function __construct(public ?CollectionAttempts $roster, public ?RootCheck $roots) {}
}
