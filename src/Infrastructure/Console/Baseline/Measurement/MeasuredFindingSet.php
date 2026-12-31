<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Baseline\Measurement;

use LogicException;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Run\Contract\Configuration\RunConfiguration;

use Qualimetrix\Analysis\Run\Contract\Pipeline\AnalysisPipelineInterface;
use Qualimetrix\Analysis\Run\Contract\Pipeline\AnalysisResult;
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
        $matches = [];
        $projection = $this->projector->project(
            $result->findings(),
            $result->directives->suppressions,
            $options,
            $result->populationPublication ?? throw new LogicException('Measured finding projection requires captured channel publication'),
            observeNamespace: $subject === null ? null : static function (Finding $finding, string $pattern) use ($subject, &$matches): void {
                if (self::isControl($finding, $subject)) {
                    $matches[spl_object_id($finding)] = ': ' . $pattern;
                }
            },
        );
        $removals = $subject === null ? [] : self::removals($subject, $result, $projection->removedByStage, $matches);

        return new MeasuredAnalysisRun($result, $projection->measuredFindings, $removals);
    }

    /**
     * @param array<string, list<Finding>> $stages
     * @param array<int, string> $matches
     *
     * @return array<string, string>
     */
    private static function removals(string $subject, AnalysisResult $result, array $stages, array $matches): array
    {
        $removals = [];
        foreach ($stages as $stage => $removed) {
            foreach ($removed as $finding) {
                if (self::isControl($finding, $subject)) {
                    $removals[$finding->channel()->code] = $stage . ($matches[spl_object_id($finding)] ?? '');
                }
            }
        }
        $ledger = $result->ruleExecution?->exclusions;
        if ($ledger === null) {
            return $removals;
        }
        foreach ($ledger->excludedFindings as $index => $finding) {
            if (self::isControl($finding, $subject)) {
                $attribution = $ledger->attributions[$index];
                $removals[$finding->channel()->code] = self::ruleExclusion($attribution->matchedPatterns, $attribution->matchedChannelPatterns);
            }
        }

        return $removals;
    }

    /**
     * @param list<\Qualimetrix\Core\Pattern\SelectorDefinition> $ordinary
     * @param list<array{selector: string, pattern: \Qualimetrix\Core\Pattern\SelectorDefinition}> $channels
     */
    private static function ruleExclusion(array $ordinary, array $channels): string
    {
        $patterns = array_map(static fn($pattern): string => 'suppress_namespaces: ' . $pattern->display(), $ordinary);
        foreach ($channels as $pair) {
            $patterns[] = 'suppress_namespace_channels: ' . $pair['selector'] . ' ' . $pair['pattern']->display();
        }
        return 'rule: ' . implode(', ', $patterns);
    }

    private static function isControl(Finding $finding, string $subject): bool
    {
        return $finding->occurrenceKey === null && $finding->dependencyTarget === null && $finding->subject->toCanonical() === $subject;
    }
}
