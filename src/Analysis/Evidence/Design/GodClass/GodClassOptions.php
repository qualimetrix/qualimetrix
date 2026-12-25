<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Design\GodClass;

use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\ResolvedRuleOptionValues;

use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\RuleOptionKeySet;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\RuleOptionShape;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\ThresholdBoundary;
use Qualimetrix\Analysis\Finding\Contract\Rule\Override\OverrideValidatorInterface;
use Qualimetrix\Analysis\Finding\Contract\Rule\Override\WarningOnlyValidator;
use Qualimetrix\Analysis\Finding\Contract\Rule\RuleOptionsInterface;
use Qualimetrix\Analysis\Finding\Contract\Rule\ThresholdAwareOptionsInterface;
use Qualimetrix\Analysis\Finding\Contract\Severity;

/**
 * Options for GodClassRule.
 *
 * God Class detection uses Lanza & Marinescu criteria:
 * - WMC >= 47 (high complexity)
 * - LCOM4 >= 3 (low cohesion)
 * - TCC < 0.33 (low tight class cohesion, inverted)
 * - classLoc >= 300 (large size)
 *
 * A class is a God Class when it matches minCriteria out of evaluable criteria.
 *
 * `@qmx-threshold design.god-class W` maps W to `minCriteria` (the gate
 * deciding how many matched criteria are required to flag the class). The
 * `error` value has no separate threshold in this rule — Error severity is
 * emitted when all evaluable criteria match — so the `error` parameter of
 * the annotation is ignored. Use the `wmc_threshold`, `lcom_threshold`,
 * `tcc_threshold`, `class_loc_threshold` config keys to tune per-criterion
 * thresholds.
 *
 * @qmx-threshold coupling.instability 0.818182 -- The ninth efferent edge is `ThresholdBoundary`,
 * required so an options class can name every limit it applies; the eighth, `RuleOptionShape`,
 * declares the value form of each key it accepts. Ca=2, Ce=9 puts this at 0.8182. A rule options
 * class is efferent by construction: it names the option vocabulary it accepts and almost nothing
 * names it back. The sibling options classes with a single afferent edge compute higher still and
 * are not judged at all, because `min_afferent: 2` filters them out; this class is judged only
 * because one extra consumer names it, which makes the ranking the wrong way round and is the
 * metric mis-modelling the shape rather than a defect to refactor. The next efferent edge is still
 * reported: it takes Ce to 10 and instability to 0.833.
 */
final readonly class GodClassOptions implements RuleOptionsInterface, ThresholdAwareOptionsInterface
{
    public function __construct(
        public bool $enabled = true,
        public int $wmcThreshold = 47,
        public int $lcomThreshold = 3,
        public float $tccThreshold = 0.33,
        public int $classLocThreshold = 300,
        public int $minCriteria = 3,
        public int $minMethods = 3,
        public bool $excludeReadonly = true,
    ) {}

    public static function fromResolved(ResolvedRuleOptionValues $config): self
    {
        return new self(
            enabled: $config->boolean('enabled', true),
            wmcThreshold: $config->integer('wmc-threshold', 47),
            lcomThreshold: $config->integer('lcom-threshold', 3),
            tccThreshold: $config->number('tcc-threshold', 0.33),
            classLocThreshold: $config->integer('class-loc-threshold', 300),
            minCriteria: $config->integer('min-criteria', 3),
            minMethods: $config->integer('min-methods', 3),
            excludeReadonly: $config->boolean('exclude-readonly', true),
        );
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /**
     * Severity is determined by the rule's analyze() logic, not here.
     * This method satisfies the interface contract.
     */
    public function getSeverity(int|float $value): ?Severity
    {
        // Severity is determined inline in analyze() based on matchedCount vs evaluableCount
        return $value > 0 ? Severity::Warning : null;
    }

    /**
     * Maps `@qmx-threshold design.god-class W` to `minCriteria` override.
     * The `error` parameter is ignored — this rule has no separate error threshold.
     */
    public function withOverride(int|float|null $warning, int|float|null $error): static
    {
        return new static(
            enabled: $this->enabled,
            wmcThreshold: $this->wmcThreshold,
            lcomThreshold: $this->lcomThreshold,
            tccThreshold: $this->tccThreshold,
            classLocThreshold: $this->classLocThreshold,
            minCriteria: $warning !== null ? (int) $warning : $this->minCriteria,
            minMethods: $this->minMethods,
            excludeReadonly: $this->excludeReadonly,
        );
    }

    public static function getOverrideValidator(): OverrideValidatorInterface
    {
        return WarningOnlyValidator::instance();
    }

    /**
     * `design.god-class` reports `$matchedCount`, and `GodClassRule` warns from
     * `matchedCount >= minCriteria` upwards. The decision is made inside the
     * rule rather than through {@see self::getSeverity()}, which stays a stub —
     * so this member, not that method, is what the channel is judged against.
     */
    public function warningBoundary(): int
    {
        return $this->minCriteria;
    }

    /** @return list<ThresholdBoundary> */
    public function boundaries(): array
    {
        return ThresholdBoundary::whereHigherIsWorse($this->minCriteria);
    }

    public static function acceptedOptionKeys(): RuleOptionKeySet
    {
        return RuleOptionKeySet::of([
            'class-loc-threshold' => RuleOptionShape::integer()->orNull(),
            'exclude-readonly' => RuleOptionShape::boolean()->orNull(),
            'lcom-threshold' => RuleOptionShape::integer()->orNull(),
            'min-criteria' => RuleOptionShape::integer()->orNull(),
            'min-methods' => RuleOptionShape::integer()->orNull(),
            'tcc-threshold' => RuleOptionShape::number()->orNull(),
            'wmc-threshold' => RuleOptionShape::integer()->orNull(),
        ])->overriddenAs(['warning' => 'min-criteria']);
    }
}
