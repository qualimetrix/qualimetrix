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
        $records = self::destinations($patch);
        $destinations = $paths->destinations();
        $expected = $authority === null ? $destinations : self::destinations($authority);

        $sites = [];
        $conflicts = 0;
        $unavailable = 0;
        foreach (array_keys($destinations) as $name) {
            if (!isset($records[$name], $expected[$name]) || !self::agrees($records[$name], $expected[$name], $working)) {
                ++$conflicts;
                continue;
            }
            $row = $records[$name];
            if (!self::regular($row->right)) {
                continue;
            }
            if (self::unavailable($row)) {
                ++$unavailable;
            } elseif ($row->addedLines !== []) {
                $sites[$name] = $row;
            }
        }

        self::report($logger, $conflicts, $unavailable);

        return $sites;
    }

    private static function unavailable(DiffRecord $row): bool
    {
        return $row->addedLines === null || $row->right?->id === null;
    }

    /**
     * @param list<DiffRecord> $rows
     *
     * @return array<string, DiffRecord|null> Duplicate destinations have no unique record.
     */
    private static function destinations(array $rows): array
    {
        $pairs = [];
        foreach ($rows as $row) {
            if ($row->right !== null) {
                $name = $row->right->path;
                $pairs[$name] = \array_key_exists($name, $pairs) ? null : $row;
            }
        }

        return $pairs;
    }

    private static function report(LoggerInterface $logger, int $conflicts, int $unavailable): void
    {
        $messages = [];
        if ($conflicts > 0) {
            $messages[] = \sprintf('Git observations disagree for %d file(s).', $conflicts);
        }
        if ($unavailable > 0) {
            $messages[] = \sprintf('Git line evidence is unavailable for %d file(s).', $unavailable);
        }
        if ($messages !== []) {
            $logger->warning(implode(' ', $messages) . ' Changed line markers omitted for those files.');
        }
    }

    private static function regular(?DiffSide $side): bool
    {
        return \in_array($side?->mode, ['100644', '100755'], true);
    }

    private static function agrees(DiffRecord $row, DiffRecord|string|null $pair, ?DiffEndpoints $working): bool
    {
        if (\is_string($pair)) {
            return $row->status === $pair;
        }
        if ($pair === null || [$pair->status, $pair->score] !== [$row->status, $row->score]) {
            return false;
        }
        if (!self::regular($pair->right) && !self::regular($row->right)) {
            return true;
        }

        return self::sameLeft($pair->left, $row->left)
            && self::sameRight($pair->right, $row->right, $working);
    }

    private static function sameLeft(?DiffSide $a, ?DiffSide $b): bool
    {
        if ($a === null || $b === null) {
            return $a === $b;
        }

        return $a->id !== null && [$a->id, $a->mode, $a->path] === [$b->id, $b->mode, $b->path];
    }

    private static function sameRight(?DiffSide $a, ?DiffSide $b, ?DiffEndpoints $working): bool
    {
        if ($a === null || $b === null || $a->mode !== $b->mode) {
            return false;
        }

        // Two unknown IDs leave evidence unavailable. Only a separate HEAD patch may supply one.
        return $a->id === $b->id || ($a->id === null && $working?->workingTree === true);
    }
}
