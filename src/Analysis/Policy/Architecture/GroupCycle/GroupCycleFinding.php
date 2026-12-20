<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\GroupCycle;

use Qualimetrix\Analysis\Finding\Contract\OccurrenceKey;
use Qualimetrix\Analysis\Policy\Architecture\LayerEdge\LayerEdgeFinding;

final readonly class GroupCycleFinding extends LayerEdgeFinding
{
    public const bool COUNT_OWNED_TARGETS = false;
    private const string OCCURRENCE_KIND = 'architecture.group-cycle';

    public static function verdict(): string
    {
        return 'cyclic';
    }

    protected function occurrence(array $identity): OccurrenceKey
    {
        return OccurrenceKey::semantic(self::OCCURRENCE_KIND, $identity);
    }

    protected function describeLayers(string $source, string $target): string
    {
        return \sprintf('Allowed dependency from layer "%s" to layer "%s" participates in a group cycle', $source, $target);
    }
}
