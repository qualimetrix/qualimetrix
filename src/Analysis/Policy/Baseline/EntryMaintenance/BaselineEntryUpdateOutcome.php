<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Baseline\EntryMaintenance;

use Qualimetrix\Analysis\Finding\Contract\Channel\AcceptedLevel;
use Qualimetrix\Analysis\Policy\Baseline\Contract\Entry\BaselineEntry;
use Qualimetrix\Analysis\Policy\Baseline\Contract\Entry\BaselineIdentity;

use Qualimetrix\Analysis\Policy\Baseline\Contract\Entry\EntrySelector;

/**
 * What happened to one entry during a `baseline:update` run.
 */
final readonly class BaselineEntryUpdateOutcome
{
    public ?string $comparisonStatus;
    public ?string $reasonCode;

    /** @param array{code?: ?string, status?: string} $reason */
    private function __construct(
        public BaselineIdentity $identity,
        public BaselineUpdateDisposition $disposition,
        public ?BaselineUpdateRefusalReason $refusalReason = null,
        array $reason = [],
        public ?AcceptedLevel $previousLevel = null,
        public ?AcceptedLevel $currentLevel = null,
        public ?EntrySelector $selector = null,
    ) {
        $this->comparisonStatus = $reason['status'] ?? null;
        $this->reasonCode = $reason['code'] ?? null;
    }

    public static function accepted(BaselineIdentity $identity): self
    {
        return new self($identity, BaselineUpdateDisposition::Accepted);
    }

    public static function reRecorded(BaselineEntry $previous, BaselineEntry $current): self
    {
        return new self(
            $previous->identity,
            BaselineUpdateDisposition::ReRecorded,
            previousLevel: new AcceptedLevel($previous->magnitudes, $previous->count),
            currentLevel: new AcceptedLevel($current->magnitudes, $current->count),
        );
    }

    public static function removedWithItsPopulation(BaselineEntry $entry): self
    {
        return self::removed($entry, BaselineCleanupReason::ExclusionsRemovedPopulation);
    }

    public static function removedAsStale(BaselineEntry $entry): self
    {
        return self::removed($entry, BaselineCleanupReason::Stale);
    }

    private static function removed(BaselineEntry $entry, BaselineCleanupReason $reason): self
    {
        return new self(
            $entry->identity,
            BaselineUpdateDisposition::Removed,
            reason: ['code' => $reason->value],
            selector: $entry->selector(),
        );
    }

    public static function updated(BaselineIdentity $identity): self
    {
        return new self($identity, BaselineUpdateDisposition::Updated);
    }

    public static function unchanged(BaselineIdentity $identity): self
    {
        return new self($identity, BaselineUpdateDisposition::Unchanged);
    }

    public static function notCompared(BaselineIdentity $identity, string $reasonCode, string $comparisonStatus = 'not-compared'): self
    {
        return new self($identity, BaselineUpdateDisposition::NotCompared, reason: ['code' => $reasonCode, 'status' => $comparisonStatus]);
    }

    public static function refused(BaselineIdentity $identity, BaselineUpdateRefusalReason $reason): self
    {
        return new self($identity, BaselineUpdateDisposition::Refused, $reason);
    }

    public static function skipped(BaselineIdentity $identity, ?string $reasonCode = null): self
    {
        return new self($identity, BaselineUpdateDisposition::Skipped, reason: ['code' => $reasonCode]);
    }
}
