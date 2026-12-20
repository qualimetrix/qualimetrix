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
        $pairs = self::destinations($authority ?? []);

        $sites = [];
        $conflicts = 0;
        foreach ($patch as $row) {
            $right = self::eligible($row);
            if ($right === null || !$paths->includes($right->path)) {
                continue;
            }
            $agrees = $authority === null
                ? $paths->expects($right->path, $row->status)
                : self::agrees($row, $pairs[$right->path] ?? null, $working);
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

    /**
     * @param list<DiffRecord> $rows
     *
     * @return array<string, DiffRecord>
     */
    private static function destinations(array $rows): array
    {
        $pairs = [];
        foreach ($rows as $row) {
            if ($row->right !== null) {
                $pairs[$row->right->path] = $row;
            }
        }

        return $pairs;
    }

    private static function eligible(DiffRecord $row): ?DiffSide
    {
        $right = $row->right;
        if ($right?->id === null || $row->addedLines === null || $row->addedLines === []) {
            return null;
        }

        return \in_array($right->mode, ['100644', '100755'], true) ? $right : null;
    }

    private static function agrees(DiffRecord $row, ?DiffRecord $pair, ?DiffEndpoints $working): bool
    {
        return $pair !== null && $pair->status === $row->status
            && $pair->score === $row->score
            && self::sameSide($pair->left, $row->left)
            && self::sameSide($pair->right, $row->right, $working);
    }

    private static function sameSide(?DiffSide $a, ?DiffSide $b, ?DiffEndpoints $working = null): bool
    {
        if ($a === null || $b === null) {
            return $a === $b;
        }

        // Only a raw working-tree observation may leave a right version for the patch to supply.
        $matches = $a->id === null ? $working?->workingTree === true : $a->id === $b->id;

        return $matches && $b->id !== null && $a->mode === $b->mode && $a->path === $b->path;
    }
}
