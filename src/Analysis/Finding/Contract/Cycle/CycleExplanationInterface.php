<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Finding\Contract\Cycle;

/** Immutable cycle evidence. Expand paths only for findings selected for display. */
interface CycleExplanationInterface
{
    /** Same key within a report implies identical heading and shared advice. Null keeps the original grouping. */
    public function groupingKey(): ?string;

    /** Direction and number of distinct class pairs. */
    public function label(): string;

    /** Identifies the view and all members, including those outside report scope. */
    public function heading(): string;

    public function individualAdvice(): ?string;

    public function sharedAdvice(): string;

    /** Bounded, deterministic key covering grouping and all presentation inputs without rendering the path. */
    public function comparisonKey(): string;
}
