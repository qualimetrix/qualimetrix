<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Coupling\Cbo;

use Qualimetrix\Analysis\Evidence\Coupling\NamespaceLimit\LimitMetric;
use Qualimetrix\Analysis\Evidence\Coupling\NamespaceLimit\LimitValidator;

final readonly class CboLimitValidator extends LimitValidator
{
    protected static function metric(): LimitMetric
    {
        return LimitMetric::Cbo;
    }
}
