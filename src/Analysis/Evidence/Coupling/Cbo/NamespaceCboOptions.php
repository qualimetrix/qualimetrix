<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Coupling\Cbo;

use Qualimetrix\Analysis\Evidence\Coupling\NamespaceLimit\NamespaceBand;
use Qualimetrix\Analysis\Evidence\Coupling\NamespaceLimit\NamespaceLimits;
use Qualimetrix\Analysis\Evidence\Coupling\NamespaceLimit\ReadsNamespaceLimits;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\ResolvedRuleOptionValues;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\RuleOptionKeySet;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\RuleOptionShape;

/**
 * Options for namespace-level CBO (Coupling Between Objects) checks.
 *
 * Limits count distinct namespaces linked to this namespace's own declarations.
 */
final readonly class NamespaceCboOptions extends NamespaceBand
{
    use ReadsNamespaceLimits;

    protected function minimum(): array
    {
        return ['minClassCount' => $this->minClassCount];
    }

    public const int WARNING = 14;
    public const int ERROR = 20;

    public function __construct(
        public bool $enabled = false,
        int $warning = self::WARNING,
        int $error = self::ERROR,
        public int $minClassCount = 3,
        NamespaceLimits $limits = new NamespaceLimits(),
    ) {
        parent::__construct($warning, $error, $limits);
    }

    protected static function configured(ResolvedRuleOptionValues $config, int $warning, int $error, NamespaceLimits $limits): static
    {
        $configured = self::limited($config, $limits) || $config->node('min-class-count') !== null;
        return new static(
            enabled: $config->boolean('enabled', $configured),
            warning: $warning,
            error: $error,
            minClassCount: $config->integer('min-class-count', 3),
            limits: $limits,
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
            limits: $this->limits->overridden($warning, $error),
        );
    }

    protected function selected(int $warning, int $error, NamespaceLimits $limits): static
    {
        return new static($this->enabled, $warning, $error, $this->minClassCount, limits: $limits);
    }

}
