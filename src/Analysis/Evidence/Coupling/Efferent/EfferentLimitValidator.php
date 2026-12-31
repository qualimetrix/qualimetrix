<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Coupling\Efferent;

use Qualimetrix\Analysis\Evidence\Coupling\NamespaceLimit\LimitMetric;
use Qualimetrix\Analysis\Evidence\Coupling\NamespaceLimit\LimitValidator;

final readonly class EfferentLimitValidator extends LimitValidator
{
    protected static function metric(): LimitMetric
    {
        return LimitMetric::Efferent;
    }
}
