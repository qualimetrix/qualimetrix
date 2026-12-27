<?php

declare(strict_types=1);

namespace Qualimetrix\Reporting\Formatter\Html;

use Qualimetrix\Analysis\Finding\Contract\Population\JudgedPopulation;

use Qualimetrix\Reporting\Contract\Formatting\FormatOptionKeysInterface;

use Qualimetrix\Reporting\Contract\Formatting\FormatterContext;
use Qualimetrix\Reporting\Contract\Formatting\FormatterInterface;
use Qualimetrix\Reporting\Contract\Formatting\GroupBy;
use Qualimetrix\Reporting\Contract\Report\Report;
use Qualimetrix\Reporting\Formatter\Prose\RuleAbstentionNarrator;
use Qualimetrix\Reporting\Formatter\Text\CoverageNarrator;
use Qualimetrix\Reporting\Health\HealthHintProjector;
use Qualimetrix\Reporting\Publication\FormattedReport;
use Qualimetrix\Reporting\Publication\PublicationKind;
use Qualimetrix\Reporting\Publication\PublishedUtf8;
use RuntimeException;

/**
 * Generates a self-contained interactive HTML report with D3.js treemap visualization.
 *
 * The report embeds all CSS, JS, and data as a single HTML file for offline viewing.
 */
final class HtmlFormatter implements FormatterInterface, FormatOptionKeysInterface
{
    public function __construct(
        private readonly HtmlTreeBuilder $treeBuilder,
        private readonly HealthHintProjector $hintProjector,
    ) {}

    public function format(Report $report, FormatterContext $context): FormattedReport
    {
        $data = $this->treeBuilder->build($report, $context, $context->run->scopedReporting);
        $data['hints'] = $this->hintProjector->project();
        $data['coverage'] = $report->coverage?->toArray();
        $data['inheritanceDepthOutcomes'] = $report->inheritanceDepth->outcomes;
        $data['baseline'] = $report->selection->baselineDocument();
        $data['abstentions'] = array_map(static fn($absence): array => [
            'producer' => $absence->producer, 'channel' => $absence->channel->code,
            'level' => $absence->level->value, 'gate' => $absence->gate, 'reason' => $absence->reason,
            'unit' => $absence->unit, 'count' => $absence->count, 'examples' => $absence->examples,
        ], $report->population->abstentions());

        $repairs = 0;
        $projectScope = $report->projectScope?->describe();
        if ($projectScope !== null) {
            $projectScope = PublishedUtf8::repair($projectScope, $repairs);
        }
        $populationBanner = $this->populationBanner($report->population, $repairs);
        $inheritanceDepth = PublishedUtf8::repair(implode("; ", $report->inheritanceDepth->lines()), $repairs);
        $json = PublishedUtf8::encodeJson(
            $data,
            \JSON_HEX_TAG | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES,
            static function (array $repaired, int $count) use (&$repairs): array {
                $repairs = $count;

                return $repaired + [PublishedUtf8::REPAIR_KEY => $count];
            },
            $repairs,
        );

        $templateDir = \dirname(__DIR__, 4) . '/html-report';

        $html = $this->readFile($templateDir . '/report.html');
        $css = $this->readFile($templateDir . '/report.css');
        $d3Js = $this->readFile($templateDir . '/dist/d3.min.js');
        $appJs = $this->readFile($templateDir . '/dist/report.min.js');

        // One pass: str_replace() would rescan the inserted data for the
        // placeholders after it, and a symbol named `__APP_JS__` would pull the
        // whole viewer bundle into the JSON.
        $rendered = strtr($html, [
            '__CSS__' => $css,
            '__DATA__' => $json,
            '__D3_JS__' => $d3Js,
            '__APP_JS__' => $appJs,
        ]);

        $rendered = $this->withRunBanners($rendered, $report);
        $rendered = str_replace('<body>', '<body>' . $populationBanner, $rendered);
        if ($inheritanceDepth !== '') {
            $rendered = str_replace('<body>', '<body>' . '<div role="status" data-qmx-inheritance-depth="incomplete" style="padding:12px;background:#78350f;color:#fff">' . htmlspecialchars($inheritanceDepth, \ENT_QUOTES) . '</div>', $rendered);
        }

        if ($projectScope !== null) {
            $rendered = str_replace('<body>', '<body>' . \sprintf(
                '<div role="status" data-qmx-project-scope="%s" style="padding:12px;background:#78350f;color:#fff">%s</div>',
                htmlspecialchars($report->projectScope->state, \ENT_QUOTES),
                htmlspecialchars($projectScope, \ENT_QUOTES),
            ), $rendered);
        }

        if ($repairs > 0) {
            $rendered = str_replace('<body>', '<body>' . \sprintf(
                '<div role="alert" data-qmx-publication="invalid-utf8" style="padding:12px;background:#78350f;color:#fff">%s</div>',
                htmlspecialchars(PublishedUtf8::describe($repairs), \ENT_QUOTES),
            ), $rendered);
        }

        return new FormattedReport($rendered, $repairs);
    }

    private function populationBanner(JudgedPopulation $population, int &$repairs): string
    {
        $gaps = RuleAbstentionNarrator::dataGaps($population);
        if ($gaps === []) {
            return '';
        }
        $description = 'Selected judgement incomplete: ' . implode('; ', array_map(static fn($absence): string => \sprintf('%s (%s): %d unjudged %s; %s', $absence->channel->code, $absence->level->value, $absence->count, $absence->unit, $absence->reason), $gaps));
        $description = PublishedUtf8::repair($description, $repairs);
        return '<div role="status" data-qmx-population="incomplete" style="padding:12px;background:#78350f;color:#fff">' . htmlspecialchars($description, \ENT_QUOTES) . '</div>';
    }

    private function withRunBanners(string $rendered, Report $report): string
    {
        $movement = $report->coverage?->incompleteMovementNote();
        if ($movement !== null) {
            $rendered = str_replace('<body>', '<body>' . \sprintf(
                '<div role="alert" data-qmx-movement="incomplete" style="padding:12px;background:#7f1d1d;color:#fff">%s</div>',
                htmlspecialchars($movement, \ENT_QUOTES),
            ), $rendered);
        }

        if ($report->coverage !== null && !$report->coverage->isComplete()) {
            $banner = \sprintf(
                '<div role="alert" data-qmx-coverage="incomplete" style="padding:12px;background:#7f1d1d;color:#fff">%s</div>',
                htmlspecialchars(CoverageNarrator::describe($report->coverage), \ENT_QUOTES),
            );
            $rendered = str_replace('<body>', '<body>' . $banner, $rendered);
        }

        if ($report->selection->outOfScope !== null && $report->selection->outOfScope->total() > 0) {
            $rendered = str_replace('<body>', '<body>' . \sprintf(
                '<div role="status" data-qmx-drill-down="out-of-scope" style="padding:12px;background:#78350f;color:#fff">%s</div>',
                htmlspecialchars($report->selection->outOfScope->describe(), \ENT_QUOTES),
            ), $rendered);
        }

        return $rendered;
    }

    public function needsMetrics(): bool
    {
        return true;
    }

    public function publicationKind(): PublicationKind
    {
        return PublicationKind::HtmlDocument;
    }

    public function getName(): string
    {
        return 'html';
    }

    public function getDefaultGroupBy(): GroupBy
    {
        return GroupBy::None;
    }

    /** Read by {@see HtmlTreeBuilder} on this formatter's behalf. */
    public function formatOptionKeys(): array
    {
        return ['project-name'];
    }

    private function readFile(string $path): string
    {
        if (!file_exists($path)) {
            throw new RuntimeException(\sprintf(
                'Template file not found: %s. Run "cd html-report && npm run build" to generate dist/ files.',
                $path,
            ));
        }

        $content = file_get_contents($path);

        if ($content === false) {
            throw new RuntimeException(\sprintf('Failed to read template file: %s', $path));
        }

        return $content;
    }
}
