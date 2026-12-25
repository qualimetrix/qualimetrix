<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Design\DataClass;

use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\ResolvedRuleOptionValues;

use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\RuleOptionKeySet;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\RuleOptionShape;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\ThresholdBoundary;
use Qualimetrix\Analysis\Finding\Contract\Rule\Override\IndependentAxisValidator;
use Qualimetrix\Analysis\Finding\Contract\Rule\Override\OverrideValidatorInterface;
use Qualimetrix\Analysis\Finding\Contract\Rule\RuleOptionsInterface;
use Qualimetrix\Analysis\Finding\Contract\Rule\ThresholdAwareOptionsInterface;
use Qualimetrix\Analysis\Finding\Contract\Severity;

/**
 * Options for DataClassRule.
 *
 * A Data Class exposes state rather than behaviour: a low share of functional
 * public methods (WOC) combined with low complexity (WMC). The 33% default
 * follows the 1/3 cut-off of Lanza & Marinescu.
 *
 * `@qmx-threshold design.data-class W E` maps W to `wocThreshold`
 * (maximum WOC to flag) and E to `wmcThreshold` (maximum WMC to flag).
 * Both conditions must hold for the rule to flag a class.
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
final readonly class DataClassOptions implements RuleOptionsInterface, ThresholdAwareOptionsInterface
{
    public function __construct(
        public bool $enabled = true,
        public int $wocThreshold = 33,
        public int $wmcThreshold = 10,
        public int $minMembers = 3,
        public bool $excludeReadonly = true,
        public bool $excludePromotedOnly = true,
        public bool $excludeExceptions = true,
    ) {}

    public static function fromResolved(ResolvedRuleOptionValues $config): self
    {
        return new self(
            enabled: $config->boolean('enabled', true),
            wocThreshold: $config->integer('woc-threshold', 33),
            wmcThreshold: $config->integer('wmc-threshold', 10),
            minMembers: $config->integer('min-members', 3),
            excludeReadonly: $config->boolean('exclude-readonly', true),
            excludePromotedOnly: $config->boolean('exclude-promoted-only', true),
            excludeExceptions: $config->boolean('exclude-exceptions', true),
        );
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /**
     * Satisfies the interface contract. Severity is determined inline in analyze()
     * because Data Class detection uses multi-metric conditions (WOC + WMC),
     * not a single threshold value.
     */
    public function getSeverity(int|float $value): Severity
    {
        return Severity::Warning;
    }

    /**
     * Maps `@qmx-threshold design.data-class W E` to (`wocThreshold`,
     * `wmcThreshold`). Null keeps the original value per threshold.
     * Both axes are upper bounds, so W below E is not an ordering error.
     */
    public function withOverride(int|float|null $warning, int|float|null $error): static
    {
        return new static(
            enabled: $this->enabled,
            wocThreshold: $warning !== null ? (int) $warning : $this->wocThreshold,
            wmcThreshold: $error !== null ? (int) $error : $this->wmcThreshold,
            minMembers: $this->minMembers,
            excludeReadonly: $this->excludeReadonly,
            excludePromotedOnly: $this->excludePromotedOnly,
            excludeExceptions: $this->excludeExceptions,
        );
    }

    public static function getOverrideValidator(): OverrideValidatorInterface
    {
        return IndependentAxisValidator::instance();
    }

    /**
     * `design.data-class` reports WOC and worsens downwards: `DataClassRule`
     * emits while `woc <= wocThreshold`, so this member is the boundary on the
     * reported axis. `wmcThreshold` gates a second metric and does not compete
     * for the answer, exactly as `minAfferent` and `minStatements` gate
     * elsewhere without stopping their classes from naming a boundary.
     *
     * The decision runs inside the rule; {@see self::getSeverity()} is a stub
     * and cannot witness this number.
     */
    public function warningBoundary(): int
    {
        return $this->wocThreshold;
    }

    /**
     * Both cut-offs are upper bounds of what is reported, so raising either
     * reports more classes.
     *
     * @return list<ThresholdBoundary>
     */
    public function boundaries(): array
    {
        return ThresholdBoundary::whereLowerIsWorse($this->wocThreshold, $this->wmcThreshold);
    }

    public static function acceptedOptionKeys(): RuleOptionKeySet
    {
        return RuleOptionKeySet::of([
            'exclude-exceptions' => RuleOptionShape::boolean()->orNull(),
            'exclude-promoted-only' => RuleOptionShape::boolean()->orNull(),
            'exclude-readonly' => RuleOptionShape::boolean()->orNull(),
            'min-members' => RuleOptionShape::integer()->orNull(),
            'wmc-threshold' => RuleOptionShape::integer()->orNull(),
            'woc-threshold' => RuleOptionShape::integer()->orNull(),
        ])->overriddenAs(['warning' => 'woc-threshold', 'error' => 'wmc-threshold']);
    }
}
