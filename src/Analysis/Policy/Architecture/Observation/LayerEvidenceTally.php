<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Observation;

use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerMatch;

/** Shared set and counter updates for the two evidence walks. */
final class LayerEvidenceTally
{
    /**
     * @param array<string, array<string, true>> $sets
     * @param list<string> $layers
     */
    public static function layers(array &$sets, array $layers, string $symbol): void
    {
        foreach ($layers as $layer) {
            $sets[$layer][$symbol] = true;
        }
    }

    /**
     * @param array<string, array<string, true>> $sets
     * @param list<LayerMatch> $matches
     */
    public static function matches(array &$sets, array $matches, string $symbol): void
    {
        foreach ($matches as $match) {
            $sets[$match->layerName][$symbol] = true;
        }
    }

    /**
     * @param array<string, string> $map
     * @param list<string> $undecidedLayers
     */
    public static function unanswered(
        array &$map,
        array $undecidedLayers,
        string $canonical,
        string $display,
    ): void {
        if ($undecidedLayers !== []) {
            $map[$canonical] = $display;
        }
    }

    /**
     * @param array<string, array<string, true>> $map
     * @param list<LayerMatch> $established
     */
    public static function ownerIfExcluded(
        array &$map,
        LayerMatch $assigned,
        array $established,
        string $symbol,
    ): void {
        $owner = $established[0] ?? null;
        if ($owner !== null && $owner->layerName !== $assigned->layerName) {
            $map[$owner->layerName][$symbol] = true;
        }
    }

    /** @param array<string, int> $assignedHits */
    public static function countEdgeEnd(?LayerMatch $match, array &$assignedHits, int &$unmatched): void
    {
        if ($match === null) {
            ++$unmatched;

            return;
        }
        $assignedHits[$match->layerName] = ($assignedHits[$match->layerName] ?? 0) + 1;
    }
}
