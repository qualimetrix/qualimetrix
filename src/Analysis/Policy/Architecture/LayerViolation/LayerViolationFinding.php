<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerViolation;

use Qualimetrix\Analysis\Finding\Contract\OccurrenceKey;
use Qualimetrix\Analysis\Policy\Architecture\Observation\ForbiddenEdge;
use Qualimetrix\Analysis\Policy\Architecture\Observation\LayerEdgeFinding;
use Qualimetrix\Analysis\Policy\Architecture\Observation\LayerEvidence;

final readonly class LayerViolationFinding extends LayerEdgeFinding
{
    // Keep accepted occurrences stable across future producer renames.
    private const string OCCURRENCE_KIND = 'architecture.layer-violation';

    protected static function edges(LayerEvidence $evidence): array
    {
        return $evidence->forbiddenEdges;
    }

    protected static function recommendation(LayerEvidence $evidence, ForbiddenEdge $edge): string
    {
        return LayerRoutingGuidance::forForbiddenEdge($edge->fromMatch->layerName, $evidence->architecture);
    }

    protected function occurrence(array $identity): OccurrenceKey
    {
        return OccurrenceKey::semantic(self::OCCURRENCE_KIND, $identity);
    }

    protected function describeLayers(string $source, string $target): string
    {
        return \sprintf('Layer "%s" must not depend on layer "%s"', $source, $target);
    }
}
