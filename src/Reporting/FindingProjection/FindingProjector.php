<?php

declare(strict_types=1);

namespace Qualimetrix\Reporting\FindingProjection;

use LogicException;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelDeclarationRegistryInterface;

use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelPublication;
use Qualimetrix\Analysis\Finding\Contract\Filter\ChannelFileScope;

use Qualimetrix\Analysis\Finding\Contract\Filter\FindingFilterStage;
use Qualimetrix\Analysis\Finding\Contract\Filter\PredicateFilterStage;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Population\JudgedPopulation;
use Qualimetrix\Analysis\Policy\Baseline\DocumentReading\BaselineLoader;
use Qualimetrix\Analysis\Policy\Baseline\EntryBinding\UnusedEntryAudit;
use Qualimetrix\Analysis\Policy\Inline\Contract\AnnotationSuppressionInterface;
use Qualimetrix\Analysis\Policy\Inline\Contract\Suppression\Suppression;
use Qualimetrix\Reporting\FindingProjection\Contract\FindingProjectionOptions;
use Qualimetrix\Reporting\FindingProjection\Contract\FindingProjectionResult;
use Qualimetrix\Reporting\FindingProjection\Contract\GitScopeQueryInterface;

/**
 * @qmx-threshold coupling.instability 0.88889 -- The ordered projection composes separate Inline, Baseline, and Git policies for a small incoming population. A further single-reader split would move the same policy vocabulary; the ceiling keeps added dependencies visible.
 */
final readonly class FindingProjector
{
    public function __construct(
        private AnnotationSuppressionInterface $annotationSuppression,
        BaselineLoader $baselineLoader,
        private ChannelDeclarationRegistryInterface $declarations,
        private GitScopeQueryInterface $gitScopeQuery,
        UnusedEntryAudit $unusedEntryAudit,
        private ChannelFileScope $fileScope,
    ) {
        $this->baselineProjection = new BaselineFindingProjection($baselineLoader, $declarations, $unusedEntryAudit);
    }

    private BaselineFindingProjection $baselineProjection;

    /**
     * Git keeps declared project-scoped channels, changed file locations,
     * and non-strict namespace or unlocated project aggregates. A project
     * subject with a file location (such as a duplication copy) is judged by
     * that copy's own file.
     *
     * @param list<Finding> $findings
     * @param array<string, list<Suppression>> $suppressions
     * @param array<string, string> $matchedVersions
     */
    public function project(array $findings, array $suppressions, FindingProjectionOptions $options, ChannelPublication $publication, array $matchedVersions = []): FindingProjectionResult
    {
        $unfilterable = $this->configurationErrors($findings);
        [$ordinary, $events] = $this->filterableFindings($findings, $options);
        $annotation = $this->annotationSuppression->apply($ordinary, $suppressions);
        $findings = [...$annotation->retained, ...$events];
        $restored = $annotation->suppressed;
        $removed = [FindingFilterStage::Suppression->value => $options->annotationSuppressionDisabled ? [] : $restored];

        foreach (ConfiguredExclusionProjection::stages($options, $this->fileScope) as $stage) {
            $outcome = $stage->apply($findings);
            $findings = $outcome->findings;
            $removed[$stage->stage()->value] = $outcome->removed;
            if ($restored !== []) {
                $restoredOutcome = $stage->apply(array_values($restored));
                $restored = $restoredOutcome->findings;
                $removed[$stage->stage()->value] = array_values([
                    ...$removed[$stage->stage()->value],
                    ...$restoredOutcome->removed,
                ]);
            }
        }

        if ($events !== []) {
            [$findings, $events] = $this->partitionEvents($findings);
        }
        $measured = $findings;
        $baselineScope = null;
        $ceiling = null;
        $unusedAuditPublished = true;
        $population = JudgedPopulation::empty();
        if ($options->baselineDocument !== null) {
            $baseline = $this->baselineProjection->project($findings, $options, $publication);
            $ceiling = $baseline['ceiling'];
            $population = $baseline['population'];
            $findings = $ceiling->result->findings;
            $removed[FindingFilterStage::Baseline->value] = $ceiling->result->removed;
            $baselineScope = $baseline['scope'];
            $unusedAuditPublished = $baseline['auditPublished'];
            $findings = [...$findings, ...$baseline['audit']];
        }

        if ($options->annotationSuppressionDisabled) {
            $findings = array_values([...$findings, ...$restored]);
        }

        $git = null;
        if ($options->gitScope !== null) {
            $git = $this->gitScopeQuery->resolve($options->gitScope);
            $pathSet = array_fill_keys($git->paths, true);
            $namespaceSet = array_fill_keys($git->namespaces, true);
            $filter = new GitScopeFindingFilter(
                $pathSet,
                $namespaceSet,
                $options->gitScope->includeParentNamespaces,
                $this->fileScope,
            );
            $outcome = (new PredicateFilterStage(FindingFilterStage::GitScope, $filter))->apply(array_values($findings));
            $findings = $outcome->findings;
            $removed[FindingFilterStage::GitScope->value] = $outcome->removed;
        }

        return new FindingProjectionResult(
            findings: array_values([...$findings, ...$events, ...$unfilterable]),
            annotationSuppression: $annotation,
            measuredFindings: array_values($measured),
            removedByStage: array_map(array_values(...), $removed),
            baselineScope: $baselineScope,
            ceilingOutcome: $ceiling,
            unusedAuditPublished: $unusedAuditPublished,
            population: $population,
            changedSites: $git?->changedSites($matchedVersions, array_column($unfilterable, 'code')),
        );
    }

    /**
     * The findings no stage of this projection is allowed to see.
     *
     * A channel declared by a
     * {@see \Qualimetrix\Analysis\Finding\Contract\ConfigurationValidatorInterface}
     * reports that the tool cannot do what the configuration asked. That is
     * not a judgement about the code, so it is not something a user is
     * entitled to filter out — and the promise is that *nothing* filters it:
     * not `@qmx-ignore`, not `suppress_paths` or `suppress_namespaces`, not a
     * baseline, not a report narrowed to a git range.
     *
     * Holding these findings out of the pipeline is the mechanism, rather
     * than a guard inside each stage, for two reasons. A guard has to be
     * remembered by every stage added later, and only the baseline stage ever
     * remembered it. And a guard that merely keeps the exit code non-zero
     * still lets the finding vanish from the report — the user then sees a
     * red build with no stated cause. Withheld findings rejoin the reported
     * set at the end, where {@see FindingProjectionResult::$findings} is the
     * list `check` gates on.
     *
     * They are deliberately absent from the measured set: a baseline can
     * never accept one, so recording one would only ever produce an inert
     * entry.
     *
     * @param list<Finding> $findings
     *
     * @return list<Finding>
     */
    private function configurationErrors(array $findings): array
    {
        return array_values(array_filter($findings, $this->isConfigurationError(...)));
    }

    /**
     * The complement of {@see configurationErrors()} — everything the stages
     * below are allowed to act on.
     *
     * @param list<Finding> $findings
     *
     * @return array{list<Finding>, list<Finding>} Ordinary findings and change events.
     */
    private function filterableFindings(array $findings, FindingProjectionOptions $options): array
    {
        $filterable = array_values(array_filter(
            $findings,
            fn(Finding $finding): bool => !$this->isConfigurationError($finding),
        ));
        [$ordinary, $events] = $this->partitionEvents($filterable);
        if ($events !== [] && $options->gitScope?->movement === null) {
            throw new LogicException('Change events require a Git movement comparison.');
        }

        return [$ordinary, $events];
    }

    /**
     * @param list<Finding> $findings
     *
     * @return array{list<Finding>, list<Finding>}
     */
    private function partitionEvents(array $findings): array
    {
        $ordinary = $events = [];
        foreach ($findings as $finding) {
            if ($this->declarations->declarationFor($finding->channel())?->isChangeEvent() === true) {
                $events[] = $finding;
            } else {
                $ordinary[] = $finding;
            }
        }

        return [$ordinary, $events];
    }

    private function isConfigurationError(Finding $finding): bool
    {
        return $this->declarations->declarationFor($finding->channel())?->isConfigurationError() === true;
    }
}
