<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Contract\Pipeline;

/** Optional permits Run to omit numeric metrics only when every producer allows it. */
enum MetricRequirement
{
    case Required;
    case Optional;
}
