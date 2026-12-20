<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Git\Comparison;

use Qualimetrix\Infrastructure\Git\Diff\Record\DiffRecord;
use Qualimetrix\Infrastructure\Git\Diff\Record\DiffSide;

/** The unrestricted raw observation owns the roster, pairing and every known version. */
final class MovementPairs
{
    /** @return list<DiffRecord>|null */
    public static function read(ChangedPaths $paths, DiffObservation $observation): ?array
    {
        $pairs = $observation->pairing();
        if ($pairs === null || !$paths->agreesWith($pairs)) {
            return null;
        }
        if (!$observation->endpoints->workingTree || !array_any($pairs, $paths->needsVersion(...))) {
            return $pairs;
        }

        // Include known pairs in rename competition even though their versions are frozen.
        $limit = $paths->patchPaths($pairs);
        $metadata = $limit === null ? null : $observation->metadata($limit);

        return $metadata === null ? $pairs : self::enrich($paths, $pairs, $metadata, $observation->endpoints);
    }

    /**
     * @param list<DiffRecord> $pairs
     * @param list<DiffRecord> $metadata
     *
     * @return list<DiffRecord>
     */
    public static function enrich(ChangedPaths $paths, array $pairs, array $metadata, DiffEndpoints $endpoints): array
    {
        $versions = self::destinations($metadata);
        $result = [];
        foreach ($pairs as $pair) {
            $row = $pair->right === null ? null : ($versions[$pair->right->path] ?? null);
            if ($row?->right?->id !== null && $paths->needsVersion($pair) && self::agrees($row, $pair, $endpoints)) {
                $pair = new DiffRecord($pair->status, $pair->score, $pair->left, $row->right);
            }
            $result[] = $pair;
        }

        return $result;
    }

    /**
     * @param list<DiffRecord> $rows
     *
     * @return array<string, DiffRecord|null>
     */
    public static function destinations(array $rows): array
    {
        $pairs = [];
        foreach ($rows as $row) {
            if ($row->right !== null) {
                $path = $row->right->path;
                $pairs[$path] = \array_key_exists($path, $pairs) ? null : $row;
            }
        }

        return $pairs;
    }

    public static function agrees(DiffRecord $row, DiffRecord $pair, ?DiffEndpoints $working): bool
    {
        return $pair->status === $row->status
            && $pair->score === $row->score
            && ($pair->left === null || $pair->left->id !== null)
            && self::sameSide($pair->left, $row->left, null)
            && self::sameSide($pair->right, $row->right, $working);
    }

    private static function sameSide(?DiffSide $a, ?DiffSide $b, ?DiffEndpoints $working): bool
    {
        if ($a === null || $b === null) {
            return $a === $b;
        }

        // Two missing IDs agree on absence; neither enrichment nor attribution can use them.
        $matches = $a->id === $b->id || ($a->id === null && $working?->workingTree === true);

        return $matches && $a->mode === $b->mode && $a->path === $b->path;
    }
}
