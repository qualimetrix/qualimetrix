<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Composer\Observation;

use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallEvidence;

/** Compare fresh installation observations with the closed proof. */
final class InstallFreshness
{
    public static function interrupted(InstallEvidence $install, InstallProof $proof): ?bool
    {
        // A newly introduced glob stops bounded expansion after reading the changed manifest.
        $files = $proof->facts()['files'] ?? [];
        if ($proof->budget->limitExceeded || self::compareProbes($install->metadata['files'] ?? [], $files) === false) {
            return false;
        }

        return null;
    }

    public static function sameInputs(InstallEvidence $install, InstallProof $proof): bool
    {
        $live = $proof->facts();
        if (!$proof->complete || $install->configured !== ($live['roots'][0] !== [])) {
            return false;
        }
        $stored = $install->metadata;
        $ordered = ['discovery', 'roots', 'globs', 'omissions'];
        if ($install->answers !== []) {
            $ordered[] = 'psr4';
            $ordered[] = 'classmap';
        }
        foreach ($ordered as $group) {
            if (($stored[$group] ?? []) !== ($live[$group] ?? [])) {
                return false;
            }
        }

        return self::sameMetadata($stored, $live);
    }

    /**
     * @param array<string, mixed> $stored
     * @param array<string, mixed> $live
     */
    private static function sameMetadata(array $stored, array $live): bool
    {
        // A sentinel and a regular read can see the same file at different points in the run.
        foreach (['vendors', 'manifests', 'files', 'missing'] as $group) {
            if (self::compareProbes($stored[$group] ?? [], $live[$group] ?? []) !== true) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<array<mixed>> $stored
     * @param list<array<mixed>> $live
     *
     * @return bool|null Null means the live pass has not covered every stored input.
     */
    private static function compareProbes(array $stored, array $live): ?bool
    {
        $expected = $seen = [];
        foreach ($stored as $probe) {
            $first = $expected[$probe[0]] ??= $probe;
            if ($first !== $probe) {
                return false;
            }
        }
        foreach ($live as $probe) {
            if (($expected[$probe[0]] ?? null) !== $probe) {
                return false;
            }
            $seen[$probe[0]] = true;
        }

        return \count($seen) === \count($expected) ? true : null;
    }
}
