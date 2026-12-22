<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Composer;

use Qualimetrix\Infrastructure\Composer\Observation\InstallInputs;

/** Preserve project and package insertion order within each prefix. */
final class Psr4Directories
{
    /** @var array<string, list<string>> */
    private array $psr4 = [];

    public function add(mixed $section, string $base, ComposerClassPathLookup $lookup, ?InstallInputs $inputs): void
    {
        if (!\is_array($section)) {
            return;
        }
        foreach ($section as $prefix => $paths) {
            if (!\is_string($prefix)) {
                continue;
            }
            $inputs?->reserve(\strlen($prefix));
            foreach ((array) $paths as $path) {
                if (\is_string($path)) {
                    $this->candidate($prefix, $base, $path, $lookup, $inputs);
                }
            }
        }
    }

    private function candidate(string $prefix, string $base, string $path, ComposerClassPathLookup $lookup, ?InstallInputs $inputs): void
    {
        $inputs?->reserve(\strlen($base) + 1);
        $inputs?->reserve(\strlen($path), 0);
        $joined = "{$base}/{$path}";
        $inputs?->reserve(\strlen($joined));
        $directory = $lookup->existingPath(rtrim($joined, '/'), $inputs);
        if ($directory === null) {
            return;
        }
        $inputs?->record('psr4', [$prefix, $directory]);
        $inputs?->reserve(\strlen($prefix) + \strlen($directory), 2);
        $this->psr4[$prefix][] = $directory;
    }

    public function prioritize(?InstallInputs $inputs): void
    {
        $inputs?->reserve(0, \count($this->psr4));
        krsort($this->psr4);
    }

    public function place(string $normalized, ComposerClassPathLookup $lookup, ?InstallInputs $inputs): ?string
    {
        foreach ($this->psr4 as $prefix => $directories) {
            if ($prefix !== '' && !str_starts_with($normalized, $prefix)) {
                continue;
            }

            $suffix = \strlen($normalized) - \strlen($prefix);
            $inputs?->reserve($suffix);
            $inputs?->reserve($suffix);
            $inputs?->reserve($suffix + 4);
            $relative = str_replace('\\', '/', substr($normalized, \strlen($prefix))) . '.php';

            $candidate = $this->firstFile($directories, $relative, $lookup, $inputs);
            if ($candidate !== null) {
                return $candidate;
            }
        }

        return null;
    }

    /** @param list<string> $directories */
    private function firstFile(array $directories, string $relative, ComposerClassPathLookup $lookup, ?InstallInputs $inputs): ?string
    {
        foreach ($directories as $directory) {
            $inputs?->reserve(\strlen($directory) + 1);
            $inputs?->reserve(\strlen($relative), 0);
            $candidate = $lookup->within("{$directory}/{$relative}", $inputs);
            if ($candidate === null) {
                continue;
            }
            if (is_file($candidate)) {
                return $candidate;
            }
            $inputs?->uncertain();
        }

        return null;
    }
}
