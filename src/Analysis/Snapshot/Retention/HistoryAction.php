<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Retention;

enum HistoryAction
{
    case Trim;
    case Prune;
    case Clear;
    case Age;
}
