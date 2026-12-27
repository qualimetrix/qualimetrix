<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\ComputedMetrics\Finding;

use Qualimetrix\Analysis\Evidence\ComputedMetrics\Contract\Definition\ComputedMetricDefinition;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Location;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\ThresholdBoundary;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Analysis\Finding\Contract\Threshold\ThresholdOverride;
use Qualimetrix\Core\Symbol\MetricSubject;
use Qualimetrix\Core\Symbol\SymbolPath;

final class ComputedMetricFindingBuilder
{
    public function build(
        ComputedMetricDefinition $definition,
        float $value,
        MetricSubject $subject,
        SymbolPath $symbolPath,
        Location $location,
        string $ruleName,
        ?ThresholdOverride $override = null,
    ): ?Finding {
        [$warning, $error] = self::limits($definition, $override);
        $severity = $this->severity($definition, $value, $warning, $error);
        if ($severity === null) {
            return null;
        }

        $threshold = $severity === Severity::Error ? $error : $warning;
        \assert($threshold !== null);
        $operator = $definition->inverted ? 'below' : 'above';
        $display = self::display($value);
        $limit = self::display($threshold);
        $qualification = $display === $limit ? ' before rounding' : '';

        return new Finding(
            location: $location,
            subject: $subject,
            symbolPath: $symbolPath,
            ruleName: $ruleName,
            code: $definition->name,
            message: \sprintf('%s: %s = %s (%s threshold: %s %s%s)', $symbolPath->toString(), $definition->name, $display, $severity->value, $operator, $limit, $qualification),
            severity: $severity,
            metricValue: round($value, 1),
            threshold: $threshold,
        );
    }

    private static function display(float $value): string
    {
        $text = \sprintf('%.1F', $value);

        return $text === '-0.0' ? '0.0' : $text;
    }

    /**
     * What a value of this definition is judged against under the override.
     *
     * @return list<ThresholdBoundary>
     */
    public function boundaries(ComputedMetricDefinition $definition, ?ThresholdOverride $override): array
    {
        [$warning, $error] = self::limits($definition, $override);

        return $definition->inverted
            ? ThresholdBoundary::whereLowerIsWorse($warning, $error)
            : ThresholdBoundary::whereHigherIsWorse($warning, $error);
    }

    /** @return array{int|float|null, int|float|null} */
    private static function limits(ComputedMetricDefinition $definition, ?ThresholdOverride $override): array
    {
        return [
            $override->warning ?? $definition->warningThreshold,
            $override->error ?? $definition->errorThreshold,
        ];
    }

    private function severity(ComputedMetricDefinition $definition, float $value, int|float|null $warning, int|float|null $error): ?Severity
    {
        if ($definition->inverted) {
            if ($error !== null && $value < $error) {
                return Severity::Error;
            }
            if ($warning !== null && $value < $warning) {
                return Severity::Warning;
            }
        } else {
            if ($error !== null && $value > $error) {
                return Severity::Error;
            }
            if ($warning !== null && $value > $warning) {
                return Severity::Warning;
            }
        }

        return null;
    }
}
