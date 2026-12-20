<?php

declare(strict_types=1);

namespace Qualimetrix\Reporting\FindingProjection\Contract;

final readonly class GitScopeResult
{
    /**
     * @param list<string> $paths
     * @param list<string> $namespaces
     * @param array<string, array{version: string, lines: list<array{int, int}>}> $candidates
     */
    public function __construct(public array $paths, public array $namespaces, private array $candidates = []) {}

    /**
     * @param array<string, string> $matchedVersions
     * @param list<string> $configurationChannels
     */
    public function changedSites(array $matchedVersions, array $configurationChannels): ChangedSites
    {
        $intervals = [];
        foreach ($this->paths as $path) {
            $candidate = $this->candidates[$path] ?? null;
            if ($candidate !== null && ($matchedVersions[$path] ?? null) === $candidate['version']) {
                $intervals[$path] = $candidate['lines'];
            }
        }

        return new ChangedSites($intervals, array_fill_keys($configurationChannels, true));
    }
}
