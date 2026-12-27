<?php

declare(strict_types=1);

namespace Qualimetrix\Reporting\Formatter\Summary;

use Qualimetrix\Core\Version;
use Qualimetrix\Reporting\Contract\Formatting\FormatOptionKeysInterface;
use Qualimetrix\Reporting\Contract\Formatting\FormatterContext;
use Qualimetrix\Reporting\Contract\Formatting\FormatterInterface;
use Qualimetrix\Reporting\Contract\Formatting\GroupBy;
use Qualimetrix\Reporting\Contract\Report\Report;
use Qualimetrix\Reporting\Formatter\Ansi\AnsiColor;
use Qualimetrix\Reporting\Formatter\Detail\DetailedFindingRenderer;
use Qualimetrix\Reporting\Formatter\Prose\ComputedMetricAbsenceNarrator;
use Qualimetrix\Reporting\Formatter\Prose\RuleAbstentionNarrator;
use Qualimetrix\Reporting\Formatter\Text\CoverageNarrator;
use Qualimetrix\Reporting\Publication\FormattedReport;
use Qualimetrix\Reporting\Publication\PublicationKind;

/**
 * Summary formatter -- default CLI output.
 *
 * Shows health overview, worst offenders, and contextual hints in one screen.
 * For detailed finding listing, use --format=text.
 */
final class SummaryFormatter implements FormatterInterface, FormatOptionKeysInterface
{
    private const int DEFAULT_TERMINAL_WIDTH = 80;

    public function __construct(
        private readonly DetailedFindingRenderer $detailedRenderer,
        private readonly HealthBarRenderer $healthBarRenderer,
        private readonly OffenderListRenderer $offenderListRenderer,
        private readonly TopIssuesRenderer $topIssuesRenderer,
        private readonly FindingSummaryRenderer $findingSummaryRenderer,
        private readonly HintRenderer $hintRenderer,
    ) {}

    public function format(Report $report, FormatterContext $context): FormattedReport
    {
        $color = new AnsiColor($context->useColor);
        $terminalWidth = $context->terminalWidth > 0 ? $context->terminalWidth : self::DEFAULT_TERMINAL_WIDTH;
        $lines = [];

        $this->renderHeader($report, $context, $color, $lines);
        array_push($lines, ...$report->selection->baselineLines());
        $coverageLines = CoverageNarrator::lines($report);
        if ($coverageLines !== []) {
            array_push($lines, ...$coverageLines);
            $lines[] = '';
        }

        array_push($lines, ...($context->verbose ? RuleAbstentionNarrator::verboseLines($report) : RuleAbstentionNarrator::lines($report)));
        $reason = $report->health->metricsNotCollectedReason;
        if ($reason !== null) {
            $lines[] = 'metrics not collected: ' . $reason;
            $lines[] = '';
        } else {
            array_push($lines, ...ComputedMetricAbsenceNarrator::lines($report));
            array_push($lines, ...$report->inheritanceDepth->lines());

            $this->healthBarRenderer->render($report, $context, $color, $terminalWidth, $lines);
            $this->offenderListRenderer->renderWorstNamespaces($report, $color, $context, $lines);
            $this->offenderListRenderer->renderWorstClasses($report, $color, $context, $lines);
            $this->topIssuesRenderer->render($report, $context, $color, $lines);
        }
        $this->findingSummaryRenderer->render($report, $context, $color, $lines);

        $this->hintRenderer->render($report, $context, $color, $lines);

        // Append detailed finding list when --detail is used
        if ($context->isDetailEnabled() && !$report->isEmpty()) {
            $lines[] = '';
            $lines[] = $color->bold('Violations');
            $lines[] = $this->detailedRenderer->renderCapped($report, $context);
        }

        return new FormattedReport(implode("\n", $lines) . "\n");
    }

    public function needsMetrics(): bool
    {
        return false;
    }

    public function publicationKind(): PublicationKind
    {
        return PublicationKind::Prose;
    }

    public function getName(): string
    {
        return 'summary';
    }

    public function getDefaultGroupBy(): GroupBy
    {
        return GroupBy::None;
    }

    /** Both keys are read by {@see OffenderListRenderer} on this formatter's behalf. */
    public function formatOptionKeys(): array
    {
        return ['rank-by', 'top'];
    }

    /**
     * @param list<string> $lines
     */
    private function renderHeader(Report $report, FormatterContext $context, AnsiColor $color, array &$lines): void
    {
        $version = Version::get();
        $header = \sprintf(
            'Qualimetrix %s — %d file%s analyzed',
            $version,
            $report->filesAnalyzed,
            $report->filesAnalyzed === 1 ? '' : 's',
        );

        if ($context->run->scopedReporting) {
            $header .= ' (scoped)';
        }

        if ($context->namespace !== null) {
            $header .= \sprintf(' [namespace: %s]', $context->namespaceDisplay());
        } elseif ($context->class !== null) {
            $header .= \sprintf(' [class: %s]', $context->class);
        }

        $header .= \sprintf(', %.1fs', $report->duration);

        $lines[] = $color->bold($header);
        $lines[] = '';
    }

}
