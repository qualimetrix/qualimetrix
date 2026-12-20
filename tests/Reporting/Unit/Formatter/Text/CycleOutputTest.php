<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Reporting\Unit\Formatter\Text;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\Prioritization\Debt\DebtCalculator;
use Qualimetrix\Analysis\Evidence\Prioritization\Debt\RemediationTimeRegistry;
use Qualimetrix\Analysis\Evidence\Prioritization\Impact\RankedIssue;
use Qualimetrix\Analysis\Finding\Contract\Cycle\CycleExplanationInterface;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Location;
use Qualimetrix\Analysis\Finding\Contract\OccurrenceKey;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\MetricSubject;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Reporting\Contract\Formatting\FormatterContext;
use Qualimetrix\Reporting\Contract\Formatting\GroupBy;
use Qualimetrix\Reporting\Contract\Report\ReportHealth;
use Qualimetrix\Reporting\FindingProjection\Contract\ChangedSites;
use Qualimetrix\Reporting\Formatter\Ansi\AnsiColor;
use Qualimetrix\Reporting\Formatter\Detail\CycleGroups;
use Qualimetrix\Reporting\Formatter\Detail\DetailedFindingRenderer;
use Qualimetrix\Reporting\Formatter\Detail\FindingDetailRenderer;
use Qualimetrix\Reporting\Formatter\Summary\TopIssuesRenderer;
use Qualimetrix\Reporting\Formatter\Text\TextFormatter;
use Qualimetrix\Reporting\ReportBuilder;
use Qualimetrix\Tests\Analysis\Finding\Support\StubChannelDeclarationRegistry;

#[CoversClass(CycleGroups::class)]
#[CoversClass(FindingDetailRenderer::class)]
#[CoversClass(TextFormatter::class)]
#[CoversClass(TopIssuesRenderer::class)]
final class CycleOutputTest extends TestCase
{
    private TextFormatter $formatter;

    protected function setUp(): void
    {
        $debt = new DebtCalculator(new RemediationTimeRegistry(StubChannelDeclarationRegistry::alwaysHigherMagnitude(), [
            'architecture.group-cycle' => 15,
            'architecture.internal-access' => 15,
            'architecture.layer-violation' => 15,
            'fixture.rule' => 15,
        ]));
        $this->formatter = new TextFormatter($debt, new DetailedFindingRenderer($debt));
    }

    #[Test]
    public function itKeepsOneCompactLinePerSiteAndNamesEachComponentOnce(): void
    {
        $report = ReportBuilder::create()->addFindings($this->mixed())->build();
        $output = $this->formatter->format($report, new FormatterContext(useColor: false))->body;
        $rows = explode("\n", explode("\n\n", $output)[0]);

        self::assertCount(4, $rows);
        self::assertStringContainsString('A.php:7: warning[architecture.group-cycle]: View "roles": public [cycle 1] A -> B: 3 pairs', $rows[0]);
        self::assertStringContainsString('roles: A, B', $rows[0]);
        self::assertStringContainsString('Z.php:7: warning[architecture.internal-access]: View "roles": private [cycle 1] B -> A: 1 pair', $rows[1]);
        self::assertStringContainsString('B.php:7: warning[fixture.rule]: ordinary', $rows[2]);
        self::assertStringContainsString('[cycle 2] C -> D: 2 pairs roles: C, D', $rows[3]);
        self::assertSame(1, substr_count($output, 'roles: A, B'));
        self::assertStringNotContainsString('Recommendation:', $output);
        self::assertStringNotContainsString('[new]', $output);
    }

    #[Test]
    public function itMarksOnlyChangedSiteRowsAcrossCompactAndDetailedGroupings(): void
    {
        $builder = ReportBuilder::create()->addFindings($this->mixed());
        $plain = $builder->build();
        $marked = $builder->build(changedSites: new ChangedSites(['Z.php' => [[7, 7]], 'B.php' => [[7, 7]]]));
        foreach ([null, ...GroupBy::cases()] as $mode) {
            $context = new FormatterContext(useColor: true, groupBy: $mode ?? GroupBy::None, isGroupByExplicit: $mode !== null);
            foreach ([$context, $context->withDetail(true)] as $view) {
                $output = $this->formatter->format($marked, $view)->body;
                self::assertSame(2, substr_count($output, ' [new]'));
                self::assertSame($this->formatter->format($plain, $view)->body, str_replace(' [new]', '', $output));
                foreach (['Z', 'B'] as $name) {
                    if (!$view->isDetailEnabled()) {
                        self::assertMatchesRegularExpression('/^' . $name . '\.php:7: .* \[new\]$/m', $output);
                        continue;
                    }

                    $site = $mode === GroupBy::File || ($mode === null && $name === 'B') ? 'at line 7' : $name . '.php:7';
                    self::assertStringContainsString($site . '  ' . $name . " [new]\n", $output);
                }
            }
        }
    }

    #[Test]
    public function itKeepsOrdinaryFileGroupsAndSharesOnlyComponentAdvice(): void
    {
        $findings = $this->mixed();
        $findings[] = self::finding('B', 'denied', $this->cycle(null, 'Observed A -> B', 'Return via C.'), 'architecture.layer-violation');
        $report = ReportBuilder::create()->addFindings($findings)->build();
        $context = new FormatterContext(useColor: false, detailLimit: 0);
        $output = $this->formatter->format($report, $context)->body;

        self::assertStringContainsString('B.php (2 violations)', $output);
        self::assertStringContainsString('Recommendation: Plain advice.', $output);
        self::assertStringContainsString('Recommendation: Observed A -> B roles: A, B Return via C.', $output);
        self::assertStringContainsString('roles: A, B (2 violations)', $output);
        self::assertStringContainsString('roles: C, D (1 violation)', $output);
        self::assertSame(2, substr_count($output, 'Recommendation: Choose a direction.'));
        self::assertStringContainsString('Recommendation: Expose a port.', $output);
        self::assertStringContainsString('A.php:7', $output);
        self::assertStringContainsString('Z.php:7', $output);
        self::assertStringContainsString('public A -> B: 3 pairs', $output);
        self::assertStringContainsString('private B -> A: 1 pair', $output);
        self::assertSame(['ordinary', 'denied', 'public', 'private', 'other'], array_column(
            FindingDetailRenderer::order($findings, $context, $report->fileNamespaces),
            'message',
        ));
    }

    #[Test]
    public function itHonoursExplicitGroupingEvenWhenFlat(): void
    {
        $report = ReportBuilder::create()->addFindings($this->mixed())->build();
        foreach (GroupBy::cases() as $mode) {
            $context = new FormatterContext(useColor: false, groupBy: $mode, isGroupByExplicit: true);
            $detail = $this->formatter->format($report, $context->withDetail(true))->body;
            self::assertSame(2, substr_count($detail, 'roles: A, B'), $mode->value);
            self::assertSame(3, substr_count($detail, 'Choose a direction.'), $mode->value);
            self::assertStringContainsString('B -> A: 1 pair roles: A, B Expose a port.', $detail);
            self::assertStringNotContainsString('roles: A, B (2 violations)', $detail);
            $compact = $this->formatter->format($report, $context)->body;
            self::assertSame(1, substr_count($compact, 'roles: A, B'));
            if ($mode === GroupBy::None || $mode === GroupBy::File) {
                self::assertMatchesRegularExpression('/public.*ordinary.*other.*private/s', $compact);
                self::assertMatchesRegularExpression('/public.*ordinary.*other.*private/s', $detail);
            }
        }
    }

    #[Test]
    public function itSelectsBeforeGroupingAndExpandsOnlyPrintedAdvice(): void
    {
        $hidden = $this->createMock(CycleExplanationInterface::class);
        $hidden->expects(self::never())->method('individualAdvice');
        $hidden->expects(self::never())->method('heading');
        $hidden->method('label')->willReturn('Observed arc');
        $hidden->method('groupingKey')->willReturn(null);
        $denied = self::finding('D', 'hidden', $hidden, 'architecture.layer-violation');
        $findings = $this->mixed();
        $ranked = [new RankedIssue($findings[0], 50, null, 15, 2), new RankedIssue($denied, 10, null, 15, 1)];
        $report = ReportBuilder::create()->addFindings([...$findings, $denied])
            ->build(changedSites: new ChangedSites(['Z.php' => [[7, 7]], 'D.php' => [[7, 7]]]))
            ->withHealth(new ReportHealth(topIssues: $ranked));
        $context = new FormatterContext(useColor: false, detailLimit: 1, topIssuesLimit: 1);
        $detail = $this->formatter->format($report, $context)->body;
        self::assertStringContainsString('roles: A, B (1 violation)', $detail);
        self::assertStringContainsString('Z.php:7  Z [new]', $detail);
        self::assertSame(1, substr_count($detail, ' [new]'));
        self::assertStringNotContainsString('A.php:7', $detail);
        self::assertStringContainsString('... and 4 more.', $detail);
        self::assertStringContainsString('5 warning(s)', $detail);
        self::assertStringContainsString('Observed arc', $this->formatter->format($report, $context->withDetail(false))->body);

        $lines = [];
        (new TopIssuesRenderer())->render($report, $context, new AnsiColor(false), $lines);
        self::assertMatchesRegularExpression('/Z\.php:7  \[.*\] \[new\]$/m', implode("\n", $lines));
        self::assertSame(1, substr_count(implode("\n", $lines), ' [new]'));
        self::assertStringContainsString('Recommendation: B -> A: 1 pair roles: A, B Expose a port. Choose a direction.', implode("\n", $lines));
        self::assertStringNotContainsString('hidden', implode("\n", $lines));
    }

    /** @return list<Finding> */
    private function mixed(): array
    {
        return [
            self::finding('Z', 'private', $this->cycle('0', 'B -> A: 1 pair', 'Expose a port.'), 'architecture.internal-access'),
            self::finding('B', 'ordinary', 'Plain advice.', 'fixture.rule'),
            self::finding('A', 'public', $this->cycle('0', 'A -> B: 3 pairs')),
            self::finding('C', 'other', $this->cycle('second', 'C -> D: 2 pairs')),
        ];
    }

    private function cycle(?string $key, string $label, ?string $advice = null): CycleExplanationInterface
    {
        $cycle = self::createStub(CycleExplanationInterface::class);
        $cycle->method('groupingKey')->willReturn($key);
        $cycle->method('heading')->willReturn($key === 'second' ? 'roles: C, D' : 'roles: A, B');
        $cycle->method('label')->willReturn($label);
        $cycle->method('individualAdvice')->willReturn($advice);
        $cycle->method('sharedAdvice')->willReturn($key === null ? '' : 'Choose a direction.');

        return $cycle;
    }

    private static function finding(string $class, string $message, CycleExplanationInterface|string $advice, string $rule = 'architecture.group-cycle'): Finding
    {
        $file = RelativePath::fromString($class . '.php');
        $symbol = SymbolPath::forClass('App', $class);
        return new Finding(
            new Location($file, 7, precise: true),
            MetricSubject::declaration(DeclarationPath::of($symbol, $file, DeclarationOrdinal::fromRank(0))),
            $symbol,
            $rule,
            $rule,
            $message,
            Severity::Warning,
            recommendation: $advice,
            occurrenceKey: OccurrenceKey::semantic('fixture', ['view' => 'roles']),
        );
    }
}
