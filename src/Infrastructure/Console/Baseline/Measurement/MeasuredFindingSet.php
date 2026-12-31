<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Baseline\Measurement;

use LogicException;
use Qualimetrix\Analysis\Policy\Baseline\Contract\Entry\BaselineIdentity;

use Qualimetrix\Analysis\Run\Contract\Configuration\RunConfiguration;
use Qualimetrix\Analysis\Run\Contract\Pipeline\AnalysisPipelineInterface;
use Qualimetrix\Infrastructure\Console\Baseline\MeasuredAnalysisRun;
use Qualimetrix\Reporting\FindingProjection\Contract\FindingProjectionOptions;
use Qualimetrix\Reporting\FindingProjection\FindingProjector;

final readonly class MeasuredFindingSet
{
    public function __construct(
        private AnalysisPipelineInterface $analyzer,
        private FindingProjector $projector,
    ) {}

    /**
     * @return list<\Qualimetrix\Analysis\Finding\Contract\Finding>
     */
    public function forRun(RunConfiguration $configuration, FindingProjectionOptions $options = new FindingProjectionOptions()): array
    {
        return $this->run($configuration, $options)->findings;
    }

    public function run(RunConfiguration $configuration, FindingProjectionOptions $options = new FindingProjectionOptions(), ?string $subject = null): MeasuredAnalysisRun
    {
        $result = $this->analyzer->analyze($configuration, explainSubject: $subject);
        $projection = $this->projector->project(
            $result->findings(),
            $result->directives->suppressions,
            $options,
            $result->populationPublication ?? throw new LogicException('Measured finding projection requires captured channel publication'),
        );
        $removals = [];
        if ($subject !== null) {
            foreach ($projection->removedByStage as $stage => $removed) {
                foreach ($removed as $finding) {
                    if ($finding->subject->toCanonical() === $subject) {
                        $removals[BaselineIdentity::forFinding($finding)->key()] = $stage;
                    }
                }
            }
            $ledger = $result->ruleExecution?->exclusions;
            if ($ledger === null) {
                return new MeasuredAnalysisRun($result, $projection->measuredFindings, $removals);
            }
            foreach ($ledger->excludedFindings as $index => $finding) {
                if ($finding->subject->toCanonical() === $subject) {
                    $attribution = $ledger->attributions[$index];
                    $patterns = [...$attribution->matchedPatterns, ...array_column($attribution->matchedChannelPatterns, 'pattern')];
                    $removals[BaselineIdentity::forFinding($finding)->key()] = 'rule: ' . implode(', ', array_map(static fn($pattern): string => $pattern->display(), $patterns));
                }
            }
        }

        return new MeasuredAnalysisRun($result, $projection->measuredFindings, $removals);
    }
}
