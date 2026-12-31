<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Coupling\NamespaceLimit;

use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\NoConfiguredBoundary;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\ResolvedRuleOptionValues;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\RuleOptionSurface;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\ThresholdPair;
use Qualimetrix\Analysis\Finding\Contract\Rule\ThresholdOptionQueries;
use Qualimetrix\Analysis\Finding\Contract\Threshold\DecisionBand;

trait NamespaceBand
{
    use ThresholdOptionQueries;

    public static function fromResolved(ResolvedRuleOptionValues $config): self
    {
        $band = ThresholdPair::fromResolved($config, RuleOptionSurface::bandFor(self::class, 'threshold'), self::WARNING, self::ERROR);
        $limits = NamespaceLimits::read($config->map('limits'));
        return self::configured($config, $band->integerWarning(), $band->integerError(), $limits);
    }

    private static function limited(ResolvedRuleOptionValues $config, NamespaceLimits $limits): bool
    {
        return $limits->entries !== [] || $config->node('warning') !== null || $config->node('error') !== null;
    }

    public function warningBoundary(): int|NoConfiguredBoundary
    {
        return $this->limits->hasDifferentWarning($this->warning)
            ? NoConfiguredBoundary::MoreThanOneBoundary : $this->warning;
    }

    protected function thresholdPair(): ThresholdPair
    {
        return new ThresholdPair($this->warning, $this->error);
    }

    public function forNamespace(string $name): self
    {
        $limit = $this->limits->winner($name);
        return $limit === null ? $this : $this->selected(
            $limit->warning,
            $limit->error,
            $limit->pattern->definition->display(),
            $limit->warningSource,
            $limit->errorSource,
        );
    }

    public function decisionBand(?string $namespace = null): DecisionBand
    {
        $options = $namespace === null ? $this : $this->forNamespace($namespace);

        return new DecisionBand(
            $options->warning,
            $options->error,
            $options->warningSource,
            $options->errorSource,
            $options->selector,
            $options->minimumClasses(),
        );
    }

    public function suffix(): string
    {
        return $this->selector === null ? '' : ' (limit: ' . $this->selector . ')';
    }
}
