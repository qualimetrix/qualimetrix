<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Baseline\Coverage;

use Qualimetrix\Analysis\Policy\Baseline\Contract\RecordedExclusions;
use Qualimetrix\Analysis\Policy\Baseline\Contract\RunCoverage;
use Qualimetrix\Analysis\Policy\Baseline\Contract\RunScope;
use Qualimetrix\Analysis\Policy\Baseline\RunCoverage\RunRuleCoverage;
use Qualimetrix\Analysis\ProjectManifest\Contract\ComposerManifestReaderInterface;
use Qualimetrix\Analysis\Run\Contract\Configuration\RunConfiguration;
use Qualimetrix\Analysis\Run\Contract\Discovery\ProjectTreeQueryInterface;
use Qualimetrix\Analysis\Run\Contract\Pipeline\MeasuredRunResult;
use Qualimetrix\Reporting\Coverage\ReportCoverage;
use Qualimetrix\Reporting\FindingProjection\Contract\FindingProjectionOptions;
use Qualimetrix\Reporting\Formatter\Text\CoverageNarrator;

/** Builds fresh comparison facts for baseline commands and check projection. */
final readonly class BaselineProjectionCoverage
{
    public function __construct(
        private ComposerManifestReaderInterface $composerReader,
        private ProjectTreeQueryInterface $projectTree,
        private RunRuleCoverage $ruleCoverage,
    ) {}

    public function withRunCoverage(
        FindingProjectionOptions $options,
        MeasuredRunResult $result,
        RunConfiguration $configuration,
    ): FindingProjectionOptions {
        if ($options->baselineDocument === null) {
            return $options;
        }

        return $options->withRunCoverage($this->forRun($result, $configuration), $this->ruleCoverage);
    }

    public function forRun(MeasuredRunResult $result, RunConfiguration $configuration): RunCoverage
    {
        return new RunCoverage(
            RunScope::record($configuration->paths, $configuration->projectRoot),
            $result->coverage,
            RecordedExclusions::fromRunConfiguration($configuration),
            $configuration->projectScope->universe,
            $this->composerReader->read($configuration->projectRoot)->psr4Roots(),
            $this->projectTree,
            $result->subjectCoverage,
        );
    }

    public function emptyScopeMessage(MeasuredRunResult $result): ?string
    {
        $coverage = $result->coverage;
        if (!$coverage->isIntentionallyEmpty()) {
            return null;
        }

        return CoverageNarrator::describe(new ReportCoverage(
            $coverage->discoveredFiles(),
            $coverage->analyzedFilesCount(),
            $coverage->generatedExcludedFilesCount(),
            $coverage->failedFilesCount(),
            excluded: $coverage->excludedCount(),
        ));
    }
}
