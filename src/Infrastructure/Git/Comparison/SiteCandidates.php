<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Git\Comparison;

use Psr\Log\LoggerInterface;
use Qualimetrix\Infrastructure\Git\Diff\Record\DiffRecord;
use Qualimetrix\Infrastructure\Git\Diff\Record\DiffSide;

/** A second observation may narrow attribution but must never supply movement facts. */
final class SiteCandidates
{
    /**
     * @param list<DiffRecord>|null $movement
     *
     * @return array<string, DiffRecord>
     */
    public static function read(ChangedPaths $paths, DiffObservation $observation, ?array $movement, LoggerInterface $logger): array
    {
        $authority = $movement;
        if ($authority === null && $paths->needsPairing()) {
            $authority = $observation->pairing();
            if ($authority === null) {
                $logger->warning('Git rename evidence is unavailable; changed lines cannot be marked.');
                return [];
            }
        }
        $limit = $paths->patchPaths($authority ?? []);
        if ($limit === null) {
            return [];
        }
        $patch = $observation->read($limit);
        if ($patch === null) {
            $logger->warning('Git patch evidence is unavailable; changed lines cannot be marked.');
            return [];
        }

        return self::select($paths, $patch, $authority, $logger, $movement === null ? $observation->endpoints : null);
    }

    /**
     * @param list<DiffRecord> $patch
     * @param list<DiffRecord>|null $authority
     *
     * @return array<string, DiffRecord>
     */
    public static function select(ChangedPaths $paths, array $patch, ?array $authority, LoggerInterface $logger, ?DiffEndpoints $working = null): array
    {
        $pairs = MovementPairs::destinations($authority ?? []);

        $sites = [];
        $conflicts = 0;
        foreach ($patch as $row) {
            $right = self::eligible($row);
            if ($right === null || !$paths->includes($right->path)) {
                continue;
            }
            $agrees = $authority === null
                ? $paths->expects($right->path, $row->status)
                : MovementPairs::agrees($row, $pairs[$right->path] ?? null, $working);
            if (!$agrees) {
                ++$conflicts;
                continue;
            }
            $sites[$right->path] = $row;
        }

        if ($conflicts > 0) {
            $logger->warning(\sprintf('Git observations disagree for %d file(s). Changed line markers omitted for those files.', $conflicts));
        }

        return $sites;
    }

    private static function eligible(DiffRecord $row): ?DiffSide
    {
        $right = $row->right;
        if ($right?->id === null || $row->addedLines === null || $row->addedLines === []) {
            return null;
        }

        return \in_array($right->mode, ['100644', '100755'], true) ? $right : null;
    }
}
