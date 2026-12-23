<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Root;

enum DocumentPurpose
{
    case State;
    case InitialLedger;
    case Catalog;
}
