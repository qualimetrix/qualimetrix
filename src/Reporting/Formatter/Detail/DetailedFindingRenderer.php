<?php

declare(strict_types=1);

namespace Qualimetrix\Reporting\Formatter\Detail;

use Qualimetrix\Analysis\Evidence\Prioritization\Debt\DebtCalculator;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Reporting\Contract\Formatting\FormatterContext;
use Qualimetrix\Reporting\Contract\Report\Report;
use Qualimetrix\Reporting\Formatter\Ansi\AnsiColor;

/** Composes detailed finding output and its technical-debt breakdown. */
final class DetailedFindingRenderer
{
    private readonly DebtBreakdownRenderer $debtBreakdownRenderer;

    public function __construct(DebtCalculator $debtCalculator)
    {
        $this->debtBreakdownRenderer = new DebtBreakdownRenderer($debtCalculator);
    }

    /** Selects the worst findings before applying the requested print grouping. */
    public function renderCapped(Report $report, FormatterContext $context): string
    {
        $findings = $report->findings;
        $cap = $context->detailLimit;
        $shown = $cap === null || $cap === 0 ? $findings
            : \Qualimetrix\Reporting\Formatter\Ordering\FindingSorter::worstFirst($findings, $report->topIssues, $cap);
        $block = $this->render($shown, $context, $report);

        $remaining = \count($findings) - \count($shown);
        if ($remaining === 0) {
            return $block;
        }

        return $block . "\n\n" . (new AnsiColor($context->useColor))->dim(\sprintf(
            '... and %d more. Use --detail=all to see all violations',
            $remaining,
        ));
    }

    /** @return list<Finding> the one that any limit keeps, or none */
    public static function worst(Report $report): array
    {
        return \Qualimetrix\Reporting\Formatter\Ordering\FindingSorter::worstFirst($report->findings, $report->topIssues, 1);
    }

    /**
     * @param list<Finding> $findings Findings to display (may be truncated by --detail limit)
     *
     * @return string Formatted detail block (without trailing newline)
     */
    private function render(array $findings, FormatterContext $context, Report $report): string
    {
        if ($findings === []) {
            $label = $context->namespace !== null || $context->class !== null
                ? 'No violations in this scope.'
                : 'No violations found.';

            return (new AnsiColor($context->useColor))->boldGreen($label);
        }

        return implode("\n", [
            (new FindingDetailRenderer($report->selection->changedSites))->render($findings, $context, $report->fileNamespaces),
            $this->debtBreakdownRenderer->render($findings, $report->findings),
        ]);
    }
}
