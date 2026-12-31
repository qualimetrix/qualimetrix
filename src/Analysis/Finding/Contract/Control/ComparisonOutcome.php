<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Finding\Contract\Control;

enum ComparisonOutcome: string
{
    case Below = 'below';
    case Warning = 'warning';
    case Error = 'error';
}
