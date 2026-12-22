<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Root;

enum PublicationPhase
{
    case Pending;
    case Pair;
    case Barrier;
    case Expired;
    case Cleanup;
    case Poisoned;
    case Closed;
}
