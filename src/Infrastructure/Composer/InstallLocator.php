<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Composer;

use Qualimetrix\Infrastructure\Composer\Contract\ComposerRootOmission;
use Qualimetrix\Infrastructure\Composer\Observation\InstallInputs;
use Qualimetrix\Infrastructure\Composer\Observation\MetadataPresence;

/**
 * Which composer projects a run is allowed to read.
 *
 * Separate from reading them because the question is different: this one is
 * about where the analysed tree sits, and it is the half that has to refuse.
 * Walking up without a bound would read the configuration of whatever project
 * happens to contain the analysed path -- a parent repository, or a home
 * directory.
 */
final readonly class InstallLocator
{
    private const int MAX_WALK_UP = 12;

    /**
     * Nearest first, de-duplicated.
     *
     * The analysed paths come before the project root deliberately: a library
     * analysed from inside somebody else's `vendor/` carries a `composer.json`
     * describing only itself, and the enclosing project is what supplies its
     * dependencies. Measured on one such package, reading only the nearest
     * manifest placed 8 of 22 parents; reading both placed 20.
     *
     * @param list<string> $analysedPaths
     */
    public function rootsFor(string $projectRoot, array $analysedPaths, ?InstallInputs $inputs = null): LocatedComposerRoots
    {
        $roots = [];
        $omissions = [];

        foreach ([...$analysedPaths, $projectRoot] as $path) {
            $root = $this->nearestRoot($path, $inputs);
            $inputs?->proof->discovered($path, $root);
            if ($root instanceof ComposerRootOmission) {
                $omissions[] = $root;
                continue;
            }

            if (!\in_array($root, $roots, true)) {
                $roots[] = $root;
            }
        }

        return new LocatedComposerRoots($roots, $omissions);
    }

    private function nearestRoot(string $path, ?InstallInputs $inputs): string|ComposerRootOmission
    {
        $directory = realpath(is_dir($path) ? $path : \dirname($path));

        if ($directory === false) {
            return ComposerRootOmission::unresolvable($path);
        }

        return $this->walk($path, $directory, $inputs);
    }

    private function walk(string $path, string $directory, ?InstallInputs $inputs): string|ComposerRootOmission
    {
        $start = $directory;
        $last = $directory;
        for ($level = 0; $level < self::MAX_WALK_UP; ++$level) {
            $last = $directory;
            $manifest = rtrim($directory, '/') . '/composer.json';
            if (is_file($manifest)) {
                $inputs?->proof->protectFile($manifest);
                $inputs?->proof->observed($manifest, MetadataPresence::LocatorHit);

                return $directory;
            }
            $inputs?->missing($manifest);

            $parent = \dirname($directory);

            // A filesystem root is its own parent: without this the loop would
            // spin, and without the cap above it could climb past the project.
            if ($parent === $directory) {
                return ComposerRootOmission::filesystemRootReached($path, $start, $directory, $level + 1);
            }

            $directory = $parent;
        }

        return ComposerRootOmission::walkLimitReached($path, $start, $last, self::MAX_WALK_UP);
    }
}
