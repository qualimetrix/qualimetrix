<?php

declare(strict_types=1);

namespace Qualimetrix\Reporting\Formatter\Summary;

use Qualimetrix\Core\ProductIdentity;
use Qualimetrix\Reporting\Contract\Formatting\FormatterContext;
use Qualimetrix\Reporting\Contract\Report\Report;
use Qualimetrix\Reporting\Formatter\Ansi\AnsiColor;
use Qualimetrix\Reporting\Formatter\Detail\DetailedFindingRenderer;

/**
 * Renders contextual hints at the bottom of the summary output.
 */
final class HintRenderer
{
    public function __construct(
        private readonly OffenderListRenderer $offenderListRenderer,
    ) {}

    /**
     * @param list<string> $lines
     */
    public function render(Report $report, FormatterContext $context, AnsiColor $color, array &$lines): void
    {
        $hints = [];

        $detailHint = $this->buildDetailHint($report, $context);
        if ($detailHint !== null) {
            $hints[] = $detailHint;
        }

        $scopeHint = $this->buildScopeHint($context);
        if ($scopeHint !== null) {
            $hints[] = $scopeHint;
        }

        $drillDownHint = $this->buildDrillDownHint($report, $context);
        if ($drillDownHint !== null) {
            $hints[] = $drillDownHint;
        }

        $architectureHint = $this->architectureHint($report, $context);
        if ($architectureHint !== null) {
            $hints[] = $architectureHint;
        }

        $hints[] = '--format=html -o report.html for full report';

        $lines[] = $color->dim('Hints: ' . implode(' | ', $hints));
        // The first top issue is what the reader sees first; without that list, the worst finding.
        $first = ($report->topIssues[0] ?? null)->finding ?? DetailedFindingRenderer::worst($report)[0] ?? null;
        if ($first !== null) {
            $lines[] = $color->dim(ProductIdentity::rulePointerText($first->code));
        }

        // Own line, not another hint: a documentation address is not an action,
        // and folding it into the already-long Hints line would bury both.
        $lines[] = $color->dim(ProductIdentity::pointerText());
    }

    private function architectureHint(Report $report, FormatterContext $context): ?string
    {
        if (!$context->run->hasDeclaredLayers) {
            return 'declare architecture views to check module boundaries: qmx man guide modular-monolith-boundaries';
        }

        foreach ($report->findings as $finding) {
            if (str_starts_with($finding->code, 'architecture.')) {
                return 'qmx snapshot:views:assignment <FQN> to explain a class assignment';
            }
        }

        return null;
    }

    private function buildDetailHint(Report $report, FormatterContext $context): ?string
    {
        if ($report->isEmpty() || $context->isDetailEnabled()) {
            return null;
        }

        return '--detail to list violations (up to 200; --detail=all for every one)';
    }

    private function buildScopeHint(FormatterContext $context): ?string
    {
        if (!$context->run->scopedReporting) {
            return null;
        }

        return 'scoped analysis — violations filtered to changed files only';
    }

    private function buildDrillDownHint(Report $report, FormatterContext $context): ?string
    {
        if ($report->healthScores === [] || $context->class !== null) {
            return null;
        }

        if ($context->namespace !== null) {
            return $this->buildClassDrillDownHint($report, $context);
        }

        return $this->buildNamespaceDrillDownHint($report);
    }

    private function buildClassDrillDownHint(Report $report, FormatterContext $context): ?string
    {
        $worstClasses = $this->offenderListRenderer->resolveWorstClasses($report, $context);
        $worstCls = $worstClasses[0] ?? null;
        if ($worstCls === null) {
            return null;
        }

        $clsName = $this->escapeForShell($worstCls->symbolPath->toString());

        return \sprintf('--class=%s to drill deeper', $clsName);
    }

    private function buildNamespaceDrillDownHint(Report $report): ?string
    {
        $worstNs = $report->worstNamespaces[0] ?? null;
        if ($worstNs === null) {
            return null;
        }

        $nsName = $this->escapeForShell(($worstNs->symbolPath->namespace ?? '') === ''
            ? 'regex:^$' : 'subtree:' . $worstNs->symbolPath->namespace);

        return \sprintf('--namespace=%s to drill down', $nsName);
    }

    private function escapeForShell(string $value): string
    {
        return "'" . str_replace("'", "'\\''", $value) . "'";
    }
}
