<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Query\Metrics\Join;

/** Project each classified occurrence once, before the metric filter selects rows. */
interface OccurrenceRanking
{
    public function observe(int $ordinal, string $source, string $target, ?string $reason): string;

    public function countFor(string $subject): int;

    /** @return array<string,mixed> */
    public function preview(string $subject): array;

    /**
     * @param array<string,true> $eligible
     * @param array<string,true> $missing
     * @param array<string,true> $nonfinite
     *
     * @return array<string,mixed>
     */
    public function summary(array $eligible, array $missing, array $nonfinite): array;
}
