<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Contract\Storage;

use Qualimetrix\Analysis\Snapshot\Format\LoadedSnapshot;
use Qualimetrix\Analysis\Snapshot\Format\SnapshotSummary;

/** @phpstan-import-type Summary from SnapshotSelection */
final readonly class ValidationSummary
{
    public bool $compatible;
    public bool $valid;

    /** @param Summary $summary */
    private function __construct(public array $summary, public string $build)
    {
        $this->compatible = true;
        $this->valid = true;
    }

    public static function verified(LoadedSnapshot $snapshot): self
    {
        return new self(SnapshotSummary::describe($snapshot->publication, $snapshot), $snapshot->publication->build);
    }
}
