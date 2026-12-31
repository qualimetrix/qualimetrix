<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Coupling\Efferent;

use Qualimetrix\Analysis\Evidence\Coupling\NamespaceLimit\NamespaceBand;
use Qualimetrix\Analysis\Evidence\Coupling\NamespaceLimit\NamespaceLimits;
use Qualimetrix\Analysis\Finding\Contract\Rule\LevelOptionsInterface;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\ResolvedRuleOptionValues;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\RuleOptionKeySet;
use Qualimetrix\Analysis\Finding\Contract\Rule\Override\StandardOverrideValidatorTrait;
use Qualimetrix\Analysis\Finding\Contract\Rule\ThresholdAwareOptionsInterface;
use Qualimetrix\Analysis\Finding\Contract\Threshold\NamespaceControl;

/** Limits on the outside classes the declarations of one namespace depend on. Off until a limit or a switch is written. */
final readonly class NamespaceEfferentOptions implements LevelOptionsInterface, ThresholdAwareOptionsInterface, NamespaceControl
{
    use NamespaceBand;
    use StandardOverrideValidatorTrait;

    private function minimumClasses(): null
    {
        return null;
    }

    public const int WARNING = 40;
    public const int ERROR = 60;

    public function __construct(
        public bool $enabled = false,
        public int $warning = self::WARNING,
        public int $error = self::ERROR,
        public NamespaceLimits $limits = new NamespaceLimits(),
        private ?string $selector = null,
        public string $warningSource = 'default',
        public string $errorSource = 'default',
    ) {}

    public static function acceptedOptionKeys(): RuleOptionKeySet
    {
        return NamespaceLimits::keys([]);
    }

    private static function configured(ResolvedRuleOptionValues $config, int $warning, int $error, NamespaceLimits $limits): self
    {
        return new self(
            $config->boolean('enabled', self::limited($config, $limits)),
            $warning,
            $error,
            $limits,
            warningSource: $config->writtenBy('warning') ?? 'default',
            errorSource: $config->writtenBy('error') ?? 'default',
        );
    }

    private function selected(int $warning, int $error, string $selector, string $warningSource, string $errorSource): self
    {
        return new self($this->enabled, $warning, $error, selector: $selector, warningSource: $warningSource, errorSource: $errorSource);
    }

    public function withOverride(int|float|null $warning, int|float|null $error): static
    {
        return new static(
            $this->enabled,
            (int) ($warning ?? $this->warning),
            (int) ($error ?? $this->error),
            $this->limits,
            $this->selector,
            $warning === null ? $this->warningSource : 'override',
            $error === null ? $this->errorSource : 'override',
        );
    }
}
