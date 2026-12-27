<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Design\GodClass;

/**
 * Outcome of evaluating a single God Class criterion (WMC, LCOM, TCC, or class LOC)
 * against one class's metrics.
 *
 * A null match records why the criterion was left out of the denominator.
 */
final readonly class GodClassCriterionResult
{
    public function __construct(
        public ?bool $matched,
        public string $message,
    ) {}
}
