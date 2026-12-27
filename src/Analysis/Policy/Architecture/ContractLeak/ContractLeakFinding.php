<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\ContractLeak;

use Qualimetrix\Analysis\Finding\Contract\OccurrenceKey;
use Qualimetrix\Analysis\Policy\Architecture\LayerEdge\LayerEdgeFinding;

final readonly class ContractLeakFinding extends LayerEdgeFinding
{
    // Keep accepted occurrences stable across future producer renames.
    private const string OCCURRENCE_KIND = 'architecture.contract-leak';

    protected const ?string SOURCE_ADVICE = 'Use an exposed type or move the dependency into the implementation.';

    public static function verdict(): string
    {
        return 'leak';
    }

    protected function occurrence(array $identity): OccurrenceKey
    {
        return OccurrenceKey::semantic(self::OCCURRENCE_KIND, $identity);
    }

    protected function describeLayers(string $source, string $target): string
    {
        return \sprintf('An exposed class of layer "%s" depends on an internal type of the same layer', $source);
    }
}
