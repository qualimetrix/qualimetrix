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

    /** @param array{warning: string, error: string} $sources */
    public function __construct(
        public bool $enabled = false,
        int $warning = self::WARNING,
        int $error = self::ERROR,
        NamespaceLimits $limits = new NamespaceLimits(),
        ?string $selector = null,
        array $sources = ['warning' => 'default', 'error' => 'default'],
    ) {
        parent::__construct($warning, $error, $limits, $selector, $sources);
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
            sources: ['warning' => $config->writtenBy('warning') ?? 'default', 'error' => $config->writtenBy('error') ?? 'default'],
        );
    }

    /** @param array{warning: string, error: string} $sources */
    protected function selected(int $warning, int $error, string $selector, array $sources): static
    {
        return new static($this->enabled, $warning, $error, selector: $selector, sources: $sources);
    }

    public function withOverride(int|float|null $warning, int|float|null $error): static
    {
        return new static(
            $this->enabled,
            (int) ($warning ?? $this->warning),
            (int) ($error ?? $this->error),
            $this->limits,
            $this->selector,
            $this->overrideSources($warning, $error),
        );
    }
}
