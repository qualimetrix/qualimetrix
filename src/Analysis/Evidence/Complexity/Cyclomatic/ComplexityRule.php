<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Complexity\Cyclomatic;

use Qualimetrix\Analysis\Evidence\Measurement\Contract\AggregationStrategy;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricName;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelDeclaration;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelShape;
use Qualimetrix\Analysis\Finding\Contract\Finding;

use Qualimetrix\Analysis\Finding\Contract\Location;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Finding\Contract\Rule\Attribute\CliAlias;
use Qualimetrix\Analysis\Finding\Contract\Rule\HierarchicalRuleInterface;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Analysis\Finding\Contract\ThresholdCrossing;
use Qualimetrix\Analysis\Finding\Rule\AbstractRule;
use Qualimetrix\Core\Symbol\MetricSubject;
use Qualimetrix\Core\Symbol\SymbolLevel;
use Qualimetrix\Core\Symbol\SymbolType;

/**
 * Hierarchical rule that checks complexity at callable and class levels.
 *
 * - Callable level: checks the CCN of one callable
 * - Class level: checks maximum CCN among methods and property hooks
 *
 * Decision contributions, Cognitive and NPath provide optional callable context.
 */
#[CliAlias('cyclomatic-warning', 'callable.warning')]
#[CliAlias('cyclomatic-error', 'callable.error')]
#[CliAlias('cyclomatic-class-warning', 'class.max_warning')]
#[CliAlias('cyclomatic-class-error', 'class.max_error')]
final class ComplexityRule extends AbstractRule implements HierarchicalRuleInterface
{
    public const string NAME = 'complexity.ccn';

    public const string DESCRIPTION = 'Checks cyclomatic complexity at callable and class levels';
    public const string DOCS_PAGE = 'rules/complexity.md';

    public const int REMEDIATION_MINUTES = 30;

    public const ChannelShape SHAPE = ChannelShape::Magnitude;

    /**
     * @return list<SymbolLevel>
     */
    public function getSupportedLevels(): array
    {
        return [SymbolLevel::Callable, SymbolLevel::Class_];
    }

    /**
     * Analyzes at a specific level.
     *
     * @return list<Finding>
     */
    public function analyzeLevel(SymbolLevel $level, AnalysisContext $context): array
    {
        \assert($this->options instanceof ComplexityOptions);

        $levelOptions = $this->options->forLevel($level);
        if (!$levelOptions->isEnabled()) {
            return [];
        }

        return match ($level) {
            SymbolLevel::Callable => $this->analyzeMethodLevel($context),
            SymbolLevel::Class_ => $this->analyzeClassLevel($context),
            default => [],
        };
    }

    /**
     * @return list<Finding>
     */
    public function analyze(AnalysisContext $context): array
    {
        \assert($this->options instanceof ComplexityOptions);

        $findings = [];

        foreach ($this->getSupportedLevels() as $level) {
            if ($this->options->isLevelEnabled($level)) {
                $findings = [...$findings, ...$this->analyzeLevel($level, $context)];
            }
        }

        return $findings;
    }

    /**
     * @return class-string<ComplexityOptions>
     */
    public static function getOptionsClass(): string
    {
        return ComplexityOptions::class;
    }

    /**
     * One channel at two levels, and both report a raw CCN as `metricValue`
     * judged worse the higher it goes: the callable's own (`$ccnValue` — see
     * {@see analyzeMethodLevel()}), per
     * {@see MethodComplexityOptions::getSeverity()}'s `$value >= $this->error`
     * / `$value >= $this->warning`, and the maximum among
     * methods and property hooks (`$maxCcnValue` — see {@see analyzeClassLevel()}), per
     * {@see ClassComplexityOptions::getSeverity()}'s `$value >=
     * $this->maxError` / `$value >= $this->maxWarning`.
     * One direction for both, which is why one declaration carries both
     * levels.
     *
     * @return array<string, ChannelDeclaration>
     */
    public static function channelDeclarations(): array
    {
        return [
            self::NAME => self::judgingHigher(
                [
                    MetricName::COMPLEXITY_CCN,
                    MetricName::agg(MetricName::COMPLEXITY_CCN, AggregationStrategy::Max),
                ],
                SymbolLevel::Callable,
                SymbolLevel::Class_,
            )->withGates(
                self::populationGate('callable-value', self::NAME, SymbolLevel::Callable, 'callable', self::keyPresent('callable-value', [MetricName::COMPLEXITY_CCN]), 'Callable complexity was not published.'),
                self::populationGate('class-coordinate', self::NAME, SymbolLevel::Class_, 'declaration', self::kindIn('class-coordinate', [SymbolType::Class_]), 'The subject is outside the class coordinate.'),
                self::populationGate('class-maximum', self::NAME, SymbolLevel::Class_, 'declaration', self::keyPresent('class-maximum', [MetricName::agg(MetricName::COMPLEXITY_CCN, AggregationStrategy::Max)], absenceBoundaries: [MetricName::DESIGN_IS_INTERFACE => 1, MetricName::SIZE_METHOD_COUNT => 0]), 'Maximum method complexity was not published.'),
            ),
        ];
    }

    /**
     * @return list<Finding>
     */
    private function analyzeMethodLevel(AnalysisContext $context): array
    {
        \assert($this->options instanceof ComplexityOptions);
        $methodOptions = $this->options->callable;

        $findings = [];

        foreach ($this->admittedDeclarations($context, self::channelDeclarations()[self::NAME], $context->metrics->allCallables(), SymbolLevel::Callable, 'callable-value', unit: 'callable') as [$methodInfo, $subject, $metrics]) {
            $ccn = $metrics->get(MetricName::COMPLEXITY_CCN);

            $ccnValue = (int) $ccn;

            /** @var MethodComplexityOptions $effectiveMethodOptions */
            $effectiveMethodOptions = $this->getEffectiveOptions($context, $methodOptions, $subject);
            $severity = $effectiveMethodOptions->getSeverity($ccnValue);

            if ($severity !== null) {
                $threshold = $severity === Severity::Error ? $effectiveMethodOptions->error : $effectiveMethodOptions->warning;
                $decisions = $metrics->entries('cyclomatic-complexity.decisions')[0] ?? [];

                $findings[] = new Finding(
                    location: new Location($methodInfo->file, $methodInfo->line),
                    subject: $subject,
                    symbolPath: $subject->toSymbolPath(),
                    ruleName: $this->getName(),
                    code: self::NAME,
                    message: \sprintf('Cyclomatic complexity is %d, ' . ThresholdCrossing::of($ccnValue, $threshold)->value . ' threshold of %d.', $ccnValue, $threshold)
                        . self::callableContext(
                            $decisions,
                            $metrics->get(MetricName::COMPLEXITY_COGNITIVE),
                            $metrics->get(MetricName::COMPLEXITY_NPATH),
                            $metrics->entries('npath-complexity.cap')[0]['value'] ?? null,
                        ),
                    severity: $severity,
                    metricValue: $ccnValue,
                    recommendation: self::branchAdvice($decisions),
                    threshold: $threshold,
                );
            }
        }

        return $findings;
    }

    /**
     * @param array<string, scalar> $decisions
     * @param scalar|null $npathCap
     */
    private static function callableContext(array $decisions, int|float|null $cognitive, int|float|null $npath, mixed $npathCap): string
    {
        $context = '';
        if (isset($decisions['switch'], $decisions['match'])) {
            $context = \sprintf(' Switch cases: +%d; match conditions: +%d.', $decisions['switch'], $decisions['match']);
        }
        if ($cognitive !== null) {
            $context .= " Cognitive: {$cognitive}.";
        }
        if ($npath !== null) {
            $cap = $npath === $npathCap ? ' (cap)' : '';
            $context .= " NPath: {$npath}{$cap}.";
        }

        return $context;
    }

    /** @param array<string, scalar> $decisions */
    private static function branchAdvice(array $decisions): ?string
    {
        if (!isset($decisions['switch'], $decisions['match']) || max((int) $decisions['switch'], (int) $decisions['match']) < 2) {
            return null;
        }

        return 'Check the branch bodies before extracting methods.';
    }

    /**
     * @return list<Finding>
     */
    private function analyzeClassLevel(AnalysisContext $context): array
    {
        \assert($this->options instanceof ComplexityOptions);
        $classOptions = $this->options->class;

        $findings = [];

        foreach ($this->admittedDeclarations($context, self::channelDeclarations()[self::NAME], $context->metrics->allClassDeclarations(), SymbolLevel::Class_, 'class-maximum', 'class-coordinate') as [$classInfo, $subject, $metrics]) {
            $maxCcn = $metrics->get(MetricName::agg(MetricName::COMPLEXITY_CCN, AggregationStrategy::Max));

            $maxCcnValue = (int) $maxCcn;

            /** @var ClassComplexityOptions $effectiveClassOptions */
            $effectiveClassOptions = $this->getEffectiveOptions($context, $classOptions, $subject);
            $finding = $this->classFinding(new Location($classInfo->file, $classInfo->line), $subject, $maxCcnValue, $effectiveClassOptions);
            if ($finding !== null) {
                $findings[] = $finding;
            }
        }

        return $findings;
    }

    private function classFinding(
        Location $location,
        MetricSubject $subject,
        int $maximum,
        ClassComplexityOptions $options,
    ): ?Finding {
        /** @var array{Severity, int}|null $projection */
        $projection = match (true) {
            $maximum >= $options->maxError => [Severity::Error, $options->maxError],
            $maximum >= $options->maxWarning => [Severity::Warning, $options->maxWarning],
            default => null,
        };

        if ($projection === null) {
            return null;
        }
        [$severity, $threshold] = $projection;

        return new Finding(
            location: $location,
            subject: $subject,
            symbolPath: $subject->toSymbolPath(),
            ruleName: $this->getName(),
            code: self::NAME,
            message: \sprintf('Maximum cyclomatic complexity among methods and property hooks is %d, ' . ThresholdCrossing::of($maximum, $threshold)->value . ' threshold of %d.', $maximum, $threshold),
            severity: $severity,
            metricValue: $maximum,
            threshold: $threshold,
        );
    }

    /**
     * Declared, never inferred from the options class: `@qmx-threshold` can
     * retune this rule. See
     * {@see \Qualimetrix\Analysis\Finding\Contract\Rule\ThresholdOverrideSupportReader},
     * which also explains why this is a constant and why it is declared last.
     */
    public const bool SUPPORTS_THRESHOLD_OVERRIDE = true;
}
