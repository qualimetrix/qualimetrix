<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Coupling\NamespaceLimit;

use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\NoConfiguredBoundary;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\ResolvedRuleOptionValues;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\RuleOptionKeySet;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\RuleOptionShape;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\RuleOptionSurface;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\ThresholdPair;
use Qualimetrix\Analysis\Finding\Contract\Rule\ThresholdOptionQueries;

trait NamespaceBand
{
    use ThresholdOptionQueries;

    public static function fromResolved(ResolvedRuleOptionValues $config): self
    {
        $band = ThresholdPair::fromResolved($config, RuleOptionSurface::bandFor(self::class, 'threshold'), self::WARNING, self::ERROR);
        $limits = NamespaceLimits::read($config->map('limits'));
        return self::configured($config, $band, $limits);
    }

    private static function limited(ResolvedRuleOptionValues $config, NamespaceLimits $limits): bool
    {
        return $limits->entries !== [] || $config->node('warning') !== null || $config->node('error') !== null;
    }

    /** @param array<string, RuleOptionShape> $extra */
    private static function keys(array $extra): RuleOptionKeySet
    {
        return RuleOptionKeySet::of([
            'enabled' => RuleOptionShape::boolean()->orNull(),
            'error' => RuleOptionShape::integer()->orNull(),
            'limits' => NamespaceLimits::shape(),
            ...$extra,
            'threshold' => RuleOptionShape::integer()->orNull(),
            'warning' => RuleOptionShape::integer()->orNull(),
        ])->band('threshold', 'warning', 'error');
    }

    public function warningBoundary(): int|NoConfiguredBoundary
    {
        return array_any($this->limits->entries, fn(NamespaceLimit $entry): bool => $entry->band->warning !== $this->warning)
            ? NoConfiguredBoundary::MoreThanOneBoundary : $this->warning;
    }

    protected function thresholdPair(): ThresholdPair
    {
        return new ThresholdPair($this->warning, $this->error);
    }

    public function forNamespace(string $name): self
    {
        $limit = $this->limits->winner($name);
        return $limit === null ? $this : $this->selected($limit->band, $limit->pattern->definition->display());
    }

    public function suffix(): string
    {
        return $this->selector === null ? '' : ' (limit: ' . $this->selector . ')';
    }
}
