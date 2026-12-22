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
            foreach ((array) $paths as $path) {
                if (!\is_string($prefix) || !\is_string($path)) {
                    continue;
                }
                $inputs?->reserve(\strlen($base) + \strlen($path) + 1);
                $directory = $lookup->existingPath(rtrim($base . '/' . $path, '/'), $inputs);
                if ($directory !== null) {
                    $this->append($prefix, $directory, $inputs);
                }
            }
        }
    }

    private function append(string $prefix, string $directory, ?InstallInputs $inputs): void
    {
        $inputs?->proof->record('psr4', [$prefix, $directory]);
        $inputs?->reserve();
        $this->psr4[$prefix][] = $directory;
    }

    public function prioritize(): void
    {
        krsort($this->psr4);
    }

    public function place(string $normalized, ComposerClassPathLookup $lookup, ?InstallInputs $inputs): ?string
    {
        foreach ($this->psr4 as $prefix => $directories) {
            if ($prefix !== '' && !str_starts_with($normalized, $prefix)) {
                continue;
            }

            $inputs?->reserve(\strlen($normalized) + 4);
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
            $inputs?->reserve(\strlen($directory) + \strlen($relative) + 1);
            $candidate = $lookup->within($directory . '/' . $relative, $inputs);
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
