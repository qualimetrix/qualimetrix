<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Finding\Contract\ProjectScope;

enum ProjectScopeDoor: string
{
    case Paths = 'paths';
    case Exclude = 'exclude';
    case Generated = 'generated';
    case UnknownUniverse = 'unknown-universe';

    public function measurementGap(): string
    {
        return match ($this) {
            self::Exclude => 'The exclude list may hide PHP sources. Narrow the matching exclusion or remove it.',
            self::Generated => 'Generated PHP was omitted. Set include_generated: true in the project configuration.',
            self::Paths => 'The run missed Composer sources. Include all selected autoload roots in paths.',
            self::UnknownUniverse => 'The project scope is unknown. Check composer.json, paths and directory permissions. Replace unverifiable classmap patterns with explicit directories.',
        };
    }
}
