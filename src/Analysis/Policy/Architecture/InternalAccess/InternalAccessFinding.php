<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\InternalAccess;

use Qualimetrix\Analysis\Finding\Contract\OccurrenceKey;
use Qualimetrix\Analysis\Policy\Architecture\Observation\ForbiddenEdge;
use Qualimetrix\Analysis\Policy\Architecture\Observation\LayerEdgeFinding;
use Qualimetrix\Analysis\Policy\Architecture\Observation\LayerEvidence;

final readonly class InternalAccessFinding extends LayerEdgeFinding
{
    // Keep accepted occurrences stable across future producer renames.
    private const string OCCURRENCE_KIND = 'architecture.internal-access';

    protected static function edges(LayerEvidence $evidence): array
    {
        return $evidence->internalEdges;
    }

    protected static function recommendation(LayerEvidence $evidence, ForbiddenEdge $edge): string
    {
        return 'Depend on an exposed class or ask the target layer owner to add the class to "exposes".';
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
