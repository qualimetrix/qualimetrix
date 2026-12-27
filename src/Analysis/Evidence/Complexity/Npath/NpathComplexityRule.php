<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Complexity\Npath;

use Qualimetrix\Analysis\Evidence\Measurement\Contract\AggregationStrategy;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag;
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
use Qualimetrix\Core\Symbol\SymbolLevel;
use Qualimetrix\Core\Symbol\SymbolType;

/**
 * Hierarchical rule that checks NPath complexity at callable and class levels.
 *
 * NPath Complexity counts the number of acyclic execution paths through a callable.
 * Unlike Cyclomatic Complexity (additive), NPath is multiplicative and grows exponentially.
 *
 * - Callable level: checks the NPath of one callable
 * - Class level: checks maximum NPath among methods and property hooks
 */
#[CliAlias('npath-warning', 'callable.warning')]
#[CliAlias('npath-error', 'callable.error')]
#[CliAlias('npath-class-warning', 'class.max_warning')]
#[CliAlias('npath-class-error', 'class.max_error')]
final class NpathComplexityRule extends AbstractRule implements HierarchicalRuleInterface
{
    public const string NAME = 'complexity.npath';

    public const string DESCRIPTION = 'Checks NPath complexity at callable and class levels';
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
        \assert($this->options instanceof NpathComplexityOptions);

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
        \assert($this->options instanceof NpathComplexityOptions);

        $findings = [];

        foreach ($this->getSupportedLevels() as $level) {
            if ($this->options->isLevelEnabled($level)) {
                $findings = [...$findings, ...$this->analyzeLevel($level, $context)];
            }
        }

        return $findings;
    }

    /**
     * @return class-string<NpathComplexityOptions>
     */
    public static function getOptionsClass(): string
    {
        return NpathComplexityOptions::class;
    }

    /**
     * Both levels of the channel report the metric they check as
     * `metricValue` (`$npathValue` in {@see analyzeMethodLevel()},
     * `$maxNpathValue` in {@see analyzeClassLevel()}), judged worse the higher
     * it goes: {@see MethodNpathComplexityOptions::getSeverity()}'s `$value >=
     * $this->error` / `$value >= $this->warning` at the
     * callable level, and
     * {@see ClassNpathComplexityOptions::getSeverity()}'s `$value >=
     * $this->maxError` / `$value >= $this->maxWarning`
     * at the class level.
     *
     * @return array<string, ChannelDeclaration>
     */
    public static function channelDeclarations(): array
    {
        return [
            self::NAME => self::judgingHigher(
                [
                    MetricName::COMPLEXITY_NPATH,
                    MetricName::agg(MetricName::COMPLEXITY_NPATH, AggregationStrategy::Max),
                ],
                SymbolLevel::Callable,
                SymbolLevel::Class_,
            )->withGates(
                self::populationGate('callable-value', self::NAME, SymbolLevel::Callable, 'callable', self::keyPresent('callable-value', [MetricName::COMPLEXITY_NPATH]), 'Callable complexity was not published.'),
                self::populationGate('class-coordinate', self::NAME, SymbolLevel::Class_, 'declaration', self::kindIn('class-coordinate', [SymbolType::Class_]), 'The subject is outside the class coordinate.'),
                self::populationGate('class-maximum', self::NAME, SymbolLevel::Class_, 'declaration', self::keyPresent('class-maximum', [MetricName::agg(MetricName::COMPLEXITY_NPATH, AggregationStrategy::Max)], absenceBoundaries: [MetricName::DESIGN_IS_INTERFACE => 1, MetricName::SIZE_METHOD_COUNT => 0]), 'Maximum method complexity was not published.'),
            ),
        ];
    }

    /**
     * Returns a human-readable severity category for the given NPath value.
     *
     * Categories are based on absolute NPath values, independent of configured thresholds.
     */
    private function getCategoryLabel(int $npath): string
    {
        return match (true) {
            $npath >= NpathArithmetic::LIMIT => 'capped',
            $npath === 1 => 'model minimum',
            $npath > 1_000_000 => 'extreme',
            $npath > 10_000 => 'very high',
            $npath > 1_000 => 'high',
            default => 'moderate',
        };
    }

    /**
     * @return list<Finding>
     */
    private function analyzeMethodLevel(AnalysisContext $context): array
    {
        \assert($this->options instanceof NpathComplexityOptions);
        $methodOptions = $this->options->callable;

        $findings = [];

        foreach ($this->admittedDeclarations($context, self::channelDeclarations()[self::NAME], $context->metrics->allCallables(), SymbolLevel::Callable, 'callable-value', unit: 'callable') as [$methodInfo, $subject, $metrics]) {
            $npath = $metrics->get(MetricName::COMPLEXITY_NPATH);

            $npathValue = (int) $npath;

            /** @var MethodNpathComplexityOptions $effectiveMethodOptions */
            $effectiveMethodOptions = $this->getEffectiveOptions($context, $methodOptions, $subject);
            $severity = $effectiveMethodOptions->getSeverity($npathValue);

            if ($severity !== null) {
                $threshold = $severity === Severity::Error ? $effectiveMethodOptions->error : $effectiveMethodOptions->warning;
                $text = $this->describeCallableFinding($npathValue, $threshold, $metrics);

                $findings[] = new Finding(
                    location: new Location($methodInfo->file, $methodInfo->line),
                    subject: $subject,
                    symbolPath: $subject->toSymbolPath(),
                    ruleName: $this->getName(),
                    code: self::NAME,
                    message: $text['message'],
                    severity: $severity,
                    metricValue: $npathValue,
                    recommendation: $text['recommendation'],
                    threshold: (float) $threshold,
                );
            }
        }

        return $findings;
    }

    /**
     * @return array{message: string, recommendation: string}
     */
    private function describeCallableFinding(int $npathValue, int $threshold, MetricBag $metrics): array
    {
        $categoryLabel = $this->getCategoryLabel($npathValue);
        $factors = $metrics->entries('npath-complexity.factors');
        $chain = $this->formatChain($factors, $npathValue);

        return [
            'message' => \sprintf('NPath complexity is %d (%s), ' . ThresholdCrossing::of($npathValue, $threshold)->value . ' threshold of %d.%s', $npathValue, $categoryLabel, $threshold, $chain !== '' ? " {$chain}." : ''),
            'recommendation' => match (true) {
                $npathValue >= NpathArithmetic::LIMIT => 'The capped value is a lower bound.',
                $factors === [] => 'NPath does not establish which paths are feasible.',
                \count($factors) === 1 => 'Inspect the branches inside the recorded statement.',
                default => 'Check which combinations of these branches can occur together.',
            },
        ];
    }

    /**
     * @return list<Finding>
     */
    private function analyzeClassLevel(AnalysisContext $context): array
    {
        \assert($this->options instanceof NpathComplexityOptions);
        $classOptions = $this->options->class;

        $findings = [];

        foreach ($this->admittedDeclarations($context, self::channelDeclarations()[self::NAME], $context->metrics->allClassDeclarations(), SymbolLevel::Class_, 'class-maximum', 'class-coordinate') as [$classInfo, $subject, $metrics]) {
            $maxNpath = $metrics->get(MetricName::agg(MetricName::COMPLEXITY_NPATH, AggregationStrategy::Max));

            $maxNpathValue = (int) $maxNpath;

            /** @var ClassNpathComplexityOptions $effectiveClassOptions */
            $effectiveClassOptions = $this->getEffectiveOptions($context, $classOptions, $subject);
            $severity = $effectiveClassOptions->getSeverity($maxNpathValue);

            if ($severity !== null) {
                $categoryLabel = $this->getCategoryLabel($maxNpathValue);
                $threshold = $severity === Severity::Error ? $effectiveClassOptions->maxError : $effectiveClassOptions->maxWarning;

                $findings[] = new Finding(
                    location: new Location($classInfo->file, $classInfo->line),
                    subject: $subject,
                    symbolPath: $subject->toSymbolPath(),
                    ruleName: $this->getName(),
                    code: self::NAME,
                    message: \sprintf('Maximum NPath complexity among methods and property hooks is %d (%s), ' . ThresholdCrossing::of($maxNpathValue, $threshold)->value . ' threshold of %d.', $maxNpathValue, $categoryLabel, $threshold),
                    severity: $severity,
                    metricValue: $maxNpathValue,
                    recommendation: 'Check the callable with this NPath before drawing conclusions about the class.',
                    threshold: (float) $threshold,
                );
            }
        }

        return $findings;
    }

    /**
     * Formats a compact multiplicative chain of top NPath factors.
     *
     * Returns empty string if no factor data is available.
     *
     * @param list<array<string, bool|float|int|string>> $entries
     */
    private function formatChain(array $entries, int $npath): string
    {
        if ($entries === []) {
            return '';
        }

        // Sort by factor descending, take top 3
        usort($entries, static fn(array $a, array $b): int => $b['factor'] <=> $a['factor']);
        $top = \array_slice($entries, 0, 3);

        $parts = [];

        foreach ($top as $entry) {
            $type = (string) $entry['type'];
            $factor = (int) $entry['factor'];
            $line = (int) $entry['line'];

            $parts[] = \sprintf('×%d %s L%d', $factor, $type, $line);
        }

        $label = $npath >= NpathArithmetic::LIMIT ? 'Recorded factors (later statements may be missing)' : 'Top factors';

        return $label . ': ' . implode(', ', $parts);
    }

    /**
     * Declared, never inferred from the options class: `@qmx-threshold` can
     * retune this rule. See
     * {@see \Qualimetrix\Analysis\Finding\Contract\Rule\ThresholdOverrideSupportReader},
     * which also explains why this is a constant and why it is declared last.
     */
    public const bool SUPPORTS_THRESHOLD_OVERRIDE = true;
}
