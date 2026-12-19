<?php

declare(strict_types=1);

namespace Qualimetrix\Reporting\Formatter\Detail;

use LogicException;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Reporting\Contract\Formatting\FormatterContext;
use Qualimetrix\Reporting\Contract\Formatting\GroupBy;
use Qualimetrix\Reporting\FindingPublication\PublishedFinding;
use Qualimetrix\Reporting\Formatter\Ansi\AnsiColor;
use Qualimetrix\Reporting\Formatter\Ordering\FindingSorter;

/** Renders sorted and grouped finding details. */
final class FindingDetailRenderer
{
    /**
     * The order this renderer prints findings in: by the explicit `--group-by`,
     * otherwise by file followed by the allowed cycle components.
     *
     * @param list<Finding> $findings
     *
     * @return list<Finding>
     */
    public static function order(array $findings, FormatterContext $context, \Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex $fileNamespaces): array
    {
        $sorted = FindingSorter::sort($findings, self::effectiveGroupBy($context), $fileNamespaces);
        [$ordinary, $components] = CycleGroups::split($sorted, $context->isGroupByExplicit);

        return array_merge($ordinary, ...array_values($components));
    }

    /** @param list<Finding> $findings */
    public function render(array $findings, FormatterContext $context, \Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex $fileNamespaces): string
    {
        $color = new AnsiColor($context->useColor);
        $lines = [];
        $effectiveGroupBy = self::effectiveGroupBy($context);
        $sorted = FindingSorter::sort($findings, $effectiveGroupBy, $fileNamespaces);
        [$ordinary, $components] = CycleGroups::split($sorted, $context->isGroupByExplicit);

        if ($effectiveGroupBy === GroupBy::None) {
            $this->renderFlat($ordinary, $color, $context, $lines);
        } else {
            $this->renderGrouped(
                FindingSorter::group($ordinary, $effectiveGroupBy, $fileNamespaces),
                $effectiveGroupBy,
                $color,
                $context,
                $lines,
            );
        }
        foreach ($components as $component) {
            $this->renderComponent($component, $color, $context, $lines);
        }

        return implode("\n", $lines);
    }

    /**
     * @param non-empty-list<Finding> $component
     * @param list<string> $lines
     */
    private function renderComponent(array $component, AnsiColor $color, FormatterContext $context, array &$lines): void
    {
        $cycle = $component[0]->cycleExplanation() ?? throw new LogicException('Missing component explanation');
        $lines[] = $this->formatCountedGroupHeader($cycle->heading(), 'Cycle', \count($component), $color);
        $lines[] = '  Recommendation: ' . $cycle->sharedAdvice();
        foreach ($component as $finding) {
            $edge = $finding->cycleExplanation() ?? throw new LogicException('Missing edge explanation');
            $this->renderFinding(
                $finding,
                $color,
                $this->formatFullLocation($finding, $context),
                $lines,
                $edge->individualAdvice(),
                $edge->label(),
            );
        }
    }

    private static function effectiveGroupBy(FormatterContext $context): GroupBy
    {
        return $context->isGroupByExplicit ? $context->groupBy : GroupBy::File;
    }

    /**
     * @param list<Finding> $findings
     * @param list<string> $lines
     */
    private function renderFlat(array $findings, AnsiColor $color, FormatterContext $context, array &$lines): void
    {
        foreach ($findings as $finding) {
            $this->renderFinding(
                $finding,
                $color,
                $this->formatFullLocation($finding, $context),
                $lines,
                $finding->explainedRecommendation(),
            );
        }
    }

    /**
     * @param array<string, list<Finding>> $groups
     * @param list<string> $lines
     */
    private function renderGrouped(
        array $groups,
        GroupBy $groupBy,
        AnsiColor $color,
        FormatterContext $context,
        array &$lines,
    ): void {
        foreach ($groups as $key => $findings) {
            $count = \count($findings);
            $lines[] = $this->formatGroupHeader($key, $count, $groupBy, $color);

            foreach ($findings as $finding) {
                $location = $groupBy === GroupBy::File
                    ? $this->formatLineOnly($finding)
                    : $this->formatFullLocation($finding, $context);
                $this->renderFinding($finding, $color, $location, $lines, $finding->explainedRecommendation());
            }
        }
    }

    private function formatGroupHeader(string $key, int $count, GroupBy $groupBy, AnsiColor $color): string
    {
        return match ($groupBy) {
            GroupBy::File => $this->formatCountedGroupHeader($key, '[project]', $count, $color),
            GroupBy::Rule => \sprintf('%s (%d)', $color->bold($this->nonEmptyKey($key, '<unknown>')), $count),
            GroupBy::Severity => \sprintf('%s (%d)', $this->formatSeverityLabel($key, $color), $count),
            GroupBy::ClassName => $this->formatCountedGroupHeader($key, '<unknown>', $count, $color),
            GroupBy::NamespaceName => $this->formatCountedGroupHeader($key, '(global)', $count, $color),
            GroupBy::None => throw new LogicException('GroupBy::None is handled by renderFlat()'),
        };
    }

    private function formatCountedGroupHeader(
        string $key,
        string $fallback,
        int $count,
        AnsiColor $color,
    ): string {
        return \sprintf(
            '%s (%d %s)',
            $color->bold($this->nonEmptyKey($key, $fallback)),
            $count,
            $count === 1 ? 'violation' : 'violations',
        );
    }

    private function nonEmptyKey(string $key, string $fallback): string
    {
        return $key !== '' ? $key : $fallback;
    }

    /** @param list<string> $lines */
    private function renderFinding(
        Finding $finding,
        AnsiColor $color,
        string $location,
        array &$lines,
        ?string $recommendation,
        string $label = '',
    ): void {
        $severity = $this->formatSeverityTag($finding->severity, $color);
        $symbol = $finding->symbolPath->getSymbolName();

        $line = '  ' . $severity;
        if ($location !== '') {
            $line .= ' ' . $location;
        }
        if ($symbol !== null && $symbol !== '') {
            $line .= '  ' . $symbol;
        }
        $lines[] = $line;

        $message = $label === '' ? $finding->message : $finding->message . ' ' . $label;
        $ruleCode = $color->dim('[' . $finding->code . ']');
        $lines[] = \sprintf('    %s  %s', $message, $ruleCode);
        if ($recommendation !== null) {
            $lines[] = '    Recommendation: ' . $recommendation;
        }
        $baseline = \Qualimetrix\Reporting\Formatter\Text\AcceptedLevelNarrator::describe($finding);
        if ($baseline !== null) {
            $lines[] = '    ' . $baseline;
        }
        $lines[] = '';
    }

    private function formatSeverityTag(Severity $severity, AnsiColor $color): string
    {
        return match ($severity) {
            Severity::Error => $color->boldRed('ERROR'),
            Severity::Warning => $color->boldYellow('WARN'),
            Severity::Info => $color->boldCyan('INFO'),
        };
    }

    private function formatSeverityLabel(string $key, AnsiColor $color): string
    {
        return match ($key) {
            'error' => $color->boldRed('Errors'),
            'warning' => $color->boldYellow('Warnings'),
            'info' => $color->boldCyan('Info'),
            default => $key,
        };
    }

    private function formatFullLocation(Finding $finding, FormatterContext $context): string
    {
        if ($finding->location->file === null) {
            return PublishedFinding::place($finding)->name;
        }

        $file = $context->relativizePath($finding->location->file);
        $line = $finding->location->line;

        return $line === null || !$finding->location->precise ? $file : \sprintf('%s:%d', $file, $line);
    }

    private function formatLineOnly(Finding $finding): string
    {
        $line = $finding->location->line;

        return $line !== null && $finding->location->precise ? \sprintf('at line %d', $line) : '';
    }
}
