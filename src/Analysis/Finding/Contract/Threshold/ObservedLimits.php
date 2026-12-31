<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Finding\Contract\Threshold;

/** The publisher can inspect the completed comparisons but cannot record another one. */
interface ObservedLimits
{
    public function bandFor(string $producer): ?DecisionBand;

    /** @return array{gate: string, reason: string, dataGap: bool}|null */
    public function failureFor(string $channel): ?array;

    /** @return 'below'|'warning'|'error'|null */
    public function evaluationFor(string $channel): ?string;
}
