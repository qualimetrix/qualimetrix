<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\ArchitectureJudgement;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphBuilderInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricRepositoryFactoryInterface;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Finding\Contract\RuleConfigurationInterface;
use Qualimetrix\Analysis\Finding\Contract\RuleExecutionInterface;
use Qualimetrix\Analysis\Finding\Contract\RuleExecutionResult;
use Qualimetrix\Analysis\Finding\Contract\RulePublicationInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitectureChannels;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\HypotheticalPolicyInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\HypotheticalProject;
use Qualimetrix\Analysis\Run\Contract\ArchitectureJudgement\ArchitectureJudgementInterface;
use Qualimetrix\Analysis\Run\Contract\ArchitectureJudgement\JudgedArchitecture;
use Qualimetrix\Core\Symbol\MetricSubject;

/** The part of a run that follows collection, for the rules that judge the layer policy. */
final readonly class ArchitectureJudgement implements ArchitectureJudgementInterface
{
    public function __construct(
        private DependencyGraphBuilderInterface $graphBuilder,
        private HypotheticalPolicyInterface $policy,
        private MetricRepositoryFactoryInterface $metrics,
        private RuleConfigurationInterface $ruleConfiguration,
        private RuleExecutionInterface $rules,
        private RulePublicationInterface $publication,
    ) {}

    public function judge(HypotheticalProject $project): JudgedArchitecture
    {
        $graph = $this->graphBuilder->build($project->dependencies, $project->declarations)->graph;
        $this->ruleConfiguration->captureExcludedFindings();
        try {
            $layers = $this->policy->prepare($project, $graph);
            $analysed = $project->asAnalysed();
            if ($analysed !== $project) {
                $graph = $this->graphBuilder->build($analysed->dependencies, $analysed->declarations)->graph;
            }
            [$findings, $suppressed] = $this->findings($this->context($analysed, $graph));
        } finally {
            $this->policy->reset();
        }

        return new JudgedArchitecture($findings, $suppressed, $layers);
    }

    /** The class walk reads its population from the metrics, so every declaration is registered with none. */
    private function context(HypotheticalProject $project, DependencyGraphInterface $graph): AnalysisContext
    {
        $metrics = $this->metrics->create();
        foreach ($project->declarations as $declaration) {
            $metrics->addSubject(
                MetricSubject::declaration($declaration->declaration),
                new MetricBag(),
                $declaration->declaration->file,
                null,
            );
        }

        // The project is whole by construction, so the default scope is the measured one.
        return new AnalysisContext($metrics, $graph);
    }

    /** @return array{list<Finding>, list<Finding>} */
    private function findings(AnalysisContext $context): array
    {
        $findings = $suppressed = [];
        foreach (ArchitectureChannels::EXPECTATION_PRODUCERS as $producer) {
            $result = $this->rules->execute($context, $producer);
            $removed = self::removedByNamespace($result);
            foreach ($this->publication->publishable($result->produced) as $finding) {
                if (!\in_array($finding->channel()->code, ArchitectureChannels::EXPECTATION_PRODUCERS, true)) {
                    continue;
                }
                if (\in_array($finding, $removed, true)) {
                    $suppressed[] = $finding;
                } else {
                    $findings[] = $finding;
                }
            }
        }

        return [$findings, $suppressed];
    }

    /**
     * The published list also lacks what `suppress_paths` removed. A class
     * without a file cannot match a path, so those findings stay.
     *
     * @return list<Finding>
     */
    private static function removedByNamespace(RuleExecutionResult $result): array
    {
        $removed = [];
        foreach ($result->exclusions->excludedFindings as $index => $finding) {
            if (!$result->exclusions->attributions[$index]->isPathExclusion) {
                $removed[] = $finding;
            }
        }

        return $removed;
    }
}
