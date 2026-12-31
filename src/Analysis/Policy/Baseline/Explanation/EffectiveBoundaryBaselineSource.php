<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Baseline\Explanation;

use Qualimetrix\Analysis\Finding\Contract\Channel\AcceptedLevel;
use Qualimetrix\Analysis\Policy\Baseline\Contract\Entry\BaselineEntry;
use Qualimetrix\Analysis\Policy\Baseline\Contract\Entry\BaselineEntryMode;

use Qualimetrix\Analysis\Policy\Baseline\Contract\Entry\InertBaselineEntry;

/** The stored acceptance and its verdict, independently of current measurements. */
final readonly class EffectiveBoundaryBaselineSource
{
    private function __construct(
        public ?AcceptedLevel $accepted,
        public ?BaselineEntryMode $mode,
        public ?InertBaselineEntry $inert,
        public ?string $verdict,
        public ?string $reason,
    ) {}

    public static function applicable(BaselineEntry $entry, ?string $verdict, ?string $reason): self
    {
        return new self(new AcceptedLevel($entry->magnitudes, $entry->count), $entry->mode, null, $verdict, $reason);
    }

    /** The ceiling distinguishes a missing group from a present one. Both lack a comparison on failed input. */
    public function comparison(): ?string
    {
        return $this->verdict === 'unmeasured' && $this->reason === 'analysis-incomplete'
            ? 'not-compared' : $this->verdict;
    }

    public static function inert(InertBaselineEntry $entry): self
    {
        return new self(null, null, $entry, 'inert', null);
    }
}
