<?php

declare(strict_types=1);

namespace Qualimetrix\Reporting\FindingProjection;

use Closure;
use LogicException;

use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelDeclarationRegistryInterface;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelPublication;

use Qualimetrix\Analysis\Finding\Contract\Filter\ChannelFileScope;
use Qualimetrix\Analysis\Finding\Contract\Filter\FindingFilterStage;
use Qualimetrix\Analysis\Finding\Contract\Filter\PredicateFilterStage;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Population\JudgedPopulation;
use Qualimetrix\Analysis\Policy\Baseline\Document\BaselineLoader;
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
     * @param ?Closure(Finding, string): void $observeNamespace
     */
    public function project(array $findings, array $suppressions, FindingProjectionOptions $options, ChannelPublication $publication, array $matchedVersions = [], ?Closure $observeNamespace = null): FindingProjectionResult
    {
        [$ordinary, $events, $unfilterable] = $this->partition($findings, $options);
        $annotation = $this->annotationSuppression->apply($ordinary, $suppressions);
        $removed = [FindingFilterStage::Suppression->value => $options->annotationSuppressionDisabled ? [] : $annotation->suppressed];
        $groups = [$annotation->retained, $events, $annotation->suppressed];
        foreach (ConfiguredExclusionProjection::stages($options, $this->fileScope, $observeNamespace) as $stage) {
            $excluded = [];
            foreach ($groups as $index => $group) {
                if ($group === []) {
                    continue;
                }
                $outcome = $stage->apply($group);
                $groups[$index] = $outcome->findings;
                $excluded[] = $outcome->removed;
            }
            $removed[$stage->stage()->value] = array_merge(...$excluded);
        }
        [$findings, $events, $restored] = $groups;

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
            $findings = array_values([...$findings, ...self::restored($restored, $ceiling !== null)]);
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
     * @param list<Finding> $findings
     *
     * @return list<Finding>
     */
    private static function restored(array $findings, bool $hasBaseline): array
    {
        return $hasBaseline ? array_map(static fn(Finding $finding): Finding => $finding->reportedUncompared(null, 'suppressed-in-code'), $findings) : $findings;
    }

    /**
     * Configuration errors bypass all stages. Events pass only through
     * configured exclusions, between ordinary and inline-suppressed records.
     *
     * A channel declared by a
     * {@see \Qualimetrix\Analysis\Finding\Contract\ConfigurationValidatorInterface}
     * reports that the tool cannot do what the configuration asked. That is
     * not a judgement about the code, so it is not something a user is
     * entitled to filter out — and the promise is that *nothing* filters it:
     * not `@qmx-ignore`, not `suppress_paths` or `suppress_namespaces`, not a
     * baseline, not a report narrowed to a git range. The same options written
     * under a rule run earlier, inside rule execution, which exempts these
     * findings itself. Rule selection, also applied there, can remove one.
     *
     * Holding errors out until the final report keeps every stage from
     * hiding the cause of a failed check or measuring an inert baseline entry.
     *
     * @param list<Finding> $findings
     *
     * @return array{list<Finding>, list<Finding>, list<Finding>} Ordinary findings, change events and configuration errors.
     */
    private function partition(array $findings, FindingProjectionOptions $options): array
    {
        $ordinary = $events = $errors = [];
        foreach ($findings as $finding) {
            $declaration = $this->declarations->declarationFor($finding->channel());
            if ($declaration?->isConfigurationError() === true) {
                $errors[] = $finding;
            } elseif ($declaration?->isChangeEvent() === true) {
                $events[] = $finding;
            } else {
                $ordinary[] = $finding;
            }
        }

        if ($events !== [] && $options->gitScope?->movement === null) {
            throw new LogicException('Change events require a Git movement comparison.');
        }

        return [$ordinary, $events, $errors];
    }
}
