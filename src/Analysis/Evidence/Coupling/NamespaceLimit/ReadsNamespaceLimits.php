<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Coupling\NamespaceLimit;

use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\NoConfiguredBoundary;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\ResolvedRuleOptionValues;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\RuleOptionSurface;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\ThresholdPair;
use Qualimetrix\Analysis\Finding\Contract\Rule\ThresholdOptionQueries;

/**
 * Resolve the declared class's fallback before choosing any named pair.
 *
 * @phpstan-require-extends NamespaceBand
 */
trait ReadsNamespaceLimits
{
    use ThresholdOptionQueries;

    public function warningBoundary(): int|NoConfiguredBoundary
    {
        return $this->limits->hasDifferentWarning($this->warning)
            ? NoConfiguredBoundary::MoreThanOneBoundary : $this->warning;
    }

    public static function fromResolved(ResolvedRuleOptionValues $config): static
    {
        $band = ThresholdPair::fromResolved($config, RuleOptionSurface::bandFor(self::class, 'threshold'), self::WARNING, self::ERROR);
        $writers = $config->node('selection')?->contributors() ?? [];
        $source = $writers === [] ? 'default' : $writers[array_key_last($writers)]->origin;
        $selection = new NamespaceSelection($config->text('selection', 'all'), $source, $config->removedEntries('limits'));
        $limits = NamespaceLimits::read($config->map('limits'), $config->node('warning'), $config->node('error'), $selection);
        return static::configured($config, $band->integerWarning(), $band->integerError(), $limits);
    }

    protected function thresholdPair(): ThresholdPair
    {
        return new ThresholdPair($this->warning, $this->error);
    }
}
