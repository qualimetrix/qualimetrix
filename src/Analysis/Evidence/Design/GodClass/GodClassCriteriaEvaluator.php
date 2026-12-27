<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Design\GodClass;

use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricName;

/**
 * Evaluates the four independent Lanza & Marinescu God Class criteria (WMC,
 * LCOM, TCC, class LOC) for a single class.
 *
 * Extracted out of {@see GodClassRule::analyze()} so that each criterion is a
 * small, independently testable predicate instead of four inline branches
 * multiplying the enclosing method's NPath complexity. This class performs
 * no AST traversal — it only reads metrics already computed by collectors,
 * same as the rule it serves (see CLAUDE.md, sections 2 and 3).
 *
 * Missing and guarded criteria retain the reason for skipping them.
 */
final class GodClassCriteriaEvaluator
{
    /**
     * @return list<GodClassCriterionResult>
     */
    public static function evaluate(MetricBag $metrics, GodClassOptions $options): array
    {
        return [
            self::wmc($metrics, $options),
            self::lcom($metrics, $options),
            self::tcc($metrics, $options),
            self::classLoc($metrics, $options),
        ];
    }

    /**
     * WMC >= wmcThreshold (high complexity).
     */
    private static function wmc(MetricBag $metrics, GodClassOptions $options): GodClassCriterionResult
    {
        $wmc = $metrics->get(MetricName::COMPLEXITY_WMC);
        if ($wmc === null) {
            return new GodClassCriterionResult(null, 'WMC unavailable');
        }

        $value = (int) $wmc;
        $matched = $value >= $options->wmcThreshold;

        return new GodClassCriterionResult(
            matched: $matched,
            message: \sprintf('WMC %d %s %d', $value, $matched ? '>=' : '<', $options->wmcThreshold),
        );
    }

    /**
     * LCOM4 >= lcomThreshold, excluded from the denominator when TCC >= 0.5.
     */
    private static function lcom(MetricBag $metrics, GodClassOptions $options): GodClassCriterionResult
    {
        $lcom = $metrics->get(MetricName::COHESION_LCOM);
        if ($lcom === null) {
            return new GodClassCriterionResult(null, 'LCOM4 unavailable');
        }

        $tcc = $metrics->get(MetricName::COHESION_TCC);
        if ($tcc !== null && (float) $tcc >= 0.5) {
            return new GodClassCriterionResult(null, 'LCOM4 excluded by TCC >= 0.5');
        }

        $value = (int) $lcom;
        $matched = $value >= $options->lcomThreshold;

        return new GodClassCriterionResult(
            matched: $matched,
            message: \sprintf('LCOM4 %d %s %d', $value, $matched ? '>=' : '<', $options->lcomThreshold),
        );
    }

    /**
     * TCC < tccThreshold (low tight class cohesion — inverted, low is bad).
     */
    private static function tcc(MetricBag $metrics, GodClassOptions $options): GodClassCriterionResult
    {
        $tcc = $metrics->get(MetricName::COHESION_TCC);
        if ($tcc === null) {
            return new GodClassCriterionResult(null, 'TCC unavailable');
        }

        $value = (float) $tcc;
        $matched = $value < $options->tccThreshold;

        return new GodClassCriterionResult(
            matched: $matched,
            message: \sprintf('TCC %s %s %s', $value, $matched ? '<' : '>=', $options->tccThreshold),
        );
    }

    /**
     * classLoc >= classLocThreshold (large size).
     */
    private static function classLoc(MetricBag $metrics, GodClassOptions $options): GodClassCriterionResult
    {
        $classLoc = $metrics->get(MetricName::SIZE_CLASS_LOC);
        if ($classLoc === null) {
            return new GodClassCriterionResult(null, 'Class LOC unavailable');
        }

        $value = (int) $classLoc;
        $matched = $value >= $options->classLocThreshold;

        return new GodClassCriterionResult(
            matched: $matched,
            message: \sprintf('class LOC %d %s %d', $value, $matched ? '>=' : '<', $options->classLocThreshold),
        );
    }
}
