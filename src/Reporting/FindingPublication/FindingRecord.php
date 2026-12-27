<?php

declare(strict_types=1);

namespace Qualimetrix\Reporting\FindingPublication;

use Qualimetrix\Analysis\Evidence\Prioritization\Debt\RemediationTimeRegistry;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Reporting\Contract\Formatting\FormatterContext;
use Qualimetrix\Reporting\Formatter\Json\JsonSanitizer;

/**
 * The finding fields shared by structured reports and ranked issues.
 *
 * @phpstan-type PublishedRecord array{file: ?string, line: ?int, subject: string, symbol: string, channel: string, view: ?string, occurrence: ?string, edge: ?array{target: string, type?: string}, namespace: ?string, namespaces: list<string>, rule: string, code: string, severity: string, message: string, recommendation: ?string, metricValue: int|float|null, threshold: int|float|null, techDebtMinutes: int, acceptedLevel: ?array{shape: string, describe: string, count: int, currentCount?: int}, baselineVerdict: ?string, baselineReason: ?string}
 */
final readonly class FindingRecord
{
    public function __construct(
        private RemediationTimeRegistry $remediationTimeRegistry,
        private JsonSanitizer $sanitizer,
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
        $baseline = PublishedFinding::baselineFields($finding);

        return [
            'file' => $file,
            'line' => $finding->location->line,
            'subject' => $finding->subject->toCanonical(),
            'symbol' => $finding->symbolPath->toString(),
            'channel' => $finding->channel()->code,
            'view' => $finding->view(),
            'occurrence' => $finding->occurrenceKey?->value,
            'edge' => PublishedFinding::edge($finding),
            'namespace' => \count($namespaces) === 1 ? $namespaces[0] : null,
            'namespaces' => $namespaces,
            'rule' => $finding->ruleName,
            'code' => $finding->code,
            'severity' => $finding->severity->value,
            'message' => $finding->message,
            'recommendation' => $finding->explainedRecommendation(),
            'metricValue' => $this->sanitizer->sanitizeNumeric($finding->metricValue),
            'threshold' => $this->sanitizer->sanitizeNumeric($finding->threshold),
            'techDebtMinutes' => $this->remediationTimeRegistry->getMinutesForFinding($finding),
            'acceptedLevel' => $baseline['acceptedLevel'],
            'baselineVerdict' => $baseline['baselineVerdict'],
            'baselineReason' => $baseline['baselineReason'],
        ];
    }

}
