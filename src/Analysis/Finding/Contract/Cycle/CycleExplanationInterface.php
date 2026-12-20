<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Finding\Contract\Cycle;

/** Immutable cycle evidence. Expand paths only for findings selected for display. */
interface CycleExplanationInterface
{
    /** Same key within a report implies identical heading and shared advice. Null keeps the original grouping. */
    public function groupingKey(): ?string;

    /** Additional dependency or direction detail; empty when the message already identifies the edge. */
    public function label(): string;

    /** Describes the component independently of which findings survived projection. */
    public function heading(): string;

    public function individualAdvice(): ?string;

    public function sharedAdvice(): string;

    /** Bounded, deterministic key covering grouping and all presentation inputs without rendering the path. */
    public function comparisonKey(): string;
}
