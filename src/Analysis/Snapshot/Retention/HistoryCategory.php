<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Retention;

enum HistoryCategory
{
    case Automatic;
    case Explicit;
    case Pin;
}
