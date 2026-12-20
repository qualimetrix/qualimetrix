<?php

declare(strict_types=1);

namespace Qualimetrix\Reporting\Formatter\Suppressed;

use LogicException;
use Qualimetrix\Core\ProductIdentity;
use Qualimetrix\Reporting\Contract\Formatting\FormatterContext;
use Qualimetrix\Reporting\Contract\Formatting\FormatterInterface;
use Qualimetrix\Reporting\Contract\Formatting\GroupBy;
use Qualimetrix\Reporting\Contract\Report\Report;
use Qualimetrix\Reporting\FindingProjection\InertSuppressor;
use Qualimetrix\Reporting\FindingProjection\SuppressedFinding;
use Qualimetrix\Reporting\FindingProjection\SuppressionMechanism;
use Qualimetrix\Reporting\FindingPublication\PublishedFinding;
use Qualimetrix\Reporting\Publication\FormattedReport;
use Qualimetrix\Reporting\Publication\PublicationKind;
use Qualimetrix\Reporting\Publication\PublishedUtf8;

/**
 * The machine-readable composition of what a run suppressed — a separate
 * format rather than a section of `json`, so an ordinary `check` payload
 * never moves for a feature it did not ask for (ADR 0037).
 *
 * Not registered as a `--show-suppressed`-only view: selecting this format
 * is itself the request, and {@see \Qualimetrix\Infrastructure\Console\RunSetup\RuntimeConfigurator}
 * arms the same per-rule ledger capture for it that the flag arms, so the
 * two routes to capture never disagree (decision (д)).
 */
final class SuppressedFormatter implements FormatterInterface
{
    public function format(Report $report, FormatterContext $context): FormattedReport
    {
        // Empty means nothing was suppressed; absent means the run never built
        // the composition, and answering "nothing" for that is the one answer
        // this format must never give by accident.
        $composition = $report->selection->suppressionComposition ?? throw new LogicException(
            'The suppressed format needs the run\'s suppression composition, and this report carries none.',
        );

        $byMechanism = [];
        foreach (SuppressionMechanism::cases() as $mechanism) {
            $byMechanism[$mechanism->value] = 0;
        }

        $suppressed = [];
        foreach ($composition->all as $entry) {
            $byMechanism[$entry->mechanism->value]++;
            $suppressed[] = $this->formatEntry($entry, $context);
        }

        $neverMatched = array_map(
            static fn(InertSuppressor $inert): array => [
                'mechanism' => $inert->mechanism->value,
                'suppressor' => $inert->suppressor,
            ],
            $composition->neverMatched,
        );

        $data = [
            'meta' => ProductIdentity::meta(gmdate('c')),
            'note' => 'suppressed is a multiset of mechanism x finding, not a set of findings: one finding '
                . 'can appear under more than one mechanism, so byMechanism counts do not sum to the number '
                . 'of distinct findings suppressed.',
            'coverage' => $report->coverage?->toArray(),
            'projectScope' => $report->projectScope?->toArray(),
            'mechanisms' => array_map(static fn(SuppressionMechanism $m): string => $m->value, SuppressionMechanism::cases()),
            'byMechanism' => $byMechanism,
            'suppressed' => $suppressed,
            'neverMatched' => $neverMatched,
            'notRun' => array_map(static fn(\Qualimetrix\Analysis\Finding\Contract\Selection\SelectionRecord $record): array => [
                'producer' => $record->producer,
                'reason' => $record->reason,
                'statement' => $record->statement,
                'layer' => $record->layer,
            ], $composition->notRun),
        ];

        $repairs = 0;
        $body = PublishedUtf8::encodeJsonObject($data, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES, $repairs);

        return new FormattedReport($body, $repairs);
    }

    /**
     * @return array<string, mixed>
     */
    private function formatEntry(SuppressedFinding $entry, FormatterContext $context): array
    {
        $finding = $entry->finding;

        return [
            'mechanism' => $entry->mechanism->value,
            'suppressor' => $entry->suppressor,
            'rule' => $finding->ruleName,
            'channel' => $finding->code,
            'subject' => $finding->subject->toCanonical(),
            'view' => $finding->view(),
            'occurrence' => $finding->occurrenceKey?->value,
            'edge' => PublishedFinding::edge($finding),
            'file' => $finding->location->file === null ? null : $context->relativizePath($finding->location->file),
            'line' => $finding->location->line,
            'symbol' => $finding->symbolPath->toString(),
            'severity' => $finding->severity->value,
            'message' => $finding->message,
            'recommendation' => $finding->explainedRecommendation(),
        ];
    }

    public function needsMetrics(): bool
    {
        return true;
    }

    public function publicationKind(): PublicationKind
    {
        return PublicationKind::JsonDocument;
    }

    public function getName(): string
    {
        return 'suppressed';
    }

    public function getDefaultGroupBy(): GroupBy
    {
        return GroupBy::None;
    }
}
