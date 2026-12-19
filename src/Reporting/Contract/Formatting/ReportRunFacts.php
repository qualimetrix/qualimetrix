<?php

declare(strict_types=1);

namespace Qualimetrix\Reporting\Contract\Formatting;

/** Invocation facts that cannot be inferred from the visible findings. */
final readonly class ReportRunFacts
{
    public function __construct(
        public bool $scopedReporting = false,
        public bool $hasDeclaredLayers = false,
    ) {}
}
