<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerViolation;

use Qualimetrix\Analysis\Finding\Contract\OccurrenceKey;
use Qualimetrix\Analysis\Policy\Architecture\LayerEdge\LayerEdgeFinding;

final readonly class LayerViolationFinding extends LayerEdgeFinding
{
    // Keep accepted occurrences stable across future producer renames.
    private const string OCCURRENCE_KIND = 'architecture.layer-violation';

    public static function verdict(): string
    {
        return 'forbidden';
    }

    public static function adviceForSource(string $source, array $allowedTargets): string
    {
        return LayerRoutingGuidance::forForbiddenEdge($source, $allowedTargets);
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
