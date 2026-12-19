<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\InternalAccess;

use Qualimetrix\Analysis\Finding\Contract\OccurrenceKey;
use Qualimetrix\Analysis\Policy\Architecture\LayerEdge\LayerEdgeFinding;

final readonly class InternalAccessFinding extends LayerEdgeFinding
{
    // Keep accepted occurrences stable across future producer renames.
    private const string OCCURRENCE_KIND = 'architecture.internal-access';

    protected const ?string SOURCE_ADVICE = 'Depend on an exposed class or ask the target layer owner to add the class to "exposes".';

    public static function verdict(): string
    {
        return 'internal';
    }

    protected function occurrence(array $identity): OccurrenceKey
    {
        return OccurrenceKey::semantic(self::OCCURRENCE_KIND, $identity);
    }

    protected function describeLayers(string $source, string $target): string
    {
        return \sprintf('Layer "%s" depends on a class that layer "%s" does not expose', $source, $target);
    }
}
