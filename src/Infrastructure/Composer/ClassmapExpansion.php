<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Composer;

use Qualimetrix\Analysis\ProjectManifest\Contract\ComposerAutoloadSection;
use Qualimetrix\Infrastructure\Composer\Observation\InstallInputs;

/** Expand manifest classmap globs in declaration order, keeping unmatched paths. */
final class ClassmapExpansion
{
    public static function expand(ComposerAutoloadSection $section, string $root, ?InstallInputs $inputs): ComposerAutoloadSection
    {
        if (!isset($section->mappings['classmap'])) {
            return $section;
        }

        $expanded = [];
        $complete = $section->complete;
        foreach ($section->mappings['classmap'] as $path) {
            $inputs?->reserve(\strlen($path));
            [$matches, $confirmed] = self::matches($path, $root, $inputs);
            $complete = $complete && $confirmed;
            if ($matches === []) {
                $expanded[] = $path;
                continue;
            }
            foreach ($matches as $match) {
                $expanded[] = self::relativeMatch($match, $root);
            }
        }
        $mappings = $section->mappings;
        $mappings['classmap'] = array_values(array_unique($expanded));

        return new ComposerAutoloadSection($mappings, $complete);
    }

    /** @return array{list<string>, bool} */
    private static function matches(string $path, string $root, ?InstallInputs $inputs): array
    {
        if (!str_contains($path, '*')) {
            return [[], true];
        }
        if ($inputs?->additional === true) {
            $inputs->uncertain();
        }
        $absolute = str_starts_with($path, '/') ? $path : $root . '/' . $path;
        [$matches, $complete] = ClassmapGlobCoverage::inspect($absolute);
        if ($inputs !== null) {
            // glob() can quietly omit inaccessible directories.
            $inputs->proof->complete = false;
            $inputs->record('globs', [$absolute, $matches]);
        }
        if ($matches === false) {
            return [[], false];
        }
        sort($matches);

        return [$matches, $complete];
    }

    private static function relativeMatch(string $match, string $root): string
    {
        return str_starts_with($match, $root . '/') ? substr($match, \strlen($root) + 1) : $match;
    }
}
