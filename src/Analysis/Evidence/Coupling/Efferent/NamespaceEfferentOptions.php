<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Coupling\Efferent;

use Qualimetrix\Analysis\Evidence\Coupling\NamespaceLimit\NamespaceBand;
use Qualimetrix\Analysis\Evidence\Coupling\NamespaceLimit\NamespaceLimits;
use Qualimetrix\Analysis\Finding\Contract\Rule\LevelOptionsInterface;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\ResolvedRuleOptionValues;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\RuleOptionKeySet;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\ThresholdPair;
use Qualimetrix\Analysis\Finding\Contract\Rule\Override\StandardOverrideValidatorTrait;
use Qualimetrix\Analysis\Finding\Contract\Rule\ThresholdAwareOptionsInterface;

/** Limits on the outside classes the declarations of one namespace depend on. Off until a limit or a switch is written. */
final readonly class NamespaceEfferentOptions implements LevelOptionsInterface, ThresholdAwareOptionsInterface
{
    use NamespaceBand;
    use StandardOverrideValidatorTrait;

    public const int WARNING = 40;
    public const int ERROR = 60;

    public function __construct(
        public bool $enabled = false,
        public int $warning = self::WARNING,
        public int $error = self::ERROR,
        public NamespaceLimits $limits = new NamespaceLimits(),
        private ?string $selector = null,
    ) {}

    public static function acceptedOptionKeys(): RuleOptionKeySet
    {
        return self::keys([]);
    }

    private static function configured(ResolvedRuleOptionValues $config, ThresholdPair $band, NamespaceLimits $limits): self
    {
        return new self($config->boolean('enabled', self::limited($config, $limits)), $band->integerWarning(), $band->integerError(), $limits);
    }

    private function selected(ThresholdPair $band, string $selector): self
    {
        return new self($this->enabled, $band->integerWarning(), $band->integerError(), selector: $selector);
    }

    public function withOverride(int|float|null $warning, int|float|null $error): static
    {
        return new static($this->enabled, (int) ($warning ?? $this->warning), (int) ($error ?? $this->error), $this->limits, $this->selector);
    }
}
