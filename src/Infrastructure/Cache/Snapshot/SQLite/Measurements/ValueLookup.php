<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\SQLite\Measurements;

enum ValueLookup
{
    case Subject;
    case Definition;

    public function select(): string
    {
        return Relation::valueProjection() . match ($this) {
            self::Subject => ' WHERE subject = ? ORDER BY definition',
            self::Definition => ' INDEXED BY ranking WHERE definition = ? ORDER BY number DESC, subject',
        };
    }
}
