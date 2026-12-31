<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Coupling\Cbo;

use Qualimetrix\Analysis\Evidence\Coupling\NamespaceLimit\NamespaceBand;
use Qualimetrix\Analysis\Evidence\Coupling\NamespaceLimit\NamespaceLimits;
use Qualimetrix\Analysis\Finding\Contract\Rule\LevelOptionsInterface;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\ResolvedRuleOptionValues;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\RuleOptionKeySet;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\RuleOptionShape;
use Qualimetrix\Analysis\Finding\Contract\Rule\Override\StandardOverrideValidatorTrait;
use Qualimetrix\Analysis\Finding\Contract\Rule\ThresholdAwareOptionsInterface;
use Qualimetrix\Analysis\Finding\Contract\Threshold\NamespaceControl;

/**
 * Options for namespace-level CBO (Coupling Between Objects) checks.
 *
 * Limits count distinct namespaces linked to this namespace's own declarations.
 *
  * @qmx-threshold coupling.instability 0.833335 -- This subject implements an owner-declared outward protocol with intentionally few incoming readers; the finite boundary preserves visibility of additional dependencies.
 */
final readonly class NamespaceCboOptions implements LevelOptionsInterface, ThresholdAwareOptionsInterface, NamespaceControl
{
    use NamespaceBand;

    use StandardOverrideValidatorTrait;

    private function minimumClasses(): int
    {
        return $this->minClassCount;
    }

    public const int WARNING = 14;
    public const int ERROR = 20;

    public function __construct(
        public bool $enabled = false,
        public int $warning = self::WARNING,
        public int $error = self::ERROR,
        public int $minClassCount = 3,
        public NamespaceLimits $limits = new NamespaceLimits(),
        private ?string $selector = null,
        public string $warningSource = 'default',
        public string $errorSource = 'default',
    ) {}

    private static function configured(ResolvedRuleOptionValues $config, int $warning, int $error, NamespaceLimits $limits): self
    {
        $configured = self::limited($config, $limits) || $config->node('min-class-count') !== null;
        return new self(
            enabled: $config->boolean('enabled', $configured),
            warning: $warning,
            error: $error,
            minClassCount: $config->integer('min-class-count', 3),
            limits: $limits,
            warningSource: $config->writtenBy('warning') ?? 'default',
            errorSource: $config->writtenBy('error') ?? 'default',
        );
    }

    public static function acceptedOptionKeys(): RuleOptionKeySet
    {
        return NamespaceLimits::keys(['min-class-count' => RuleOptionShape::integer()->orNull()]);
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
            warningSource: $warning === null ? $this->warningSource : 'override',
            errorSource: $error === null ? $this->errorSource : 'override',
        );
    }

    private function selected(int $warning, int $error, string $selector, string $warningSource, string $errorSource): self
    {
        return new self($this->enabled, $warning, $error, $this->minClassCount, selector: $selector, warningSource: $warningSource, errorSource: $errorSource);
    }

}
