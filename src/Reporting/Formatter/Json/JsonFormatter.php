<?php

declare(strict_types=1);

namespace Qualimetrix\Reporting\Formatter\Json;

use Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Evaluation\ComputedMetricValueAbsence;
use Qualimetrix\Analysis\Evidence\Prioritization\Debt\DebtCalculator;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Core\ProductIdentity;
use Qualimetrix\Core\SourceText\SourceBytes;
use Qualimetrix\Reporting\Contract\Formatting\FormatterContext;
use Qualimetrix\Reporting\Contract\Formatting\FormatterInterface;
use Qualimetrix\Reporting\Contract\Formatting\GroupBy;
use Qualimetrix\Reporting\Contract\Report\Report;
use Qualimetrix\Reporting\DrillDown\OutOfScopeFindings;
use Qualimetrix\Reporting\FormatOptions\FormatOptionKeysInterface;
use Qualimetrix\Reporting\FormatOptions\FormatOptionValue;
use Qualimetrix\Reporting\Formatter\Ordering\FindingSorter;
use Qualimetrix\Reporting\Publication\FormattedReport;
use Qualimetrix\Reporting\Publication\PublicationKind;
use Qualimetrix\Reporting\Publication\PublishedUtf8;

/**
 * Formats report as JSON with summary structure.
 *
 * Outputs health scores, worst offenders, and findings in a machine-readable
 * format suitable for AI agents, CI pipelines, and programmatic consumption.
 */
final class JsonFormatter implements FormatterInterface, FormatOptionKeysInterface
{
    private const DEFAULT_TOP_OFFENDERS = 10;

    public function __construct(
        private readonly DebtCalculator $debtCalculator,
        private readonly JsonHealthSection $healthSection,
        private readonly JsonOffenderSection $offenderSection,
        private readonly JsonFindingSection $findingSection,
    ) {}

    public function format(Report $report, FormatterContext $context): FormattedReport
    {
        $filteredFindings = $this->findingSection->sort($report->findings);

        $limit = $this->getViolationLimit($context);
        $outputFindings = $limit === null
            ? $filteredFindings
            : $this->findingSection->sort(\Qualimetrix\Reporting\Formatter\Ordering\FindingSorter::worstFirst($report->findings, $report->topIssues, $limit));

        $topN = $this->getTopN($context);

        $data = [
            'meta' => ProductIdentity::meta(gmdate('c')),
            'summary' => $this->buildSummary($report, $filteredFindings),
            'outOfScope' => $this->buildOutOfScope($report->selection->outOfScope),
            'coverage' => $report->coverage?->toArray(),
            ...($report->coverage?->movementFields() ?? []),
            'projectScope' => $report->projectScope?->toArray(),
            'configurationDiagnostics' => $report->configurationDiagnostics,
            'baseline' => $report->selection->baselineDocument(),
            ...$this->policyFields($report),
            'abstentions' => $this->populationDocument($report),
            ...$this->metricSections($report, $context, $topN),
            'violations' => $this->formatViolations($outputFindings, $context, $report),
            'violationsMeta' => [
                'total' => \count($filteredFindings),
                'shown' => \count($outputFindings),
                'limit' => $limit,
                'truncated' => $limit !== null && \count($filteredFindings) > $limit,
                'byRule' => $this->findingSection->countByRule($filteredFindings),
            ],
        ];

        if ($context->groupBy !== GroupBy::None) {
            $data['violationGroups'] = $this->buildFindingGroups(
                $outputFindings,
                $context,
                $report,
            );
        }

        $repairs = 0;
        $body = PublishedUtf8::encodeJsonObject($data, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES, $repairs);

        return new FormattedReport($body, $repairs);
    }

    /** @return array<string, mixed> */
    private function metricSections(Report $report, FormatterContext $context, int $topN): array
    {
        $reason = $report->health->metricsNotCollectedReason;
        if ($reason !== null) {
            return [
                'metrics' => null,
                'metricsNotCollectedReason' => $reason,
                'inheritanceDepthOutcomes' => [],
                'computedMetricOutcomes' => [],
                'health' => null,
                'worstNamespaces' => [],
                'worstClasses' => [],
                'topIssues' => [],
            ];
        }

        return [
            'inheritanceDepthOutcomes' => $report->inheritanceDepth->outcomes,
            'computedMetricOutcomes' => array_map(static fn(ComputedMetricValueAbsence $absence): array => [
                'metric' => $absence->metricName,
                'level' => $absence->level->value,
                'missingKeysCount' => $absence->missingKeysCount,
                'noValueCount' => $absence->noValueCount,
                'missingKeys' => $absence->missingKeys,
                'subjects' => array_map(static fn($subject): string => $subject->toCanonical(), $absence->subjects),
            ], $report->computedMetricEvaluation->absences),
            'health' => $this->healthSection->format($report, $context),
            'worstNamespaces' => $this->offenderSection->formatNamespaces(
                $report->worstNamespaces,
                $context,
                $topN,
            ),
            'worstClasses' => $this->offenderSection->formatClasses(
                $report,
                $context,
                $topN,
            ),
            'topIssues' => $this->formatTopIssues($report, $context),
        ];
    }

    /** @return array<string, mixed> */
    private function policyFields(Report $report): array
    {
        $policy = $report->population->policy;
        if ($policy === null) {
            return [];
        }
        $rows = [];
        foreach ($policy->answers as $answer) {
            $item = $answer['obligation'];
            $rows[] = [
                'owner' => $item->owner, 'key' => $item->key, 'label' => $item->label,
                'channel' => $item->channel->code, 'level' => $item->level->value, 'local' => $item->local,
                'state' => $answer['state'], 'reasons' => $answer['reasons'], 'breaches' => $answer['breaches'],
                'outside' => $answer['outside'] ?? 0,
                ...($answer['state'] === 'skipped' && $item->directionDeclaration !== null
                    ? ['declaration' => $item->directionDeclaration] : []),
                ...(($answer['evidence'] ?? []) === [] ? [] : ['evidence' => array_map(
                    static fn(array $entry): array => isset($entry['category']) ? $entry + ['scope' => 'internal-static'] : $entry,
                    $answer['evidence'],
                )]),
            ];
        }
        return ['policy' => [
            'sources' => $policy->sources, 'required' => $policy->required, 'evaluated' => $policy->evaluated,
            'skipped' => $policy->skipped, 'unjudged' => $policy->unjudged, 'obligations' => $rows,
        ]];
    }

    /** @return list<array{producer: string, channel: string, level: string, gate: string, reason: string, unit: string, count: int, examples: list<string>, dataGap: bool}> */
    private function populationDocument(Report $report): array
    {
        return array_map(static fn($absence): array => [
            'producer' => $absence->producer, 'channel' => $absence->channel->code,
            'level' => $absence->level->value, 'gate' => $absence->gate, 'reason' => $absence->reason,
            'unit' => $absence->unit, 'count' => $absence->count, 'examples' => $absence->examples, 'dataGap' => $absence->dataGap,
        ], $report->population->abstentions());
    }

    public function needsMetrics(): bool
    {
        return false;
    }

    public function publicationKind(): PublicationKind
    {
        return PublicationKind::JsonDocument;
    }

    public function getName(): string
    {
        return 'json';
    }

    public function getDefaultGroupBy(): GroupBy
    {
        return GroupBy::None;
    }

    /**
     * `violations` and `limit` bound the finding list here; `top` and `rank-by`
     * are read by {@see JsonOffenderSection} on this formatter's behalf.
     */
    public function formatOptionKeys(): array
    {
        return ['limit', 'rank-by', 'top', 'violations'];
    }

    /**
     * Formats the top issues by impact section.
     *
     * @return list<array<string, mixed>>
     */
    private function formatTopIssues(Report $report, FormatterContext $context): array
    {
        if ($report->topIssues === [] || $context->topIssuesLimit === 0) {
            return [];
        }

        // Ranked from the report's findings, which the presenter has already
        // narrowed to any --namespace/--class selection: filtering again here
        // would be a second copy of that rule, free to drift from the first.
        $issues = \array_slice($report->topIssues, 0, $context->topIssuesLimit);
        $result = [];

        foreach ($issues as $rank => $issue) {
            $finding = $issue->finding;
            $record = $this->findingSection->formatFinding($finding, $context, $report->fileNamespaces);
            $result[] = [
                'rank' => $rank + 1,
                'impactScore' => round($issue->impactScore, 2),
                'coupling.class-rank-share' => $issue->classRankShare !== null ? round($issue->classRankShare, 4) : null,
                'debtMinutes' => $issue->debtMinutes,
                ...$record,
            ];
            if ($report->selection->changedSites->contains($finding)) {
                $result[array_key_last($result)]['changed'] = true;
            }
        }

        return $result;
    }

    /**
     * Builds the summary section.
     *
     * Under a drill-down, finding counts reflect the selection. A drill-down
     * is what `outOfScope` says it is — the same fact the `outOfScope` key
     * publishes, so the two sections cannot disagree about whether one ran.
     *
     * @param list<Finding> $filteredFindings
     *
     * @return array<string, mixed>
     */
    private function buildSummary(Report $report, array $filteredFindings): array
    {
        if ($report->selection->outOfScope !== null) {
            $debtSummary = $this->debtCalculator->calculate($filteredFindings);

            return [
                'filesAnalyzed' => $report->filesAnalyzed,
                'filesSkipped' => $report->filesSkipped,
                'duration' => round($report->duration, 3),
                'violationCount' => \count($filteredFindings),
                ...$this->findingSection->countBySeverity($filteredFindings),
                'techDebtMinutes' => $debtSummary->totalMinutes,
                // Kept, as null: the selection's debt over the whole project's
                // LOC would mix two scopes, and a key that vanishes changes the
                // document's shape with the command line.
                'debtPer1kLoc' => null,
            ];
        }

        return [
            'filesAnalyzed' => $report->filesAnalyzed,
            'filesSkipped' => $report->filesSkipped,
            'duration' => round($report->duration, 3),
            'violationCount' => $report->getTotalFindings(),
            'errorCount' => $report->errorCount,
            'warningCount' => $report->warningCount,
            'infoCount' => $report->infoCount,
            'techDebtMinutes' => $report->techDebtMinutes,
            'debtPer1kLoc' => $report->debtPer1kLoc,
        ];
    }

    /**
     * What a `--namespace`/`--class` selection left out of `summary`: the exit
     * code is resolved over both. `null` without a selection, and zeroes when
     * the selection left nothing out — present either way, so the document's
     * shape does not move with the command line.
     *
     * @return array<string, mixed>|null
     */
    private function buildOutOfScope(?OutOfScopeFindings $outOfScope): ?array
    {
        return $outOfScope?->published();
    }

    /**
     * @param list<Finding> $findings
     *
     * @return list<JsonViolation>
     */
    private function formatViolations(array $findings, FormatterContext $context, Report $report): array
    {
        $records = [];
        foreach ($findings as $finding) {
            $records[] = new JsonViolation(
                $finding,
                $this->findingSection,
                $context,
                $report->fileNamespaces,
                changed: $report->selection->changedSites->contains($finding),
            );
        }

        return $records;
    }

    /**
     * Builds grouped finding structure sorted by count descending.
     *
     * @param list<Finding> $findings Already limited findings
     *
     * @return array<string, array{count: int, violations: list<JsonViolation>}>
     */
    private function buildFindingGroups(array $findings, FormatterContext $context, Report $report): array
    {
        $groups = FindingSorter::group($findings, $context->groupBy, $report->fileNamespaces);

        $result = [];

        foreach ($groups as $key => $groupFindings) {
            $result[SourceBytes::escape($key)] = [
                'count' => \count($groupFindings),
                'violations' => $this->formatViolations($groupFindings, $context, $report),
            ];
        }

        // Sort by count descending (worst first)
        uasort($result, static fn(array $a, array $b): int => $b['count'] <=> $a['count']);

        return $result;
    }

    /**
     * Returns the finding limit based on context.
     *
     * Priority: an explicit `violations`/`limit` format option > --detail >
     * default (no limit). Returns null for "all findings" (no limit).
     */
    private function getViolationLimit(FormatterContext $context): ?int
    {
        return FormatOptionValue::findingLimit($context->getOption('violations'), $context->getOption('limit'), $context->detailLimit);
    }

    /**
     * Returns the top-N limit for worst offenders.
     */
    private function getTopN(FormatterContext $context): int
    {
        $opt = $context->getOption('top');

        return $opt !== '' ? FormatOptionValue::positive('top', $opt) : self::DEFAULT_TOP_OFFENDERS;
    }
}
