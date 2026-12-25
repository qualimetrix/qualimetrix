<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\CodeSmell\ParameterCount;

use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\BandDirection;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\NoConfiguredBoundary;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\ResolvedRuleOptionValues;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\RuleOptionKeySet;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\RuleOptionShape;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\RuleOptionSurface;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\ThresholdPair;
use Qualimetrix\Analysis\Finding\Contract\Rule\Override\StandardOverrideValidatorTrait;
use Qualimetrix\Analysis\Finding\Contract\Rule\RuleOptionsInterface;
use Qualimetrix\Analysis\Finding\Contract\Rule\ThresholdAwareOptionsInterface;
use Qualimetrix\Analysis\Finding\Contract\Rule\ThresholdOptionQueries;

/**
 * Options for LongParameterListRule.
 *
 * Checks the number of parameters in a method/function.
 * Thresholds based on common industry standards:
 * - <= 3 parameters: good
 * - 4+ parameters: warning, consider introducing a parameter object
 * - 6+ parameters: error, definitely needs refactoring
 *
 * Readonly Value Object constructors (all promoted properties, empty body) use
 * separate, higher thresholds since many parameters are valid design for typed
 * data containers.
 *
 * The declared VO band is separate from the ordinary parameter band; a
 * written `vo-threshold` spreads only to its own warning and error halves.
 */
final readonly class LongParameterListOptions implements RuleOptionsInterface, ThresholdAwareOptionsInterface
{
    use ThresholdOptionQueries;

    use StandardOverrideValidatorTrait;

    public function __construct(
        public bool $enabled = true,
        public int $warning = 4,
        public int $error = 6,
        public int $voWarning = 8,
        public int $voError = 12,
    ) {}

    public static function fromResolved(ResolvedRuleOptionValues $config): self
    {
        $thresholds = ThresholdPair::fromResolved($config, RuleOptionSurface::bandFor(self::class, 'threshold'), 4, 6);
        $voThresholds = ThresholdPair::fromResolved($config, RuleOptionSurface::bandFor(self::class, 'vo-threshold'), 8, 12);
        return new self(
            enabled: $config->boolean('enabled', true),
            warning: $thresholds->integerWarning(),
            error: $thresholds->integerError(),
            voWarning: $voThresholds->integerWarning(),
            voError: $voThresholds->integerError(),
        );
    }

    /**
     * The options a value-object constructor is judged by: the same class
     * holding the VO band as its ordinary one, so an override and a severity
     * need no second spelling for that branch.
     */
    public function forValueObjectConstructor(): self
    {
        return new self($this->enabled, $this->voWarning, $this->voError, $this->voWarning, $this->voError);
    }

    public function withOverride(int|float|null $warning, int|float|null $error): static
    {
        return new static(
            enabled: $this->enabled,
            warning: $warning !== null ? (int) $warning : $this->warning,
            error: $error !== null ? (int) $error : $this->error,
            voWarning: $this->voWarning,
            voError: $this->voError,
        );
    }

    public static function acceptedOptionKeys(): RuleOptionKeySet
    {
        return RuleOptionKeySet::of([
            'error' => RuleOptionShape::integer()->orNull(),
            'threshold' => RuleOptionShape::integer()->orNull(),
            'vo-error' => RuleOptionShape::integer()->orNull(),
            'vo-threshold' => RuleOptionShape::integer()->orNull(),
            'vo-warning' => RuleOptionShape::integer()->orNull(),
            'warning' => RuleOptionShape::integer()->orNull(),
        ])->band('threshold', 'warning', 'error', BandDirection::Rising)->band('vo-threshold', 'vo-warning', 'vo-error', BandDirection::Rising);
    }
    public function warningBoundary(): NoConfiguredBoundary
    {
        return NoConfiguredBoundary::MoreThanOneBoundary;
    }

    protected function thresholdPair(): ThresholdPair
    {
        return new ThresholdPair($this->warning, $this->error);
    }

}
