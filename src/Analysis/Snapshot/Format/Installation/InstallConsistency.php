<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Format\Installation;

use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallEvidence;
use UnexpectedValueException;

/** Reconcile decoded Composer facts without resolving any stored path. */
final class InstallConsistency
{
    public static function check(InstallEvidence $install): void
    {
        $facts = $install->metadata;
        if (\count($facts['project'] ?? []) !== 1 || \count($facts['roots'] ?? []) !== 1
            || $install->configured !== ($facts['roots'][0] !== [])
        ) {
            throw new UnexpectedValueException('Inconsistent installation roots.');
        }
        [$project, $paths] = $facts['project'][0];
        $discovery = $facts['discovery'] ?? [];
        self::candidates($project, $paths, $discovery);
        self::roots($discovery, $facts['roots'][0], $facts['omissions'] ?? []);
        self::placements($install);
        if ($install->reusable) {
            self::checkReuse($facts);
        }
    }

    /**
     * @param list<string> $paths
     * @param list<array{string, ?string}> $discovery
     */
    private static function candidates(string $project, array $paths, array $discovery): void
    {
        if (\count($discovery) !== \count($paths) + 1) {
            throw new UnexpectedValueException('Incomplete installation discovery.');
        }
        foreach ($discovery as $index => [$candidate]) {
            // Candidates retain lexical spelling. Only the located directories are canonical.
            if ($candidate !== ($paths[$index] ?? $project)) {
                throw new UnexpectedValueException('Inconsistent installation candidate.');
            }
        }
    }

    /**
     * @param list<array{string, ?string}> $discovery
     * @param list<string> $expected
     * @param list<array{candidate: string}> $omissions
     */
    private static function roots(array $discovery, array $expected, array $omissions): void
    {
        $roots = [];
        $omitted = 0;
        foreach ($discovery as [$candidate, $root]) {
            if ($root !== null) {
                $roots[$root] = true;
            } elseif (($omissions[$omitted++]['candidate'] ?? null) !== $candidate) {
                throw new UnexpectedValueException('Missing installation omission.');
            }
        }
        if (array_keys($roots) !== $expected || $omitted !== \count($omissions)) {
            throw new UnexpectedValueException('Inconsistent installation discovery.');
        }
    }

    private static function placements(InstallEvidence $install): void
    {
        // Earlier attempts and queries outside the retained answer set can contribute placements.
        $matched = [];
        foreach ($install->metadata['placements'] ?? [] as [$name, $path]) {
            if (isset($install->answers[$name]) && $install->answers[$name]->path === $path) {
                $matched[$name] = true;
            }
        }
        if (\count($matched) !== \count($install->answers)) {
            throw new UnexpectedValueException('Missing matching installation placement.');
        }
    }

    /** @param array<string, mixed> $facts */
    private static function checkReuse(array $facts): void
    {
        if (array_intersect(['omissions', 'globs', 'skipped', 'unreadable'], array_keys($facts)) !== []) {
            throw new UnexpectedValueException('Incomplete installation proof.');
        }
        self::fingerprints($facts['files'] ?? [], $facts['missing'] ?? []);
    }

    /**
     * @param list<array{string, ?int, ?string}> $files
     * @param list<array{string}> $missing
     */
    private static function fingerprints(array $files, array $missing): void
    {
        $seen = [];
        foreach ($files as $file) {
            $first = $seen[$file[0]] ??= $file;
            if ($file[1] === null || $file !== $first) {
                throw new UnexpectedValueException('Conflicting installation metadata fingerprints.');
            }
        }
        foreach ($missing as [$path]) {
            if (isset($seen[$path])) {
                throw new UnexpectedValueException('Conflicting installation metadata presence.');
            }
        }
    }
}
