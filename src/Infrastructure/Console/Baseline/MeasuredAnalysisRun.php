<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Baseline;

use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Run\Contract\Pipeline\AnalysisResult;

/** Keeps findings and threshold overrides from the same analysis for baseline:explain. */
final readonly class MeasuredAnalysisRun
{
    /**
     * @param list<Finding> $findings
     * @param array<string, string> $removals Channel to exclusion for the requested subject without occurrence or edge
     */
    public function __construct(
        public AnalysisResult $result,
        public array $findings,
        public array $removals = [],
    ) {}
}
