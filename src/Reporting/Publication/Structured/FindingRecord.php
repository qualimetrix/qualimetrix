<?php

declare(strict_types=1);

namespace Qualimetrix\Reporting\Publication\Structured;

use Qualimetrix\Analysis\Evidence\Prioritization\Debt\RemediationTimeRegistry;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Reporting\Contract\Formatting\FormatterContext;

/**
 * The finding fields shared by structured reports and ranked issues.
 *
 * @phpstan-type PublishedRecord array{file: ?string, line: ?int, subject: string, symbol: string, channel: string, view: ?string, occurrence: ?string, edge: ?array{target: string, type?: string}, namespace: ?string, namespaces: list<string>, rule: string, code: string, severity: string, message: string, recommendation: ?string, metricValue: int|float|null, threshold: int|float|null, techDebtMinutes: int, acceptedLevel: ?array{shape: string, describe: string, count: int, currentCount?: int}, baselineVerdict: ?string, baselineReason: ?string}
 */
final readonly class FindingRecord
{
    public function __construct(
        private RemediationTimeRegistry $remediationTimeRegistry,
    ) {}

    /**
     * The namespaces a finding's record names, for a view that places the
     * finding by them and must agree with the record.
     *
     * @return list<string>
     */
    public function namespaces(Finding $finding, \Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex $fileNamespaces): array
    {
        return \Qualimetrix\Reporting\FindingProjection\FindingNamespaces::of($finding, $fileNamespaces);
    }

    /** @return PublishedRecord */
    public function of(Finding $finding, FormatterContext $context, \Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex $fileNamespaces): array
    {
        $namespaces = $this->namespaces($finding, $fileNamespaces);
        $file = $finding->location->file === null
            ? null
            : $context->relativizePath($finding->location->file);
        $baseline = self::baselineFields($finding);

        return [
            'file' => $file,
            'line' => $finding->location->line,
            'subject' => $finding->subject->toCanonical(),
            'symbol' => $finding->symbolPath->toString(),
            'channel' => $finding->channel()->code,
            'view' => $finding->view(),
            'occurrence' => $finding->occurrenceKey?->value,
            'edge' => self::edge($finding),
            'namespace' => \count($namespaces) === 1 ? $namespaces[0] : null,
            'namespaces' => $namespaces,
            'rule' => $finding->ruleName,
            'code' => $finding->code,
            'severity' => $finding->severity->value,
            'message' => $finding->message,
            'recommendation' => $finding->explainedRecommendation(),
            'metricValue' => PublishedNumber::finite($finding->metricValue),
            'threshold' => PublishedNumber::finite($finding->threshold),
            'techDebtMinutes' => $this->remediationTimeRegistry->getMinutesForFinding($finding),
            'acceptedLevel' => $baseline['acceptedLevel'],
            'baselineVerdict' => $baseline['baselineVerdict'],
            'baselineReason' => $baseline['baselineReason'],
        ];
    }

    /**
     * The dependency edge a finding is about, as the structured surfaces
     * publish it under `edge`.
     *
     * @return ?array{target: string, type?: string}
     */
    public static function edge(Finding $finding): ?array
    {
        if ($finding->dependencyTarget === null) {
            return null;
        }

        $target = $finding->dependencyTarget->toCanonical();
        if ($finding->dependencyType === null) {
            return ['target' => $target];
        }

        return [
            'type' => $finding->dependencyType->value,
            'target' => $target,
        ];
    }

    /** @return array{acceptedLevel: ?array{shape: string, describe: string, count: int, currentCount?: int}, baselineVerdict: ?string, baselineReason: ?string} */
    private static function baselineFields(Finding $finding): array
    {
        $accepted = $finding->acceptedLevel;

        return [
            'acceptedLevel' => $accepted === null ? null : [
                'shape' => $accepted->shape()->value,
                'describe' => $accepted->describe(),
                'count' => $accepted->count,
                ...($accepted->currentCount === null ? [] : ['currentCount' => $accepted->currentCount]),
            ],
            'baselineVerdict' => $finding->baselineVerdict,
            'baselineReason' => $finding->uncomparedReason,
        ];
    }
}
