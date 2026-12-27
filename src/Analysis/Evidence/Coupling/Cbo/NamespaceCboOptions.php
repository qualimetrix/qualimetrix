<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Coupling\Cbo;

use Qualimetrix\Analysis\Evidence\Coupling\NamespaceLimit\NamespaceBand;
use Qualimetrix\Analysis\Evidence\Coupling\NamespaceLimit\NamespaceLimits;
use Qualimetrix\Analysis\Finding\Contract\Rule\LevelOptionsInterface;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\ResolvedRuleOptionValues;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\RuleOptionKeySet;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\RuleOptionShape;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\ThresholdPair;
use Qualimetrix\Analysis\Finding\Contract\Rule\Override\StandardOverrideValidatorTrait;
use Qualimetrix\Analysis\Finding\Contract\Rule\ThresholdAwareOptionsInterface;

/**
 * Options for namespace-level CBO (Coupling Between Objects) checks.
 *
 * CBO = |Ca ∪ Ce|
 * - Low CBO (<14): weakly coupled
 * - Medium CBO (14-19): acceptable (warning)
 * - High CBO (>=20): tightly coupled (error)
 *
  * @qmx-threshold coupling.instability 0.833335 -- This subject implements an owner-declared outward protocol with intentionally few incoming readers; the finite boundary preserves visibility of additional dependencies.
 */
final readonly class NamespaceCboOptions implements LevelOptionsInterface, ThresholdAwareOptionsInterface
{
    use NamespaceBand;

    use StandardOverrideValidatorTrait;

    public const int WARNING = 14;
    public const int ERROR = 20;

    public function __construct(
        public bool $enabled = false,
        public int $warning = self::WARNING,
        public int $error = self::ERROR,
        public int $minClassCount = 3,
        public NamespaceLimits $limits = new NamespaceLimits(),
        private ?string $selector = null,
    ) {}

    private static function configured(ResolvedRuleOptionValues $config, ThresholdPair $thresholds, NamespaceLimits $limits): self
    {
        $configured = self::limited($config, $limits) || $config->node('min-class-count') !== null;
        return new self(
            enabled: $config->boolean('enabled', $configured),
            warning: $thresholds->integerWarning(),
            error: $thresholds->integerError(),
            minClassCount: $config->integer('min-class-count', 3),
            limits: $limits,
        );
    }

    public static function acceptedOptionKeys(): RuleOptionKeySet
    {
        return self::keys(['min-class-count' => RuleOptionShape::integer()->orNull()]);
    }

    public function withOverride(int|float|null $warning, int|float|null $error): static
    {
        return new static(
            enabled: $this->enabled,
            warning: $warning !== null ? (int) $warning : $this->warning,
            error: $error !== null ? (int) $error : $this->error,
            minClassCount: $this->minClassCount,
            limits: $this->limits,
            selector: $this->selector,
        );
    }

    private function selected(ThresholdPair $band, string $selector): self
    {
        return new self($this->enabled, $band->integerWarning(), $band->integerError(), $this->minClassCount, selector: $selector);
    }

}
