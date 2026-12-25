<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Contract\ArchitectureJudgement;

use Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\HypotheticalProject;

/** Runs the configured layer policy over classes and links that exist nowhere on disk. */
interface ArchitectureJudgementInterface
{
    /** Each call is a run of its own: nothing it prepared outlives it. */
    public function judge(HypotheticalProject $project): JudgedArchitecture;
}
