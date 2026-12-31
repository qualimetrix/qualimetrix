<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Coupling\Efferent;

use Qualimetrix\Analysis\Evidence\Coupling\NamespaceLimit\NamespaceBand;
use Qualimetrix\Analysis\Evidence\Coupling\NamespaceLimit\NamespaceLimits;
use Qualimetrix\Analysis\Evidence\Coupling\NamespaceLimit\ReadsNamespaceLimits;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\ResolvedRuleOptionValues;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\RuleOptionKeySet;

/** Limits on the outside classes the declarations of one namespace depend on. Off until a limit or a switch is written. */
final readonly class NamespaceEfferentOptions extends NamespaceBand
{
    use ReadsNamespaceLimits;

    protected function minimum(): array
    {
        return [];
    }

    public const int WARNING = 40;
    public const int ERROR = 60;

    public function __construct(
        public bool $enabled = false,
        int $warning = self::WARNING,
        int $error = self::ERROR,
        NamespaceLimits $limits = new NamespaceLimits(),
    ) {
        parent::__construct($warning, $error, $limits);
    }

    public static function acceptedOptionKeys(): RuleOptionKeySet
    {
        return NamespaceLimits::keys([]);
    }

    protected static function configured(ResolvedRuleOptionValues $config, int $warning, int $error, NamespaceLimits $limits): static
    {
        return new static(
            $config->boolean('enabled', self::limited($config, $limits)),
            $warning,
            $error,
            $limits,
        );
    }

    protected function selected(int $warning, int $error, NamespaceLimits $limits): static
    {
        return new static($this->enabled, $warning, $error, limits: $limits);
    }

    public function withOverride(int|float|null $warning, int|float|null $error): static
    {
        return new static(
            $this->enabled,
            (int) ($warning ?? $this->warning),
            (int) ($error ?? $this->error),
            $this->limits->overridden($warning, $error),
        );
    }
}
