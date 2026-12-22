<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Composer\Observation;

enum MetadataPresence
{
    case Missing;
    case LocatorHit;
    /** A read was attempted. An unreadable file also makes the proof incomplete. */
    case Read;

    public function present(): bool
    {
        return $this !== self::Missing;
    }
}
