<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Root;

enum BarrierMode
{
    case Shared;
    case Exclusive;
}
