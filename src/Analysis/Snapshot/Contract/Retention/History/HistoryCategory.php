<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Contract\Retention\History;

enum HistoryCategory
{
    case Automatic;
    case Explicit;
    case Pin;
}
